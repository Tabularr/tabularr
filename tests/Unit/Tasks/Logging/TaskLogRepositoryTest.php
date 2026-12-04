<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Logging;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Logging\LoggerInterface;
use App\Tasks\Logging\TaskLogRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class TaskLogRepositoryTest extends TestCase
{
    use AssertsResults;

    use CreatesTemporaryDirectories;

    private string $tempDir;
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('tasklog');

        $libraryDb = $this->createMainDatabase();
        $this->db = $libraryDb->getDb();

        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        self::assertSucceeded($taskDb->ensureAttached($this->db));

        // Minimal main-DB media_files table so getFileLogsByIds() can JOIN it to
        // derive the header path from media_file_id (the full schema is not needed
        // for this repository's queries).
        $this->db->exec('CREATE TABLE IF NOT EXISTS media_files (id INTEGER PRIMARY KEY, file_path TEXT)');
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
    }


    // writeJobLog / getJobLog


    public function testWriteAndReadJobLog(): void
    {
        $repo = $this->createRepo();

        $repo->writeJobLog(1, "Task started.\nProcessing files...\nTask completed.");

        $result = $repo->getJobLog(1);
        $this->assertTrue($result->isSuccess());
        $this->assertSame("Task started.\nProcessing files...\nTask completed.", $result->getValue());
    }

    public function testWriteJobLogSkipsEmptyContent(): void
    {
        $repo = $this->createRepo();

        $repo->writeJobLog(2, '   ');

        $result = $repo->getJobLog(2);
        $this->assertTrue($result->isSuccess());
        $this->assertSame('', $result->getValue());
    }

    public function testGetJobLogReturnsEmptyForNonexistentJob(): void
    {
        $repo = $this->createRepo();

        $result = $repo->getJobLog(999);
        $this->assertTrue($result->isSuccess());
        $this->assertSame('', $result->getValue());
    }

    public function testAvailableFileLogsAreJobScopedBeforeJobLogExists(): void
    {
        $repo = $this->createRepo();
        $this->db->exec("INSERT INTO media_files (id, file_path) VALUES (1, '/first.mkv'), (2, '/other.mkv')");
        $this->db->exec("INSERT INTO runtime.job_files (job_id, media_file_id, raw_output) VALUES (71, 1, 'finished first'), (72, 2, 'another job')");
        $result = $repo->getAvailableFileLogs(71);
        self::assertTrue($result->isSuccess());
        self::assertSame("File: /first.mkv\nfinished first\n", $result->getValue());
        self::assertSame('', $repo->getJobLog(71)->getValue());
        $this->db->exec("INSERT INTO runtime.job_files (job_id, media_file_id, file_path, raw_output) VALUES (71, 0, '/unresolved.mkv', 'saved unresolved')");
        $more = $repo->getAvailableFileLogs(71);
        self::assertTrue($more->isSuccess());
        self::assertStringContainsString("File: /unresolved.mkv\nsaved unresolved", $more->getValue());
    }


    // appendJobLog. The second flush of one job must not destroy the first


    /**
 * The bug this method exists for. A batch job's buffer is flushed twice. The
 * finalizer stores the whole run, then the worker's teardown stores the footer that
 * accumulated afterwards. And `writeJobLog()` REPLACES. Routing the second payload
 * through it dropped everything the first one stored.
 */
    public function testAppendJobLogKeepsWhatIsAlreadyStored(): void
    {
        $repo = $this->createRepo();

        $repo->writeJobLog(21, "Task started.\nProcessed 4,000 files.");
        $repo->appendJobLog(21, '[BatchTaskFinalizer] Finalized job 21.');

        $result = $repo->getJobLog(21);
        $this->assertTrue($result->isSuccess());
        $this->assertSame(
            "Task started.\nProcessed 4,000 files.\n[BatchTaskFinalizer] Finalized job 21.",
            $result->getValue(),
            'the tail joins the stored log on its own line, in order',
        );
    }

    /**
 * The system-task path: nothing has been stored yet, so the append IS the first
 * write. It must not open the log with a blank line, and it must create the row.
 * The dashboard's "Logs" button is gated on the row existing.
 */
    public function testAppendJobLogWritesTheRowWhenThereIsNoneYet(): void
    {
        $repo = $this->createRepo();

        $repo->appendJobLog(22, '[Enrichment] Enrichment ran in 2 lane(s).');

        $result = $repo->getJobLog(22);
        $this->assertTrue($result->isSuccess());
        $this->assertSame('[Enrichment] Enrichment ran in 2 lane(s).', $result->getValue());
    }

    /**
     * A system task flushes once, at the end, through the append. A line the background
     * runner stored during the run lands among the worker's lines by time rather than ahead
     * of all of them, and a replacing write keeps it too.
     */
    public function testARunnerLineStoredDuringTheRunSitsWhereItHappened(): void
    {
        $repo = $this->createRepo();
        $runner = '[NOTICE] 2026-10-11 14:05:10.000 +00:00: [TaskStallDuty] Task #25 is waiting for /media to answer.';
        $repo->appendRunnerLine(25, $runner);
        $repo->appendRunnerLine(26, $runner);
        $worker = "[INFO] 2026-10-11 14:05:00.000 +00:00: Worker started.\n[INFO] 2026-10-11 14:06:00.000 +00:00: Completed.";

        $repo->appendJobLog(25, $worker);
        $repo->writeJobLog(26, $worker);

        $expected = "[INFO] 2026-10-11 14:05:00.000 +00:00: Worker started.\n" . $runner . "\n[INFO] 2026-10-11 14:06:00.000 +00:00: Completed.";
        $this->assertSame($expected, self::assertSucceeded($repo->getJobLog(25)));
        $this->assertSame($expected, self::assertSucceeded($repo->getJobLog(26)));
    }

    public function testAppendJobLogSkipsEmptyContent(): void
    {
        $repo = $this->createRepo();

        $repo->writeJobLog(23, 'Task started.');
        $repo->appendJobLog(23, "  \n ");

        $result = $repo->getJobLog(23);
        $this->assertTrue($result->isSuccess());
        $this->assertSame('Task started.', $result->getValue(), 'no trailing blank line');
    }

    /**
 * A row that exists but holds nothing (an earlier empty write, a pruned payload) is
 * the same case as no row at all. The append must not lead with a newline.
 */
    public function testAppendJobLogDoesNotLeadWithANewlineOverAnEmptyRow(): void
    {
        $repo = $this->createRepo();

        $this->db->exec('INSERT INTO "runtime"."job_logs" (job_id, raw_output, created_at) VALUES (24, \'\', CURRENT_TIMESTAMP)');
        $repo->appendJobLog(24, 'first real line');

        $result = $repo->getJobLog(24);
        $this->assertTrue($result->isSuccess());
        $this->assertSame('first real line', $result->getValue());
    }


    // writeFileLog / getFileLog


    public function testWriteAndReadFileLog(): void
    {
        $this->insertJobFileRow(10, 3, 100);
        $repo = $this->createRepo();

        $writeResult = $repo->writeFileLog(10, 3, 100, "File processing log.\nConversion successful.");
        $this->assertTrue($writeResult->isSuccess());

        $result = $repo->getFileLog(10);
        $this->assertTrue($result->isSuccess());
        $this->assertSame("File processing log.\nConversion successful.", $result->getValue());
    }

    public function testWriteFileLogSkipsEmptyContent(): void
    {
        $this->insertJobFileRow(11, 4, 101);
        $repo = $this->createRepo();

        $writeResult = $repo->writeFileLog(11, 4, 101, '');
        $this->assertTrue($writeResult->isSuccess());

        $result = $repo->getFileLog(11);
        $this->assertTrue($result->isSuccess());
        $this->assertSame('', $result->getValue());
    }

    public function testGetFileLogReturnsEmptyForNonexistentRow(): void
    {
        $repo = $this->createRepo();

        $result = $repo->getFileLog(999);
        $this->assertTrue($result->isSuccess());
        $this->assertSame('', $result->getValue());
    }


    // writeFileLogBatch. The deferred-resolution batched path


    public function testWriteFileLogBatchStoresEachAndReturnsPerEntrySuccess(): void
    {
        $this->insertJobFileRow(70, 10, 700);
        $this->insertJobFileRow(71, 10, 701);
        $repo = $this->createRepo();

        $result = $repo->writeFileLogBatch([
            ['jobFileId' => 70, 'rawOutput' => 'log seventy'],
            ['jobFileId' => 71, 'rawOutput' => "log seventy-one\nsecond line"],
        ]);

        $this->assertTrue($result->isSuccess());
        $this->assertSame([0 => true, 1 => true], $result->getValue());
        $this->assertSame('log seventy', $repo->getFileLog(70)->getValue());
        $this->assertSame("log seventy-one\nsecond line", $repo->getFileLog(71)->getValue());
    }

    public function testWriteFileLogBatchEmptyIsNoOp(): void
    {
        $repo = $this->createRepo();

        $result = $repo->writeFileLogBatch([]);

        $this->assertTrue($result->isSuccess());
        $this->assertSame([], $result->getValue());
    }

    public function testWriteFileLogBatchSkipsEmptyRawOutput(): void
    {
        $this->insertJobFileRow(72, 11, 702);
        $repo = $this->createRepo();

        $result = $repo->writeFileLogBatch([
            ['jobFileId' => 72, 'rawOutput' => '   '],
        ]);

        $this->assertTrue($result->isSuccess());
        $this->assertSame([0 => false], $result->getValue(), 'blank payload is not written');
        $this->assertSame('', $repo->getFileLog(72)->getValue());
    }

    /**
 * The guard is `trim($rawOutput) === ''`, not `$rawOutput === ''`: a payload of
 * nothing but whitespace is still nothing to store. Testing it with '' alone
 * cannot tell the two apart.
 */
    public function testWriteFileLogSkipsWhitespaceOnlyContent(): void
    {
        $this->insertJobFileRow(12, 4, 102);
        $repo = $this->createRepo();

        $writeResult = $repo->writeFileLog(12, 4, 102, "  
	 ");

        $this->assertTrue($writeResult->isSuccess());
        $this->assertStringContainsString('nothing to store', $writeResult->getMessage());
        $this->assertSame('', $repo->getFileLog(12)->getValue(), 'a blank payload is never written');
    }

    /**
 * The batch's own guard is `< 1`, so id 1. The lowest id SQLite hands out.
 * Is valid and must be written. `<= 1` would silently drop the first row of a
 * fresh runtime.db.
 */
    public function testWriteFileLogBatchStoresTheLowestValidJobFileId(): void
    {
        $this->insertJobFileRow(1, 15, 1500);
        $repo = $this->createRepo();

        $result = $repo->writeFileLogBatch([['jobFileId' => 1, 'rawOutput' => 'log one']]);

        $this->assertTrue($result->isSuccess());
        $this->assertSame([0 => true], $result->getValue());
        $this->assertSame('log one', $repo->getFileLog(1)->getValue());
    }

    /**
 * A skipped entry is skipped, not a stop. The loop's `continue` becoming
 * `break` would abandon every later entry of the batch. Silently, since the
 * per-entry flags for the abandoned ones are already `false` and the
 * transaction still commits.
 */
    public function testWriteFileLogBatchSkipsABadEntryAndKeepsGoing(): void
    {
        $this->insertJobFileRow(73, 11, 703);
        $this->insertJobFileRow(74, 11, 704);
        $repo = $this->createRepo();

        $result = $repo->writeFileLogBatch([
            ['jobFileId' => 0, 'rawOutput' => 'unusable id'],
            ['jobFileId' => 73, 'rawOutput' => '   '],
            ['jobFileId' => 74, 'rawOutput' => 'log seventy-four'],
        ]);

        $this->assertTrue($result->isSuccess());
        $this->assertSame([0 => false, 1 => false, 2 => true], $result->getValue());
        $this->assertSame('log seventy-four', $repo->getFileLog(74)->getValue());
    }

    public function testWriteFileLogBatchEmptyDoesNotOpenATransaction(): void
    {
        $repo = $this->createRepo();

        $result = $repo->writeFileLogBatch([]);

        // Same [] as a batch that ran and stored nothing, so the value cannot tell
        // the no-op apart from the work. The message is what says which happened.
        $this->assertSame([], $result->getValue());
        $this->assertStringContainsString('nothing to store', $result->getMessage());
    }

    /**
 * A failed chunk aborts the whole read. Every chunk before it succeeded, so
 * inverting the check hands back a partial list that looks complete. And the
 * multi-chunk test above cannot see it, because its one matching row sits in
 * the first chunk either way.
 */
    public function testGetFileHistoryIdsWithLogsPropagatesAChunkFailure(): void
    {
        $repo = $this->createRepo();
        $this->db->exec('DROP TABLE "runtime"."job_files"');

        $result = $repo->getFileHistoryIdsWithLogs([1, 2, 3]);

        $this->assertTrue($result->isFailure(), 'a chunk that cannot be read is a failure, not an empty list');
    }

    /**
 * Same seam on the map-returning read the stitcher uses.
 */
    public function testGetFileLogsByIdsPropagatesAChunkFailure(): void
    {
        $repo = $this->createRepo();
        $this->db->exec('DROP TABLE "runtime"."job_files"');

        $result = $repo->getFileLogsByIds([1, 2, 3]);

        $this->assertTrue($result->isFailure(), 'a chunk that cannot be read is a failure, not an empty map');
    }


    // getLatestFileLogForJobAndMediaFile


    public function testGetLatestFileLogReturnsMostRecent(): void
    {
        // Use different media_file_id values to avoid unique constraint on (job_id, media_file_id)
        $this->insertJobFileRow(20, 5, 200);
        $this->insertJobFileRow(21, 5, 201);
        $repo = $this->createRepo();

        $this->assertTrue($repo->writeFileLog(20, 5, 200, 'First run log.')->isSuccess());
        $this->assertTrue($repo->writeFileLog(21, 5, 201, 'Second run log.')->isSuccess());

        $result = $repo->getLatestFileLogForJobAndMediaFile(5, 200);
        $this->assertTrue($result->isSuccess());
        $this->assertSame('First run log.', $result->getValue());

        $result2 = $repo->getLatestFileLogForJobAndMediaFile(5, 201);
        $this->assertTrue($result2->isSuccess());
        $this->assertSame('Second run log.', $result2->getValue());
    }

    public function testGetLatestFileLogReturnsEmptyWhenNoLogs(): void
    {
        $this->insertJobFileRow(30, 6, 300);
        $repo = $this->createRepo();

        $result = $repo->getLatestFileLogForJobAndMediaFile(6, 300);
        $this->assertTrue($result->isSuccess());
        $this->assertSame('', $result->getValue());
    }

    public function testGetLatestFileLogReturnsEmptyForNonexistentPair(): void
    {
        $repo = $this->createRepo();

        $result = $repo->getLatestFileLogForJobAndMediaFile(999, 999);
        $this->assertTrue($result->isSuccess());
        $this->assertSame('', $result->getValue());
    }


    // getFileHistoryIdsWithLogs


    public function testGetFileHistoryIdsWithLogsFiltersToIdsWithRawOutput(): void
    {
        $this->insertJobFileRow(40, 7, 400);
        $this->insertJobFileRow(41, 7, 401);
        $this->insertJobFileRow(42, 7, 402);
        $repo = $this->createRepo();

        // Only write logs for IDs 40 and 42
        $this->assertTrue($repo->writeFileLog(40, 7, 400, 'Some log.')->isSuccess());
        $this->assertTrue($repo->writeFileLog(42, 7, 402, 'Another log.')->isSuccess());

        $result = $repo->getFileHistoryIdsWithLogs([40, 41, 42]);
        $this->assertTrue($result->isSuccess());
        $this->assertSame([40, 42], $result->getValue());
    }

    public function testGetFileHistoryIdsWithLogsReturnsEmptyForEmptyInput(): void
    {
        $repo = $this->createRepo();

        $result = $repo->getFileHistoryIdsWithLogs([]);
        $this->assertTrue($result->isSuccess());
        $this->assertSame([], $result->getValue());
    }


    // getFileLogsByIds


    public function testGetFileLogsByIdsReturnsMapWithPathDerivedFromMediaFileId(): void
    {
        // job_files.media_file_id to media_files.file_path is the header path source.
        $this->insertMediaFileRow(500, '/media/fifty.mkv');
        $this->insertMediaFileRow(502, '/media/fifty-two.mkv');
        // 501 intentionally has no media_files row to path derives to ''.
        $this->insertJobFileRow(50, 8, 500);
        $this->insertJobFileRow(51, 8, 501);
        $this->insertJobFileRow(52, 8, 502);
        $repo = $this->createRepo();

        $this->assertTrue($repo->writeFileLog(50, 8, 500, 'Log fifty.')->isSuccess());
        $this->assertTrue($repo->writeFileLog(51, 8, 501, 'Log fifty-one.')->isSuccess());
        $this->assertTrue($repo->writeFileLog(52, 8, 502, "Log fifty-two.\nsecond line")->isSuccess());

        // 999 has no job_files row. Absent from the map.
        $result = $repo->getFileLogsByIds([50, 51, 52, 999]);
        $this->assertTrue($result->isSuccess());
        $this->assertSame(
            [
                50 => ['file_path' => '/media/fifty.mkv', 'raw_output' => 'Log fifty.'],
                51 => ['file_path' => '', 'raw_output' => 'Log fifty-one.'],
                52 => ['file_path' => '/media/fifty-two.mkv', 'raw_output' => "Log fifty-two.\nsecond line"],
            ],
            $result->getValue(),
        );
    }

    public function testGetFileLogsByIdsExcludesRowsWithoutRawOutput(): void
    {
        $this->insertMediaFileRow(600, '/media/sixty.mkv');
        $this->insertJobFileRow(60, 9, 600);
        $this->insertJobFileRow(61, 9, 601); // no raw_output written
        $repo = $this->createRepo();

        $this->assertTrue($repo->writeFileLog(60, 9, 600, 'Only sixty logged.')->isSuccess());

        $result = $repo->getFileLogsByIds([60, 61]);
        $this->assertTrue($result->isSuccess());
        $this->assertSame(
            [60 => ['file_path' => '/media/sixty.mkv', 'raw_output' => 'Only sixty logged.']],
            $result->getValue(),
        );
    }

    public function testGetFileLogsByIdsReturnsEmptyForEmptyInput(): void
    {
        $repo = $this->createRepo();

        $result = $repo->getFileLogsByIds([]);
        $this->assertTrue($result->isSuccess());
        $this->assertSame([], $result->getValue());
    }

    /**
     * A run with more files than SQLITE_MAX_VARIABLE_NUMBER (32766) must not bind
     * one placeholder per id in a single IN-list, or prepare() fails outright.
 * The stitcher then rendered every marker as "no longer available" and the
 * whole job's per-file output silently vanished from the log view. A real
 * 34,278-file job hit this.
 */
    public function testGetFileLogsByIdsHandlesIdSetLargerThanSqliteVariableLimit(): void
    {
        $this->insertMediaFileRow(800, '/media/eighty.mkv');
        $this->insertJobFileRow(80, 12, 800);
        $repo = $this->createRepo();
        $this->assertTrue($repo->writeFileLog(80, 12, 800, 'Log eighty.')->isSuccess());

        // 40,000 ids. Past the 32,766 bind-variable ceiling. Only id 80 exists;
        // the rest simply do not match, exactly as a pruned per-file log would not.
        $ids = range(80, 40079);

        $result = $repo->getFileLogsByIds($ids);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(
            [80 => ['file_path' => '/media/eighty.mkv', 'raw_output' => 'Log eighty.']],
            $result->getValue(),
        );
    }

    /** Same bind-variable ceiling, on the sibling id-only query. */
    public function testGetFileHistoryIdsWithLogsHandlesIdSetLargerThanSqliteVariableLimit(): void
    {
        $this->insertMediaFileRow(900, '/media/ninety.mkv');
        $this->insertJobFileRow(90, 13, 900);
        $repo = $this->createRepo();
        $this->assertTrue($repo->writeFileLog(90, 13, 900, 'Log ninety.')->isSuccess());

        $result = $repo->getFileHistoryIdsWithLogs(range(90, 40089));

        $this->assertTrue($result->isSuccess());
        $this->assertSame([90], $result->getValue());
    }


    // Helpers


    private function createRepo(): TaskLogRepository
    {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);

        return new TaskLogRepository(
            $libraryDb,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    private function insertJobFileRow(int $id, int $jobId, int $mediaFileId): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO "runtime"."job_files" (id, job_id, media_file_id, status)
             VALUES (:id, :job_id, :media_file_id, :status)',
        );
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':job_id', $jobId, SQLITE3_INTEGER);
        $stmt->bindValue(':media_file_id', $mediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':status', 'queued', SQLITE3_TEXT);
        $stmt->execute();
    }

    /**
 * Minimal media_files row so getFileLogsByIds() can derive the header path
 * from media_file_id (the JOIN only touches id + file_path).
 */
    private function insertMediaFileRow(int $id, string $filePath): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO media_files (id, file_path) VALUES (:id, :file_path)',
        );
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':file_path', $filePath, SQLITE3_TEXT);
        $stmt->execute();
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }

    /** A refused insert or replacement reports the job and keeps any stored output. */
    #[\PHPUnit\Framework\Attributes\DataProvider('jobLogExecutionFailures')]
    public function testRefusedJobLogWriteNamesTheJob(string $method, bool $existing): void
    {
        $repo = $this->createRepo();
        if ($existing) {
            $repo->writeJobLog(86, 'original output');
        }
        $operation = $existing ? 'UPDATE' : 'INSERT';
        /* sql-identifier: the operation is one of the two literal trigger events above */
        $this->db->exec("CREATE TRIGGER runtime.refuse_job_log BEFORE {$operation} ON job_logs BEGIN SELECT RAISE(ABORT, 'log refused'); END");
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            $method . ' execute failed for jobId=86: log refused',
            'TaskLogRepository',
        );
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $writer = new TaskLogRepository($main, $logger, new SqliteRunnerFactory());

        $writer->$method(86, 'lost output');

        self::assertSame($existing ? 'original output' : '', self::assertSucceeded($repo->getJobLog(86)));
    }

    /**
     * Supplies refused inserts and updates for both job log writers.
     * @return iterable<string, array{string, bool}>
     */
    public static function jobLogExecutionFailures(): iterable
    {
        foreach (['writeJobLog', 'appendJobLog'] as $method) {
            yield $method . ' insert' => [$method, false];
            yield $method . ' update' => [$method, true];
        }
    }

    /** A missing file row returns a failure so the caller preserves the text. */
    public function testMissingFileRowDoesNotReportStoredLog(): void
    {
        $result = $this->createRepo()->writeFileLog(999, 1, 1, 'lost output');

        self::assertTrue($result->isDatabaseFailure());
        self::assertStringContainsString('jobFileId=999', $result->getMessage());
    }

    /** A missing batch row stays false while its neighbors persist. */
    public function testMissingFileRowDoesNotReportStoredBatchLog(): void
    {
        $this->insertJobFileRow(1, 1, 1);
        $this->insertJobFileRow(2, 1, 2);
        $repo = $this->createRepo();

        $result = $repo->writeFileLogBatch([
            ['jobFileId' => 1, 'rawOutput' => 'first output'],
            ['jobFileId' => 999, 'rawOutput' => 'lost output'],
            ['jobFileId' => 2, 'rawOutput' => 'last output'],
        ]);

        self::assertSame([true, false, true], self::assertSucceeded($result));
        self::assertSame('writeFileLogBatch stored 2 file log(s).', $result->getMessage());
        self::assertSame('first output', self::assertSucceeded($repo->getFileLog(1)));
        self::assertSame('last output', self::assertSucceeded($repo->getFileLog(2)));
    }

    /** An ignored update returns no persistence claim even when the row exists. */
    public function testIgnoredFileLogUpdateIsNotReportedAsStored(): void
    {
        $this->insertJobFileRow(1, 1, 1);
        $this->db->exec('CREATE TRIGGER runtime.ignore_file_log BEFORE UPDATE ON job_files BEGIN SELECT RAISE(IGNORE); END');
        $repo = $this->createRepo();

        self::assertTrue($repo->writeFileLog(1, 1, 1, 'lost output')->isDatabaseFailure());
        self::assertSame([false], self::assertSucceeded($repo->writeFileLogBatch([
            ['jobFileId' => 1, 'rawOutput' => 'lost output'],
        ])));
        self::assertSame('', self::assertSucceeded($repo->getFileLog(1)));
    }

    /** An existing row accepts repeated output on both file log paths. */
    public function testRepeatedFileLogOutputStillReportsSuccess(): void
    {
        $this->insertJobFileRow(1, 1, 1);
        $repo = $this->createRepo();

        self::assertSucceeded($repo->writeFileLog(1, 1, 1, 'same output'));
        self::assertSucceeded($repo->writeFileLog(1, 1, 1, 'same output'));
        self::assertSame([true], self::assertSucceeded($repo->writeFileLogBatch([
            ['jobFileId' => 1, 'rawOutput' => 'same output'],
        ])));
        self::assertSame('same output', self::assertSucceeded($repo->getFileLog(1)));
    }

    /** SQLite refuses a single file log without returning persistence success. */
    public function testRefusedFileLogIsNotReportedAsSuccess(): void
    {
        $this->insertJobFileRow(1, 1, 1);
        $this->db->exec("CREATE TRIGGER runtime.refuse_file_log BEFORE UPDATE ON job_files BEGIN SELECT RAISE(ABORT, 'log refused'); END");
        self::assertTrue($this->createRepo()->writeFileLog(1, 1, 1, 'output')->isDatabaseFailure());
    }

    /** A refused batch entry stays false while the neighboring entry persists. */
    public function testRefusedBatchEntryKeepsTheOtherFileLog(): void
    {
        $this->insertJobFileRow(1, 1, 1);
        $this->insertJobFileRow(2, 1, 2);
        $this->db->exec("CREATE TRIGGER runtime.refuse_file_log BEFORE UPDATE ON job_files WHEN NEW.id = 1 BEGIN SELECT RAISE(ABORT, 'log refused'); END");
        $repo = $this->createRepo();
        $result = $repo->writeFileLogBatch([['jobFileId' => 1, 'rawOutput' => 'refused'], ['jobFileId' => 2, 'rawOutput' => 'saved']]);
        self::assertSame([false, true], self::assertSucceeded($result));
        self::assertSame('saved', self::assertSucceeded($repo->getFileLog(2)));
    }

    /** A missing table refuses both single and batch file log writes. */
    public function testFileLogPreparationFailuresAreNotReportedAsSuccess(): void
    {
        $this->db->exec('DROP TABLE runtime.job_files');
        $repo = $this->createRepo();
        self::assertTrue($repo->writeFileLog(1, 1, 1, 'output')->isDatabaseFailure());
        self::assertTrue($repo->writeFileLogBatch([['jobFileId' => 1, 'rawOutput' => 'output']])->isDatabaseFailure());
    }

    /** A deferred constraint rejects the batch transaction after its updates succeed. */
    public function testFileLogBatchCommitFailureIsNotReportedAsSuccess(): void
    {
        $this->insertJobFileRow(1, 1, 1);
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec('CREATE TABLE runtime.parents (id INTEGER PRIMARY KEY)');
        $this->db->exec('CREATE TABLE runtime.children (parent_id INTEGER REFERENCES parents(id) DEFERRABLE INITIALLY DEFERRED)');
        $this->db->exec('CREATE TRIGGER runtime.defer_log_failure AFTER UPDATE ON job_files BEGIN INSERT INTO children VALUES (999); END');
        $repo = $this->createRepo();
        self::assertTrue($repo->writeFileLogBatch([['jobFileId' => 1, 'rawOutput' => 'output']])->isDatabaseFailure());
        self::assertSame('', self::assertSucceeded($repo->getFileLog(1)));
    }

    /** Job log writes report a missing table through the logger once, before merging. */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedJobLogWrites')]
    public function testJobLogWriteFailuresAreLogged(string $method): void
    {
        $this->db->exec('DROP TABLE runtime.job_logs');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->stringContains('write lock failed'), $this->anything());
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $repo = new TaskLogRepository($main, $logger, new SqliteRunnerFactory());
        $repo->$method(1, 'output');
    }

    /**
     * Supplies preparation failures for the replacing and appending job log writes.
     * @return iterable<string, array{string}>
     */
    public static function refusedJobLogWrites(): iterable
    {
        foreach (['writeJobLog', 'appendJobLog'] as $method) {
            yield $method . ' prepare' => [$method];
        }
    }


    /** A standalone log merge locks runtime while another connection can still write main. */
    public function testTopLevelMergeLeavesMainWritable(): void
    {
        $repo = $this->createRepo();
        $repo->writeJobLog(91, 'stored');
        $other = new SqliteConnection($this->tempDir . '/tabularr.db');
        $other->busyTimeout(0);
        $runtime = new SqliteConnection($this->tempDir . '/runtime.db');
        $runtime->busyTimeout(0);
        $mainWritable = null;
        $runtimeWritable = null;
        $merge = new \ReflectionMethod(TaskLogRepository::class, 'storeMerged');
        try {
            $merge->invoke($repo, 91, static function (string $stored) use ($other, $runtime, &$mainWritable, &$runtimeWritable): string {
                $mainWritable = $other->exec("INSERT INTO media_files (id, file_path) VALUES (91, '/concurrent.mkv')");
                $runtimeWritable = $runtime->exec("UPDATE job_logs SET raw_output = 'concurrent' WHERE job_id = 91");
                return $stored . "\nmerged";
            }, 'test merge');
            self::assertTrue($mainWritable);
            self::assertFalse($runtimeWritable);
            self::assertSame("stored\nmerged", self::assertSucceeded($repo->getJobLog(91)));
            self::assertSame('/concurrent.mkv', $this->db->querySingle('SELECT file_path FROM media_files WHERE id = 91'));
        } finally {
            $runtime->close();
            $other->close();
        }
    }

    /** A failed upsert rolls back changes made before SQLite raises its failure. */
    #[\PHPUnit\Framework\Attributes\DataProvider('mergedJobLogWriters')]
    public function testFailedMergeUpsertRestoresTheStoredLog(string $method): void
    {
        $repo = $this->createRepo();
        $repo->writeJobLog(92, 'stored');
        $repo->writeJobLog(93, 'neighbor');
        self::assertTrue($this->db->exec("CREATE TRIGGER runtime.fail_merged_log AFTER UPDATE ON job_logs WHEN NEW.job_id = 92 BEGIN UPDATE job_logs SET raw_output = 'partial' WHERE job_id = 93; SELECT RAISE(FAIL, 'merge refused'); END"));
        $repo->$method(92, 'replacement');
        self::assertSame('stored', self::assertSucceeded($repo->getJobLog(92)));
        self::assertSame('neighbor', self::assertSucceeded($repo->getJobLog(93)));
        self::assertTrue($this->db->exec('BEGIN'));
        self::assertTrue($this->db->exec('ROLLBACK'));
    }

    /** Both log writers remain subject to an enclosing transaction's rollback. */
    #[\PHPUnit\Framework\Attributes\DataProvider('mergedJobLogWriters')]
    public function testNestedMergeDoesNotCommitItsOwner(string $method): void
    {
        $repo = $this->createRepo();
        $repo->writeJobLog(94, 'stored');
        $this->db->enableExceptions(true);
        self::assertTrue($this->db->exec('BEGIN'));
        $repo->$method(94, 'new output');
        self::assertStringContainsString('new output', self::assertSucceeded($repo->getJobLog(94)));
        self::assertTrue($this->db->enableExceptions(true));
        self::assertTrue($this->db->exec('ROLLBACK'));
        self::assertSame('stored', self::assertSucceeded($repo->getJobLog(94)));
    }

    /** @return iterable<string, array{string}> */
    public static function mergedJobLogWriters(): iterable
    {
        yield 'replace' => ['writeJobLog'];
        yield 'append' => ['appendJobLog'];
    }
}
