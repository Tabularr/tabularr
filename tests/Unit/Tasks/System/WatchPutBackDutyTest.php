<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackLedger;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackLedgers;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackService;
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

    /** A title whose files still trade names waits, and one beside it does not. */
    public function testATitleWhoseTradeOfNamesIsNotFinishedWaits(): void
    {
        $this->ledger()->release();
        foreach (glob($this->directory . '/*.ledger') ?: [] as $path) {
            touch($path, time() - 60);
        }
        $this->unfinished = ['/tv/Show/Season 01/E01.mkv'];
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->willReturn(Result::successWithArray(['job_id' => 7]));

        self::assertTrue($this->duty($handler, 0)->tick()->isNoOp());
        $this->unfinished = ['/tv/Show 2/Season 01/E01.mkv'];
        self::assertTrue($this->duty($handler, 0)->tick()->isSuccess());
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

    /**
     * A ledger the task parked, because a server Tabularr does not ask to read the rename still owes
     * marks, queues nothing until that server lists the files, and is looked at every 15 minutes and
     * not at each pass. The ledger is free while the server answers.
     */
    public function testAParkedLedgerQueuesTheTaskOnceItsServerListsTheFiles(): void
    {
        $ledger = $this->ledger();
        $ledger->saved('jf', 'save-1', ['/tv/Show/a.mkv']);
        $ledger->changing();
        $ledger->tried(41);
        $ledger->parked([['save' => 'save-1', 'shown' => ['/tv/Show/a.mkv'], 'without' => []]], []);
        $ledger->release();
        touch($ledger->path, time() - 60);
        $looks = 0;
        $putBack = self::createStub(WatchPutBackService::class);
        $putBack->method('listsWhatItWaitedFor')->willReturnCallback(function () use (&$looks): bool {
            self::assertCount(1, $free = $this->ledgers()->waiting(), 'The ledger is free while the server answers.');
            $free[0]->release();

            return ++$looks === 3;
        });
        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $request) use (&$launched): Result {
            $launched[] = $request['trigger_source'];

            return Result::successWithArray(['job_id' => 7]);
        });
        $duty = $this->duty($handler, 0, putBack: $putBack);
        $results = new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class));

        foreach ([0, 15, 870] as $later) {
            $this->clock->advance($later);
            $duty->tick()->log($results, __METHOD__);
        }
        self::assertSame([1, []], [$looks, $launched]);
        $this->clock->advance(15);
        $duty->tick()->log($results, __METHOD__);
        self::assertSame([2, []], [$looks, $launched]);
        $this->clock->advance(900);
        $duty->tick()->log($results, __METHOD__);
        self::assertSame([3, ['auto']], [$looks, $launched]);
    }

    /** @var list<string> The files that a stopped run left trading names. */
    private array $unfinished = [];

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
        return new WatchPutBackLedgers($this->directory, self::createStub(LoggerInterface::class), fn(): array => $this->unfinished);
    }

    /** @param string|null $cancelAsked When a person asked to cancel the last run, null when nobody did. */
    private function duty(TaskHandler $handler, int $active, string $lastStatus = 'completed', ?string $cancelAsked = null, ?WatchPutBackService $putBack = null): WatchPutBackDuty
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturnCallback(static fn(int $id): Result => TaskJob::fromRow(['id' => $id, 'task_key' => 'x', 'status' => $lastStatus, 'cancel_requested_at' => $cancelAsked]));
        $jobs->method('countActiveByTaskKey')->willReturn(Result::successWithInt($active));

        return new WatchPutBackDuty($this->ledgers(), $handler, new TaskRegistry(), $jobs, $this->clock, new ResultHandler(self::createStub(LoggerInterface::class)), $putBack ?? self::createStub(WatchPutBackService::class));
    }
}
