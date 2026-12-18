<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMovePreview;
use App\Library\Libraries\Location\MediaLocationMover;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\System\ChangeMediaLocationSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\SystemTaskLines;

final class ChangeMediaLocationSystemTaskTest extends TestCase
{
    use AssertsResults;

    public function testValidationRefusesAMissingLocation(): void
    {
        $task = new ChangeMediaLocationSystemTask(self::createStub(MediaLocationMover::class), self::createStub(LoggerInterface::class));

        $result = $task->validate($this->context(['old_prefix' => '/srv/library/media', 'new_prefix' => '']));

        self::assertTrue($result->isInvalidArgumentFailure(), $result->getMessage());
    }

    public function testExecuteRunsTheMoveTheOptionsName(): void
    {
        $mover = $this->createMock(MediaLocationMover::class);
        $mover->expects(self::once())
            ->method('move')
            ->with(self::callback(static fn(MediaLocationMove $move): bool => $move->oldPrefix === '/srv/library/media' && $move->newPrefix === 'Z:'))
            ->willReturnCallback(static function (MediaLocationMove $move): Result {
                $preview = new MediaLocationMovePreview($move, ['/srv/library/media/Music'], [], 0, 0, [], [], [], [], []);

                return Result::successWithArray(['preview' => $preview, 'rows' => ['media_files.file_path' => 1204], 'settings' => 0], 'moved', LogLevel::Debug);
            });
        $task = new ChangeMediaLocationSystemTask($mover, self::createStub(LoggerInterface::class));

        $outcome = self::assertSucceeded($task->execute(
            $this->context(['old_prefix' => '/srv/library/media/', 'new_prefix' => 'Z:\\']),
            self::createStub(TaskProgressReporter::class),
        ));
        SystemTaskLines::assertLeavesTheCountToTheBar($outcome);

        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('The location is now Z: instead of /srv/library/media.', $outcome->message);
        self::assertSame('The location is now Z: instead of /srv/library/media. 1,204 stored paths changed.', $outcome->terminalMessage());
    }

    public function testARefusedMoveFailsTheRun(): void
    {
        $mover = self::createStub(MediaLocationMover::class);
        $mover->method('move')->willReturn(Result::invalidArgumentFailure('No library path is at or under /srv.', LogLevel::Warning));
        $task = new ChangeMediaLocationSystemTask($mover, self::createStub(LoggerInterface::class));

        $result = $task->execute($this->context(['old_prefix' => '/srv', 'new_prefix' => 'Z:']), self::createStub(TaskProgressReporter::class));

        self::assertTrue($result->isFailure());
        self::assertSame('No library path is at or under /srv.', $result->getMessage());
    }

    /** @param array<string, mixed> $config */
    private function context(array $config): TaskExecutionContext
    {
        $context = self::createStub(TaskExecutionContext::class);
        $context->method('getConfig')->willReturn($config);
        $context->method('getJobId')->willReturn(1);

        return $context;
    }
}
