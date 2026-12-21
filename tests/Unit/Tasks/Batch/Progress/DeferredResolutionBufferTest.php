<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Progress;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Progress\DeferredResolution;
use App\Tasks\Batch\Progress\DeferredResolutionBuffer;
use App\Tasks\Batch\Progress\RunStopWrites;
use App\Tasks\Execution\History\TaskRunHistory;
use App\Tasks\Logging\FileLogMarker;
use App\Tasks\Logging\TaskLogRepository;
use PHPUnit\Framework\TestCase;

/**
 * Flush-trigger and flush-mechanics tests for the deferred-resolution buffer. A real {@see
 * TaskLogCapture} (final) stands in for the job-log sink so the marker-vs-fold branch is asserted
 * against the actual buffered text.
 */
final class DeferredResolutionBufferTest extends TestCase
{
    private float $now = 0.0;

    // Triggers

    public function testNoFlushBeforeMaxItems(): void
    {
        $history = $this->createMock(TaskRunHistory::class);
        $history->expects($this->never())->method('addResolvedBatch');

        $buffer = $this->makeBuffer($history, self::createStub(TaskLogRepository::class), new TaskLogCapture(), self::createStub(BatchProgressListener::class), maxItems: 100);

        for ($i = 1; $i <= 99; $i++) {
            $buffer->add(new DeferredResolution($i, 'skipped', false, ''));
        }
    }

    public function testFlushOnMaxItems(): void
    {
        $seen = 0;
        $history = $this->createMock(TaskRunHistory::class);
        $history->expects($this->once())->method('addResolvedBatch')
            ->willReturnCallback(function (array $entries) use (&$seen): Result {
                $seen = count($entries);
                return Result::successWithArray([]);
            });

        $buffer = $this->makeBuffer($history, self::createStub(TaskLogRepository::class), new TaskLogCapture(), self::createStub(BatchProgressListener::class), maxItems: 100);

        for ($i = 1; $i <= 100; $i++) {
            $buffer->add(new DeferredResolution($i, 'skipped', false, ''));
        }

        self::assertSame(100, $seen);
    }

    public function testAgeTriggerFlushesWithoutReachingCount(): void
    {
        $seen = 0;
        $history = $this->createMock(TaskRunHistory::class);
        $history->expects($this->once())->method('addResolvedBatch')
            ->willReturnCallback(function (array $entries) use (&$seen): Result {
                $seen = count($entries);
                return Result::successWithArray([]);
            });

        $buffer = $this->makeBuffer($history, self::createStub(TaskLogRepository::class), new TaskLogCapture(), self::createStub(BatchProgressListener::class), maxItems: 100, maxAge: 2.0);

        $this->now = 0.0;
        $buffer->add(new DeferredResolution(1, 'skipped', false, ''));
        $this->now = 3.0; // exceeds the 2.0s age window
        $buffer->add(new DeferredResolution(2, 'skipped', false, ''));

        self::assertSame(2, $seen);
    }

    /**
     * A group that waits is held for a stop, which writes it and its status messages before the
     * process ends, so a stopped run keeps the files it finished; once written it is let go, and
     * the next stop writes nothing twice.
     */
    public function testAStopWritesTheGroupThatWaitsOnce(): void
    {
        $seen = [];
        $history = $this->createMock(TaskRunHistory::class);
        $history->expects($this->once())->method('addResolvedBatch')
            ->willReturnCallback(function (array $entries) use (&$seen): Result {
                $seen = array_column($entries, 'mediaFileId');
                return Result::successWithArray([]);
            });
        $emitted = [];
        $listener = self::createStub(BatchProgressListener::class);
        $listener->method('onFileStatusBatch')->willReturnCallback(static function (string $status, array $ids) use (&$emitted): void {
            $emitted[] = [$status, $ids];
        });
        $stop = new RunStopWrites(self::createStub(LoggerInterface::class), self::createStub(\App\Core\Database\MainConnection::class));
        $buffer = $this->makeBuffer($history, self::createStub(TaskLogRepository::class), new TaskLogCapture(), $listener, stopWrites: $stop);

        self::assertFalse($stop->holdsAny(), 'nothing is held before a file waits');
        $buffer->add(new DeferredResolution(7, 'skipped', false, ''));
        $buffer->add(new DeferredResolution(8, 'skipped', false, ''));
        self::assertTrue($stop->holdsAny(), 'a group that waits is held for a stop');

        $stop->writeNow();
        $stop->writeNow();
        $buffer->flush();

        self::assertSame([7, 8], $seen);
        self::assertSame([['skipped', [7, 8]]], $emitted);
        self::assertFalse($stop->holdsAny());
    }

    /** A group written at its count is let go by the stop, which then has nothing to write. */
    public function testAGroupWrittenAtItsCountIsLetGo(): void
    {
        $history = $this->createMock(TaskRunHistory::class);
        $history->expects($this->once())->method('addResolvedBatch')->willReturn(Result::successWithArray([]));
        $stop = new RunStopWrites(self::createStub(LoggerInterface::class), self::createStub(\App\Core\Database\MainConnection::class));
        $buffer = $this->makeBuffer($history, self::createStub(TaskLogRepository::class), new TaskLogCapture(), self::createStub(BatchProgressListener::class), maxItems: 2, stopWrites: $stop);

        $buffer->add(new DeferredResolution(1, 'skipped', false, ''));
        $buffer->add(new DeferredResolution(2, 'skipped', false, ''));

        self::assertFalse($stop->holdsAny());
        $stop->writeNow();
    }

    /**
     * The run asks as each file starts, so a group whose first file waited its time is written
     * then, and not held through the files after it.
     */
    public function testAGroupDueIsWrittenWhenTheNextFileStarts(): void
    {
        $writes = 0;
        $history = $this->createMock(TaskRunHistory::class);
        $history->expects($this->once())->method('addResolvedBatch')
            ->willReturnCallback(function () use (&$writes): Result {
                $writes++;
                return Result::successWithArray([]);
            });
        $buffer = $this->makeBuffer($history, self::createStub(TaskLogRepository::class), new TaskLogCapture(), self::createStub(BatchProgressListener::class), maxAge: 1.0);

        $this->now = 10.0;
        $buffer->add(new DeferredResolution(1, 'skipped', false, ''));
        $this->now = 10.9;
        $buffer->flushIfDue();
        self::assertSame(0, $writes, 'a group younger than its time waits');
        $this->now = 11.0;
        $buffer->flushIfDue();
        self::assertSame(1, $writes);
        $buffer->flushIfDue();
    }

    public function testExplicitFlushWritesBufferedEntries(): void
    {
        $seen = 0;
        $history = $this->createMock(TaskRunHistory::class);
        $history->expects($this->once())->method('addResolvedBatch')
            ->willReturnCallback(function (array $entries) use (&$seen): Result {
                $seen = count($entries);
                return Result::successWithArray([]);
            });

        $buffer = $this->makeBuffer($history, self::createStub(TaskLogRepository::class), new TaskLogCapture(), self::createStub(BatchProgressListener::class), maxItems: 100);

        $buffer->add(new DeferredResolution(1, 'skipped', false, ''));
        $buffer->add(new DeferredResolution(2, 'evaluated', false, ''));
        $buffer->add(new DeferredResolution(3, 'skipped', false, ''));
        $buffer->flush();

        self::assertSame(3, $seen);
    }

    public function testFlushPreservesEvaluatedFalseMatchEffect(): void
    {
        $captured = [];
        $history = $this->createMock(TaskRunHistory::class);
        $history->expects($this->once())->method('addResolvedBatch')
            ->willReturnCallback(function (array $entries) use (&$captured): Result {
                $captured = $entries;
                return Result::successWithArray([0 => false]);
            });
        $buffer = $this->makeBuffer(
            $history,
            self::createStub(TaskLogRepository::class),
            new TaskLogCapture(),
            self::createStub(BatchProgressListener::class),
            maxItems: 100,
        );

        $buffer->add(new DeferredResolution(7, 'evaluated', false, '', false));
        $buffer->flush();

        $entry = $captured[0] ?? null;
        self::assertIsArray($entry);
        self::assertFalse($entry['matched']);
    }

    public function testFlushIsIdempotent(): void
    {
        $history = $this->createMock(TaskRunHistory::class);
        $history->expects($this->once())->method('addResolvedBatch')
            ->willReturn(Result::successWithArray([]));

        $buffer = $this->makeBuffer($history, self::createStub(TaskLogRepository::class), new TaskLogCapture(), self::createStub(BatchProgressListener::class), maxItems: 100);

        $buffer->add(new DeferredResolution(1, 'skipped', false, ''));
        $buffer->add(new DeferredResolution(2, 'skipped', false, ''));
        $buffer->flush();
        $buffer->flush(); // second flush must be a no-op (buffer already empty)
    }

    public function testBufferEmptyAfterFlushSoNextFlushIsSeparate(): void
    {
        $counts = [];
        $history = $this->createMock(TaskRunHistory::class);
        $history->expects($this->exactly(2))->method('addResolvedBatch')
            ->willReturnCallback(function (array $entries) use (&$counts): Result {
                $counts[] = count($entries);
                return Result::successWithArray([]);
            });

        $buffer = $this->makeBuffer($history, self::createStub(TaskLogRepository::class), new TaskLogCapture(), self::createStub(BatchProgressListener::class), maxItems: 100);

        $buffer->add(new DeferredResolution(1, 'skipped', false, ''));
        $buffer->add(new DeferredResolution(2, 'skipped', false, ''));
        $buffer->flush();
        $buffer->add(new DeferredResolution(3, 'skipped', false, ''));
        $buffer->flush();

        self::assertSame([2, 1], $counts);
    }

    // Mechanics

    public function testHistoryEntryStoresLogAndDropsMarker(): void
    {
        $history = self::createStub(TaskRunHistory::class);
        $history->method('addResolvedBatch')->willReturn(Result::successWithArray([0 => 777]));

        $writtenJobFileId = 0;
        $logRepo = $this->createMock(TaskLogRepository::class);
        $logRepo->expects($this->once())->method('writeFileLogBatch')
            ->willReturnCallback(function (array $entries) use (&$writtenJobFileId): Result {
                $first = $entries[0];
                self::assertIsArray($first);
                $writtenJobFileId = $first['jobFileId'];
                self::assertSame('hello world', $first['rawOutput']);
                return Result::successWithArray([0 => true]);
            });

        $capture = new TaskLogCapture();
        $buffer = $this->makeBuffer($history, $logRepo, $capture, self::createStub(BatchProgressListener::class), maxItems: 100);

        $buffer->add(new DeferredResolution(42, 'evaluated', true, 'hello world'));
        $buffer->flush();

        self::assertSame(777, $writtenJobFileId);
        self::assertSame(FileLogMarker::line(777), $capture->flushJobLogBuffer());
    }

    public function testFailedLogWriteFoldsRawTextInsteadOfMarker(): void
    {
        $history = self::createStub(TaskRunHistory::class);
        $history->method('addResolvedBatch')->willReturn(Result::successWithArray([0 => 777]));

        $logRepo = self::createStub(TaskLogRepository::class);
        $logRepo->method('writeFileLogBatch')->willReturn(Result::successWithArray([0 => false])); // write failed

        $capture = new TaskLogCapture();
        $buffer = $this->makeBuffer($history, $logRepo, $capture, self::createStub(BatchProgressListener::class), maxItems: 100);

        $buffer->add(new DeferredResolution(42, 'evaluated', true, 'unlost text'));
        $buffer->flush();

        // The raw text is folded inline (no marker) so nothing is lost.
        $folded = $capture->flushJobLogBuffer();
        self::assertSame('unlost text', $folded);
        self::assertStringNotContainsString('@@FILE_LOG_REF', (string) $folded);
    }

    /** A missing SQLite row folds its text while a stored neighbor earns a marker. */
    public function testMissingFileRowFoldsTextWithTheRealLogRepository(): void
    {
        $db = new SqliteConnection(':memory:');
        try {
            $db->exec("ATTACH DATABASE ':memory:' AS runtime");
            $db->exec('CREATE TABLE runtime.job_files (id INTEGER PRIMARY KEY, raw_output TEXT, created_at TEXT)');
            $db->exec('INSERT INTO runtime.job_files (id) VALUES (1)');
            $main = self::createStub(MainDatabase::class);
            $main->method('getDb')->willReturn($db);
            $repo = new TaskLogRepository($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
            $history = self::createStub(TaskRunHistory::class);
            $history->method('addResolvedBatch')->willReturn(Result::successWithArray([1, 999]));
            $capture = new TaskLogCapture();
            $buffer = $this->makeBuffer($history, $repo, $capture, self::createStub(BatchProgressListener::class));

            $buffer->add(new DeferredResolution(1, 'evaluated', true, 'stored output'));
            $buffer->add(new DeferredResolution(2, 'evaluated', true, 'preserved output'));
            $buffer->flush();

            self::assertSame(FileLogMarker::line(1) . "\n" . 'preserved output', $capture->flushJobLogBuffer());
            $stored = $repo->getFileLog(1);
            self::assertTrue($stored->isSuccess());
            self::assertSame('stored output', $stored->getValue());
        } finally {
            $db->close();
        }
    }

    public function testFailedHistoryRowFoldsCapturedLogInsteadOfDroppingIt(): void
    {
        // The entry's __file_log was cleared off the TaskRunFile at defer time, so when its
        // history row write fails (per-entry false id) the captured text must be folded
        // inline. Dropping it would break the no-loss guarantee persistFileLog() honors.
        $history = self::createStub(TaskRunHistory::class);
        $history->method('addResolvedBatch')->willReturn(Result::successWithArray([0 => false]));

        $logRepo = $this->createMock(TaskLogRepository::class);
        $logRepo->expects($this->never())->method('writeFileLogBatch');

        $capture = new TaskLogCapture();
        $buffer = $this->makeBuffer($history, $logRepo, $capture, self::createStub(BatchProgressListener::class), maxItems: 100);

        $buffer->add(new DeferredResolution(42, 'evaluated', true, 'must not vanish'));
        $buffer->flush();

        self::assertSame('must not vanish', $capture->flushJobLogBuffer());
    }

    public function testFailedHistoryBatchFoldsEveryCapturedLog(): void
    {
        // Whole-transaction failure: every writeHistory entry's captured text folds.
        $history = self::createStub(TaskRunHistory::class);
        $history->method('addResolvedBatch')->willReturn(Result::databaseFailure('txn failed'));

        $logRepo = $this->createMock(TaskLogRepository::class);
        $logRepo->expects($this->never())->method('writeFileLogBatch');

        $capture = new TaskLogCapture();
        $buffer = $this->makeBuffer($history, $logRepo, $capture, self::createStub(BatchProgressListener::class), maxItems: 100);

        $buffer->add(new DeferredResolution(1, 'evaluated', true, 'first log'));
        $buffer->add(new DeferredResolution(2, 'evaluated', true, 'second log'));
        $buffer->flush();

        $folded = (string) $capture->flushJobLogBuffer();
        self::assertStringContainsString('first log', $folded);
        self::assertStringContainsString('second log', $folded);
    }

    public function testStatusOnlyEntryWritesNoFileLog(): void
    {
        $history = self::createStub(TaskRunHistory::class);
        $history->method('addResolvedBatch')->willReturn(Result::successWithArray([0 => false]));

        $logRepo = $this->createMock(TaskLogRepository::class);
        $logRepo->expects($this->never())->method('writeFileLogBatch');

        $capture = new TaskLogCapture();
        $buffer = $this->makeBuffer($history, $logRepo, $capture, self::createStub(BatchProgressListener::class), maxItems: 100);

        $buffer->add(new DeferredResolution(42, 'skipped', false, ''));
        $buffer->flush();

        self::assertNull($capture->flushJobLogBuffer());
    }

    public function testEmitsOneBatchPerStatusGroupStrictlyAfterDbWrites(): void
    {
        $order = [];

        $history = self::createStub(TaskRunHistory::class);
        $history->method('addResolvedBatch')->willReturnCallback(function () use (&$order): Result {
            $order[] = 'db';
            return Result::successWithArray([]);
        });

        $emits = [];
        $listener = $this->createMock(BatchProgressListener::class);
        $listener->expects($this->never())->method('onFileStatusChanged');
        $listener->method('onFileStatusBatch')->willReturnCallback(function (string $status, array $ids) use (&$order, &$emits): void {
            $order[] = 'emit';
            $emits[] = [$status, $ids];
        });

        $buffer = $this->makeBuffer($history, self::createStub(TaskLogRepository::class), new TaskLogCapture(), $listener, maxItems: 100);

        $buffer->add(new DeferredResolution(11, 'skipped', false, ''));
        $buffer->add(new DeferredResolution(22, 'evaluated', false, ''));
        $buffer->add(new DeferredResolution(33, 'skipped', false, ''));
        $buffer->flush();

        self::assertSame(
            [['skipped', [11, 33]], ['evaluated', [22]]],
            $emits,
            'one batched emit per status group, ids in buffer order — never a per-entry publish',
        );
        self::assertSame('db', $order[0], 'the DB write happens before any emit');
        self::assertSame(['db', 'emit', 'emit'], $order);
    }

    // Helpers

    public function testAgeStartsWithTheFirstEntryAndIncludesTheDeadline(): void
    {
        $batches = [];
        $history = $this->createMock(TaskRunHistory::class);
        $history->expects($this->exactly(2))->method('addResolvedBatch')
            ->willReturnCallback(static function (array $entries) use (&$batches): Result {
                $batches[] = array_column($entries, 'mediaFileId');

                return Result::successWithArray([]);
            });
        $buffer = $this->makeBuffer($history, self::createStub(TaskLogRepository::class), new TaskLogCapture(), self::createStub(BatchProgressListener::class));
        $this->now = 100.0;
        $buffer->add(new DeferredResolution(1, 'skipped', false, ''));
        $this->now = 101.5;
        $buffer->add(new DeferredResolution(2, 'skipped', false, ''));
        self::assertSame([], $batches);
        $this->now = 102.0;
        $buffer->add(new DeferredResolution(3, 'skipped', false, ''));
        self::assertSame([[1, 2, 3]], $batches);
        $this->now = 200.0;
        $buffer->add(new DeferredResolution(4, 'skipped', false, ''));
        // @phpstan-ignore staticMethod.alreadyNarrowedType (the buffer runs the flush callback that appends to $batches by reference, which PHPStan does not follow)
        self::assertSame([[1, 2, 3]], $batches);
        $buffer->flush();
        self::assertSame([[1, 2, 3], [4]], $batches);
    }

    public function testBlankLogsDoNotPreventLaterEntriesFromPersisting(): void
    {
        $history = self::createStub(TaskRunHistory::class);
        $history->method('addResolvedBatch')->willReturn(Result::successWithArray([0 => 7, 1 => 8]));
        $logs = $this->createMock(TaskLogRepository::class);
        $logs->expects($this->once())->method('writeFileLogBatch')
            ->with([['jobFileId' => 8, 'rawOutput' => 'real output']])
            ->willReturn(Result::successWithArray([0 => true]));
        $buffer = $this->makeBuffer($history, $logs, new TaskLogCapture(), self::createStub(BatchProgressListener::class));

        $buffer->add(new DeferredResolution(1, 'evaluated', true, " \n\t"));
        $buffer->add(new DeferredResolution(2, 'evaluated', true, 'real output'));
        $buffer->flush();
    }

    public function testZeroHistoryIdsAndMissingLogResultsKeepOutputInline(): void
    {
        $history = self::createStub(TaskRunHistory::class);
        $history->method('addResolvedBatch')->willReturn(Result::successWithArray([0 => 0, 1 => 8]));
        $logs = $this->createMock(TaskLogRepository::class);
        $logs->expects($this->once())->method('writeFileLogBatch')
            ->with([['jobFileId' => 8, 'rawOutput' => 'second output']])
            ->willReturn(Result::successWithArray([]));
        $capture = new TaskLogCapture();
        $buffer = $this->makeBuffer($history, $logs, $capture, self::createStub(BatchProgressListener::class));

        $buffer->add(new DeferredResolution(1, 'evaluated', true, 'first output'));
        $buffer->add(new DeferredResolution(2, 'evaluated', true, 'second output'));
        $buffer->flush();

        self::assertSame("first output\nsecond output", $capture->flushJobLogBuffer());
    }

    public function testAnEmitFailureDoesNotDiscardTheNextStatusGroup(): void
    {
        $history = self::createStub(TaskRunHistory::class);
        $history->method('addResolvedBatch')->willReturn(Result::successWithArray([]));
        $statuses = [];
        $unavailable = self::createStub(BatchProgressListener::class);
        $unavailable->method('onFileStatusBatch')->willThrowException(new \RuntimeException('emit unavailable'));
        $listener = $this->createMock(BatchProgressListener::class);
        $listener->expects($this->exactly(2))->method('onFileStatusBatch')
            ->willReturnCallback(static function (string $status, array $ids) use (&$statuses, $unavailable): void {
                $statuses[] = [$status, $ids];
                if ($status === 'skipped') {
                    $unavailable->onFileStatusBatch($status, []);
                }
            });
        $buffer = $this->makeBuffer($history, self::createStub(TaskLogRepository::class), new TaskLogCapture(), $listener);

        $buffer->add(new DeferredResolution(1, 'skipped', false, ''));
        $buffer->add(new DeferredResolution(2, 'evaluated', false, ''));
        $buffer->flush();
        $buffer->flush();

        self::assertSame([['skipped', [1]], ['evaluated', [2]]], $statuses);
    }

    private function makeBuffer(
        TaskRunHistory $history,
        TaskLogRepository $logRepo,
        TaskLogCapture $capture,
        BatchProgressListener $listener,
        int $maxItems = 100,
        float $maxAge = 2.0,
        ?RunStopWrites $stopWrites = null,
    ): DeferredResolutionBuffer {
        return new DeferredResolutionBuffer(
            $history,
            $logRepo,
            $capture,
            $listener,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            $maxItems,
            $maxAge,
            fn(): float => $this->now,
            $stopWrites,
        );
    }

    public function testFlushGroupsByStatusAndLaneWithEachFilesReasonAndPersistsDeferredEffect(): void
    {
        $history = $this->createMock(TaskRunHistory::class);
        $history->expects($this->once())->method('addResolvedBatch')->willReturnCallback(static function (array $entries): Result {
            self::assertIsArray($entries[1]);
            self::assertSame('deferred', $entries[1]['effect']);
            return Result::successWithArray([]);
        });
        $emits = [];
        $listener = $this->createMock(BatchProgressListener::class);
        $listener->expects($this->exactly(3))->method('onFileStatusBatch')
            ->willReturnCallback(static function (string $status, array $ids, string $lane, array $reasons) use (&$emits): void {
                $emits[] = [$status, $ids, $lane, $reasons];
            });
        $buffer = $this->makeBuffer($history, self::createStub(TaskLogRepository::class), new TaskLogCapture(), $listener, maxItems: 100);
        $buffer->add(new DeferredResolution(1, 'skipped', false, '', lane: 'unchanged'));
        $buffer->add(new DeferredResolution(2, 'skipped', false, '', lane: 'deferred', reason: 'busy', effect: 'deferred'));
        $buffer->add(new DeferredResolution(3, 'skipped', false, '', lane: 'deferred', reason: 'modified'));
        $buffer->add(new DeferredResolution(4, 'evaluated', false, '', lane: 'unchanged'));
        $buffer->add(new DeferredResolution(5, 'skipped', false, '', lane: 'deferred', reason: 'busy', effect: 'deferred'));
        $buffer->flush();
        self::assertSame([
            ['skipped', [1], 'unchanged', []],
            ['skipped', [2, 3, 5], 'deferred', [2 => 'busy', 3 => 'modified', 5 => 'busy']],
            ['evaluated', [4], 'unchanged', []],
        ], $emits);
    }

}
