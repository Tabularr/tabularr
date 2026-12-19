<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackLedger;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackLedgers;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\WatchPutBackDuty;
use App\Tasks\System\WatchPutBackSystemTask;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The task that puts watch history back is queued while a ledger waits that no run holds. */
#[CoversClass(WatchPutBackDuty::class)]
final class WatchPutBackDutyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $directory;

    private SettableMonotonicClock $clock;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('put-back');
        $this->clock = new SettableMonotonicClock();
    }

    public function testItQueuesTheTaskForALedgerNobodyHolds(): void
    {
        $this->ledger()->release();
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->with(['task_key' => TaskKeys::of(WatchPutBackSystemTask::class), 'trigger_source' => 'auto'])->willReturn(Result::successWithArray(['job_id' => 7]));
        $duty = $this->duty($handler, 0);

        self::assertSame('watch-history-put-back', $duty->name());
        self::assertSame(0, $duty->secondsUntilNextTick());
        $first = $duty->tick();
        self::assertTrue($first->isSuccess() && !$first->isNoOp());
        self::assertSame(15, $duty->secondsUntilNextTick());
        self::assertTrue($duty->tick()->isNoOp());
        $duty->shutdown();
    }

    public function testALedgerOfARunThatStillWritesIsLeft(): void
    {
        $ledger = $this->ledger();
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        self::assertTrue($this->duty($handler, 0)->tick()->isNoOp());
        $ledger->finish();
    }

    public function testWhatAPersonCanceledIsNotPutBackAgain(): void
    {
        $ledger = $this->ledger();
        $ledger->tried(41);
        $ledger->release();
        touch($ledger->path, time() - 60);
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        self::assertTrue($this->duty($handler, 0, 'canceled', '2026-12-19 10:12:00')->tick()->isNoOp());
        self::assertFileDoesNotExist($ledger->path);
    }

    /**
     * A run that stopped because Tabularr stopped, as for an update or a restart, ends as canceled
     * without anybody asking, and what it owed is put back by the next run (801: the update of a lab
     * guest from 0.2.0 dropped a put-back that waited for a server and left the marks the rename gave).
     */
    public function testAPutBackThatStoppedWithTabularrIsTriedAgain(): void
    {
        $ledger = $this->ledger();
        $ledger->tried(41);
        $ledger->release();
        touch($ledger->path, time() - 60);
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->willReturn(Result::successWithArray(['job_id' => 7]));

        self::assertTrue($this->duty($handler, 0, 'canceled')->tick()->isSuccess());
        self::assertFileExists($ledger->path);
    }

    public function testATaskThatDiedIsTriedAgain(): void
    {
        $ledger = $this->ledger();
        $ledger->tried(41);
        $ledger->release();
        touch($ledger->path, time() - 60);
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->willReturn(Result::successWithArray(['job_id' => 7]));

        self::assertTrue($this->duty($handler, 0, 'failed')->tick()->isSuccess());
    }

    public function testNothingIsQueuedTwice(): void
    {
        $this->ledger()->release();
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        self::assertTrue($this->duty($handler, 1)->tick()->isNoOp());
    }

    public function testWithoutALedgerNothingIsAsked(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        self::assertTrue($this->duty($handler, 0)->tick()->isNoOp());
    }

    private function ledger(): WatchPutBackLedger
    {
        $ledger = $this->ledgers()->start();
        self::assertNotNull($ledger);
        $ledger->title('/tv/Show');
        touch($ledger->path, time() - 60);

        return $ledger;
    }

    private function ledgers(): WatchPutBackLedgers
    {
        return new WatchPutBackLedgers($this->directory, self::createStub(LoggerInterface::class));
    }

    /** @param string|null $cancelAsked When a person asked to cancel the last run, null when nobody did. */
    private function duty(TaskHandler $handler, int $active, string $lastStatus = 'completed', ?string $cancelAsked = null): WatchPutBackDuty
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturnCallback(static fn(int $id): Result => TaskJob::fromRow(['id' => $id, 'task_key' => 'x', 'status' => $lastStatus, 'cancel_requested_at' => $cancelAsked]));
        $jobs->method('countActiveByTaskKey')->willReturn(Result::successWithInt($active));

        return new WatchPutBackDuty($this->ledgers(), $handler, new TaskRegistry(), $jobs, $this->clock, new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
