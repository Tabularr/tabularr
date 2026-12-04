<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Connections\Registry\ConnectionDataClear;
use App\Connections\Registry\ConnectionDataClearReason;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\ConnectionDataClearLauncher;
use App\Tasks\System\ConnectionDataClearSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;

/** A run is launched for what is owed, once, and not right after one that ended. */
final class ConnectionDataClearLauncherTest extends TestCase
{
    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new SpyLogger();
    }

    public function testAnOwedClearLaunchesOneRunNamingItsConnections(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->with([
            'task_key'       => TaskKeys::of(ConnectionDataClearSystemTask::class),
            'target_paths'   => [],
            'target_summary' => 'Plex A, Sonarr',
            'trigger_source' => 'manual',
        ])->willReturn(Result::success());

        self::assertTrue($this->launched($handler, $this->owed('Plex A', 'Sonarr')));
    }

    public function testNothingOwedLaunchesNothing(): void
    {
        self::assertFalse($this->launched($this->silent(), $this->owed()));
    }

    /** The unfinished run reads the owed rows again after each clear, so it takes the new one too. */
    public function testAnUnfinishedRunLaunchesNothing(): void
    {
        self::assertFalse($this->launched($this->silent(), $this->owed('Plex A'), active: Result::successWithInt(1)));
    }

    public function testARunThatEndedWithinTheRestHoldsTheNextOneBack(): void
    {
        self::assertFalse($this->launched($this->silent(), $this->owed('Plex A'), finished: Result::successWithInt(1), rest: 600));
    }

    /** A person who asks is not held back by a run that ended. */
    public function testWithoutARestAFinishedRunIsNotConsulted(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->willReturn(Result::success());

        self::assertTrue($this->launched($handler, $this->owed('Plex A'), finished: Result::successWithInt(1)));
    }

    public function testAReadOrALaunchThatFailsIsAFailure(): void
    {
        $failed = Result::databaseFailure('unreadable');
        self::assertNull($this->launched($this->silent(), $failed));
        self::assertNull($this->launched($this->silent(), $this->owed('Plex A'), active: $failed));
        self::assertNull($this->launched($this->silent(), $this->owed('Plex A'), finished: $failed, rest: 600));

        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturn(Result::runtimeFailure('The queue is full.'));
        self::assertNull($this->launched($handler, $this->owed('Plex A')));
    }

    private function silent(): TaskHandler
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        return $handler;
    }

    /** @return Result<list<ConnectionDataClear>> */
    private function owed(string ...$names): Result
    {
        $clears = [];
        foreach (array_values($names) as $index => $name) {
            $clears[] = new ConnectionDataClear($index + 1, 'key' . $index, $name, 'plex', ConnectionDataClearReason::Deleted, 0, 0, '', true);
        }

        return Result::successWithArray($clears);
    }

    /**
     * @param Result<list<ConnectionDataClear>> $owed
     * @param Result<int>|null $active
     * @param Result<int>|null $finished
     * @return bool|null whether a run was launched, or null for a failure
     */
    private function launched(TaskHandler $handler, Result $owed, ?Result $active = null, ?Result $finished = null, int $rest = 0): ?bool
    {
        $repository = self::createStub(ConnectionDataClearRepository::class);
        $repository->method('owed')->willReturn($owed);
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturn($active ?? Result::successWithInt(0));
        $jobs->method('countFinishedWithinSeconds')->willReturn($finished ?? Result::successWithInt(0));
        $result = (new ConnectionDataClearLauncher($repository, $handler, new TaskRegistry(), $jobs, new ResultHandler($this->logger)))
            ->launchIfOwed('manual', $rest);

        return $result->isFailure() ? null : $result->getValue();
    }
}
