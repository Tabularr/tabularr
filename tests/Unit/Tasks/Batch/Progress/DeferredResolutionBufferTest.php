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
use App\Tasks\Execution\History\TaskRunHistory;
use App\Tasks\Logging\FileLogMarker;
use App\Tasks\Logging\TaskLogRepository;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the deferred-resolution buffer, which writes each file's result as the file ends and
 * gathers only the live status messages. A real {@see
 * TaskLogCapture} (final) stands in for the job-log sink so the marker-vs-fold branch is asserted
 * against the actual buffered text.
 */
final class DeferredResolutionBufferTest extends TestCase
{
    private float $now = 0.0;

    // Writes and messages

    /** A run stopped before the buffer flushes still keeps the result of every file that ended. */
    public function testEachResultIsWrittenAsItsFileEndsBeforeAnyFlush(): void
    {
        $written = [];
        $history = $this->createMock(TaskRunHistory::class);
        $history->expects($this->exactly(3))->method('addResolvedBatch')
            ->willReturnCallback(static function (array $entries) use (&$written): Result {
                $written[] = array_column($entries, 'mediaFileId');
                return Result::successWithArray([]);
            });
        $buffer = $this->makeBuffer($history, self::createStub(TaskLogRepository::class), new TaskLogCapture(), self::createStub(BatchProgressListener::class), maxItems: 100);

        $buffer->add(new DeferredResolution(1, 'skipped', false, ''));
        $buffer->add(new DeferredResolution(2, 'evaluated', false, ''));
        $buffer->add(new DeferredResolution(3, 'skipped', false, ''));

        self::assertSame([[1], [2], [3]], $written);
    }

    public function testNoMessageBeforeMaxItems(): void
    {
        $listener = $this->createMock(BatchProgressListener::class);
        $listener->expects($this->never())->method('onFileStatusBatch');
        $buffer = $this->makeBuffer($this->writingHistory(), self::createStub(TaskLogRepository::class), new TaskLogCapture(), $listener, maxItems: 100);

        for ($i = 1; $i <= 99; $i++) {
            $buffer->add(new DeferredResolution($i, 'skipped', false, ''));
        }
    }

    public function testMessageOnMaxItems(): void
    {
        $seen = 0;
        $listener = $this->createMock(BatchProgressListener::class);
        $listener->expects($this->once())->method('onFileStatusBatch')
            ->willReturnCallback(static function (string $status, array $ids) use (&$seen): void {
                $seen = count($ids);
            });
        $buffer = $this->makeBuffer($this->writingHistory(), self::createStub(TaskLogRepository::class), new TaskLogCapture(), $listener, maxItems: 100);

        for ($i = 1; $i <= 100; $i++) {
            $buffer->add(new DeferredResolution($i, 'skipped', false, ''));
        }

        self::assertSame(100, $seen);
    }

    public function testAgeTriggerSendsWithoutReachingCount(): void
    {
        $seen = 0;
        $listener = $this->createMock(BatchProgressListener::class);
        $listener->expects($this->once())->method('onFileStatusBatch')
            ->willReturnCallback(static function (string $status, array $ids) use (&$seen): void {
                $seen = count($ids);
            });
        $buffer = $this->makeBuffer($this->writingHistory(), self::createStub(TaskLogRepository::class), new TaskLogCapture(), $listener, maxItems: 100, maxAge: 2.0);

        $this->now = 0.0;
        $buffer->add(new DeferredResolution(1, 'skipped', false, ''));
        $this->now = 3.0; // past the 2.0 s window
        $buffer->add(new DeferredResolution(2, 'skipped', false, ''));

        self::assertSame(2, $seen);
    }

    public function testExplicitFlushSendsTheWaitingMessages(): void
    {
        $ids = [];
        $listener = $this->createMock(BatchProgressListener::class);
        $listener->expects($this->exactly(2))->method('onFileStatusBatch')
            ->willReturnCallback(static function (string $status, array $group) use (&$ids): void {
                $ids = [...$ids, ...$group];
            });
        $buffer = $this->makeBuffer($this->writingHistory(), self::createStub(TaskLogRepository::class), new TaskLogCapture(), $listener, maxItems: 100);

        $buffer->add(new DeferredResolution(1, 'skipped', false, ''));
        $buffer->add(new DeferredResolution(2, 'evaluated', false, ''));
        $buffer->add(new DeferredResolution(3, 'skipped', false, ''));
        $buffer->flush();

        self::assertSame([1, 3, 2], $ids);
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
        $listener = $this->createMock(BatchProgressListener::class);
        $listener->expects($this->once())->method('onFileStatusBatch');

        $buffer = $this->makeBuffer($this->writingHistory(), self::createStub(TaskLogRepository::class), new TaskLogCapture(), $listener, maxItems: 100);

        $buffer->add(new DeferredResolution(1, 'skipped', false, ''));
        $buffer->add(new DeferredResolution(2, 'skipped', false, ''));
        $buffer->flush();
        $buffer->flush(); // second flush must be a no-op (buffer already empty)
    }

    public function testBufferEmptyAfterFlushSoNextFlushIsSeparate(): void
    {
        $counts = [];
        $listener = $this->createMock(BatchProgressListener::class);
        $listener->expects($this->exactly(2))->method('onFileStatusBatch')
            ->willReturnCallback(static function (string $status, array $ids) use (&$counts): void {
                $counts[] = count($ids);
            });

        $buffer = $this->makeBuffer($this->writingHistory(), self::createStub(TaskLogRepository::class), new TaskLogCapture(), $listener, maxItems: 100);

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
            $history->method('addResolvedBatch')->willReturn(Result::successWithArray([1]), Result::successWithArray([999]));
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
        self::assertSame(['db', 'db', 'db', 'emit', 'emit'], $order);
    }

    // Helpers

    public function testAgeStartsWithTheFirstEntryAndIncludesTheDeadline(): void
    {
        $batches = [];
        $listener = $this->createMock(BatchProgressListener::class);
        $listener->expects($this->exactly(2))->method('onFileStatusBatch')
            ->willReturnCallback(static function (string $status, array $ids) use (&$batches): void {
                $batches[] = $ids;
            });
        $buffer = $this->makeBuffer($this->writingHistory(), self::createStub(TaskLogRepository::class), new TaskLogCapture(), $listener);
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
        $history->method('addResolvedBatch')->willReturn(Result::successWithArray([7]), Result::successWithArray([8]));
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
        $history->method('addResolvedBatch')->willReturn(Result::successWithArray([0]), Result::successWithArray([8]));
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
        );
    }

    public function testFlushGroupsByStatusAndLaneWithEachFilesReasonAndPersistsDeferredEffect(): void
    {
        $effects = [];
        $history = $this->createMock(TaskRunHistory::class);
        $history->expects($this->exactly(5))->method('addResolvedBatch')->willReturnCallback(static function (array $entries) use (&$effects): Result {
            self::assertIsArray($entries[0]);
            self::assertIsInt($entries[0]['mediaFileId']);
            $effects[$entries[0]['mediaFileId']] = $entries[0]['effect'];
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
        self::assertSame('deferred', $effects[2]);
    }

    private function writingHistory(): TaskRunHistory
    {
        $history = self::createStub(TaskRunHistory::class);
        $history->method('addResolvedBatch')->willReturn(Result::successWithArray([]));

        return $history;
    }
}
