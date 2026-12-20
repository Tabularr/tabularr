<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Housekeeping;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteResultSet;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Tasks\Housekeeping\TaskHistoryPruner;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Pruning semantics after the task-storage split:
 *
 * - ALL per-run data (job_files, job_data_groups, job_data_group_items, job_logs) of jobs that
 * FINISHED before the age cutoff is deleted wholesale.
 * - Run data of recent or still-unfinished jobs is kept.
 * - Job metadata rows (main DB) are never deleted by the pruner.
 * - Run data whose job row no longer exists (bulk-deleted) is removed.
 */
final class TaskHistoryPrunerTest extends TestCase
{
    use AssertsResults;

    use CreatesTemporaryDirectories;

    private string $tempDir;
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('pruner');

        $libraryDb = $this->createMainDatabase();
        $this->db = $libraryDb->getDb();

        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        self::assertSucceeded($taskDb->ensureAttached($this->db));

        // The file versions a track edit's record points at, for its retention guard.
        $this->db->exec('CREATE TABLE IF NOT EXISTS media_files (id INTEGER PRIMARY KEY, deleted_at TEXT)');
        $this->db->exec(\App\Core\Database\Schema\CurrentSchema::taskTrashCopiesDdl());
        $this->db->exec(\App\Core\Database\Schema\CurrentSchema::taskTrackRevertsDdl());

        // Main-DB jobs table (normally created by SchemaMigrator).
        $this->db->exec("CREATE TABLE IF NOT EXISTS jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT, task_key TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'queued', percent INTEGER NOT NULL DEFAULT 0,
            target_count INTEGER NOT NULL DEFAULT 0, has_plan INTEGER NOT NULL DEFAULT 0, trigger_source TEXT NOT NULL DEFAULT 'manual', origin TEXT NOT NULL DEFAULT '',
            writer_handover INTEGER NOT NULL DEFAULT 0, not_before TEXT, target_summary TEXT, reviewed_at TEXT, review_source TEXT, retry_of_job_id INTEGER, real_run_of_job_id INTEGER, current_media_file_id INTEGER,
            latest_log_line TEXT, error_message TEXT,
            result_total INTEGER NOT NULL DEFAULT 0, result_processed INTEGER NOT NULL DEFAULT 0,
            result_succeeded INTEGER NOT NULL DEFAULT 0, result_failed INTEGER NOT NULL DEFAULT 0,
            result_skipped INTEGER NOT NULL DEFAULT 0, result_deferred INTEGER NOT NULL DEFAULT 0, worker_pid INTEGER, worker_start_mark TEXT NOT NULL DEFAULT '',
            cancel_requested_at TEXT, canceled_at TEXT,
            queued_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, started_at TEXT, finished_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        StoredRuns::open($this->db);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
    }

    public function testTheReturnedCountIncludesEveryAgedAndOrphanedTable(): void
    {
        $this->insertJob(1, finishedAt: gmdate('Y-m-d H:i:s', time() - 100 * 86400));
        $this->insertJobFile(1, 1, 100, 'skipped');
        $this->insertJobLog(1, 'old output');
        $this->insertJobDataGroup(1, 'old group');
        $this->insertJobFile(2, 999, 101, 'skipped');
        $this->insertJobLog(999, 'orphan output');
        $this->insertJobDataGroup(999, 'orphan group');

        $result = $this->createPrunerWithDefaults()->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(8, $result->getValue());
    }

    public function testPruneDeletesRunDataOfOldFinishedJobs(): void
    {
        $oldDate = gmdate('Y-m-d H:i:s', (int) strtotime('-60 days'));
        $this->insertJob(1, finishedAt: $oldDate);
        $this->insertJobFile(1, 1, 100, 'skipped');
        $this->insertJobFile(2, 1, 101, 'success');
        $this->insertJobLog(1, 'raw job output');
        $this->insertJobDataGroup(1, 'group-a');

        $pruner = $this->createPrunerWithDefaults();
        $ref = new ReflectionMethod($pruner, 'prune');
        $ref->invoke($pruner);

        $this->assertNull($this->getJobFileStatus(1));
        $this->assertNull($this->getJobFileStatus(2));
        $this->assertSame(0, $this->countRows('"runtime"."job_logs"', 'job_id = 1'));
        $this->assertSame(0, $this->countRows('"runtime"."job_data_groups"', 'job_id = 1'));
        $this->assertSame(0, $this->countRows('"runtime"."job_data_group_items"', 'job_id = 1'));
    }

    /**
     * The trash copies a run kept live in the main database, so its job_files rows age out
     * like any other while {@see \App\Tasks\Housekeeping\TrashRetentionSweeper} still
     * finds every copy.
     */
    public function testARunsTrashCopiesOutliveItsPrunedRows(): void
    {
        $oldDate = gmdate('Y-m-d H:i:s', (int) strtotime('-60 days'));
        $this->insertJob(20, finishedAt: $oldDate);
        $this->insertJobFile(30, 20, 300, 'success');
        $this->insertJobLog(20, 'raw output');
        $this->insertTrashCopy(20, 300);
        // An orphan run, whose job a bulk delete removed, keeps its copies the same way.
        $this->insertJobFile(40, 998, 400, 'success');
        $this->insertTrashCopy(998, 400);

        $pruner = $this->createPrunerWithDefaults();
        (new ReflectionMethod($pruner, 'prune'))->invoke($pruner);

        self::assertSame([0, 0, 0, 2], [
            $this->countRows('"runtime"."job_files"', 'id = 30'),
            $this->countRows('"runtime"."job_files"', 'id = 40'),
            $this->countRows('"runtime"."job_logs"', 'job_id = 20'),
            $this->countRows('task_trash_copies', '1 = 1'),
        ]);
    }

    public function testPruneKeepsJobMetadataRow(): void
    {
        $oldDate = gmdate('Y-m-d H:i:s', (int) strtotime('-60 days'));
        $this->insertJob(2, finishedAt: $oldDate);
        $this->insertJobFile(3, 2, 200, 'success');

        $pruner = $this->createPrunerWithDefaults();
        $ref = new ReflectionMethod($pruner, 'prune');
        $ref->invoke($pruner);

        // Run data pruned, but the durable job row in the main DB stays.
        $this->assertNull($this->getJobFileStatus(3));
        $this->assertSame('completed', $this->getJobStatus(2));
    }

    public function testPruneKeepsRunDataOfRecentJobs(): void
    {
        $recentDate = gmdate('Y-m-d H:i:s', (int) strtotime('-5 days'));
        $this->insertJob(3, finishedAt: $recentDate);
        $this->insertJobFile(4, 3, 300, 'skipped');

        $pruner = $this->createPrunerWithDefaults();
        $ref = new ReflectionMethod($pruner, 'prune');
        $ref->invoke($pruner);

        $this->assertNotNull($this->getJobFileStatus(4));
    }

    public function testPruneKeepsRunDataOfUnfinishedJobs(): void
    {
        // A genuinely unfinished job: still running, so finished_at IS NULL and
        // every timestamp it has is stale. A long run that has not emitted lately
        // looks exactly like this. Its run data must survive.

        // The status is spelled out rather than left to the helper's default:
        // 'completed' + NULL finished_at is not an unfinished job, it is the
        // corrupt terminal row {@see testPruneDeletesRunDataOfTerminalJobsWithNoFinishedAt}
        // covers, and letting the default stand here had this case asserting the
        // opposite of its own name.
        $stale = gmdate('Y-m-d H:i:s', (int) strtotime('-90 days'));
        $this->insertJob(4, finishedAt: null, createdAt: $stale, status: 'running', updatedAt: $stale);
        $this->insertJobFile(5, 4, 400, 'queued');

        $pruner = $this->createPrunerWithDefaults();
        $ref = new ReflectionMethod($pruner, 'prune');
        $ref->invoke($pruner);

        $this->assertNotNull($this->getJobFileStatus(5));
    }

    public function testPruneDeletesOrphanedRunData(): void
    {
        // Run data pointing at a job id that no longer exists.
        $this->insertJobFile(6, 999, 500, 'success');
        $this->insertJobLog(999, 'orphan log');
        $this->db->exec("INSERT INTO runtime.job_awaited_outages (job_id, connection_config_key, fingerprint, met_at) VALUES (999, 'sonarr', 'print', '2026-12-19')");

        $pruner = $this->createPrunerWithDefaults();
        $ref = new ReflectionMethod($pruner, 'prune');
        $ref->invoke($pruner);

        $this->assertNull($this->getJobFileStatus(6));
        $this->assertSame(0, $this->countRows('"runtime"."job_logs"', 'job_id = 999'));
        $this->assertSame(0, $this->countRows('runtime.job_awaited_outages', '1 = 1'));
    }

    public function testPruneWithAgeDaysZeroUsesDefaultAndStillPrunes(): void
    {
        $oldDate = gmdate('Y-m-d H:i:s', (int) strtotime('-60 days'));
        $this->insertJob(5, finishedAt: $oldDate);
        $this->insertJobFile(7, 5, 600, 'skipped');

        // readIntSetting returns 0 to falls back to default (30), so 60-day-old
        // rows are still older than the 30-day cutoff and get pruned.
        $pruner = $this->createPruner(['tasks.prune.age_days' => 0]);
        $ref = new ReflectionMethod($pruner, 'prune');
        $ref->invoke($pruner);

        $this->assertNull($this->getJobFileStatus(7));
    }


    /** A refused prune reports failure and continues deleting other eligible run data. */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedPruneWrites')]
    public function testRefusedPruneWriteReportsFailure(string $table, bool $orphan): void
    {
        $jobId = $orphan ? 999 : 1;
        if (!$orphan) {
            $this->insertJob($jobId, finishedAt: '2000-01-01 00:00:00');
        }
        $this->insertJobFile(1, $jobId, 1, 'success');
        $this->insertListedFile($jobId, 1, 1, 2, null, 1);
        $this->db->exec("INSERT INTO runtime.job_file_reasons (job_id, reason_id, summary) VALUES ({$jobId}, 1, 'Already clean')");
        $this->insertJobDataGroup($jobId, 'group');
        $this->insertJobLog($jobId, 'output');
        /* sql-identifier: the provider supplies the literal runtime table names */
        $this->db->exec("CREATE TRIGGER runtime.refuse_prune BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, 'prune refused'); END");
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            ($orphan ? 'Orphan-prune' : 'Prune') . ' write failed for ' . $table . ': prune refused',
            'TaskHistoryPruner',
        );

        $result = $this->createPruner(logger: $logger)->run();

        self::assertTrue($result->isDatabaseFailure());
        self::assertSame('One or more prune statements failed.', $result->getMessage());
        foreach (['job_listed_files', 'job_file_reasons', 'job_files', 'job_data_groups', 'job_data_group_items', 'job_logs'] as $candidate) {
            self::assertSame($candidate === $table ? 1 : 0, $this->countRows('runtime.' . $candidate, '1 = 1'), $candidate);
        }
        if (!$orphan) {
            self::assertSame('completed', $this->getJobStatus($jobId));
        }
    }

    /**
     * Supplies write refusals in each table for the result and orphan passes. The no-op pass
     * clears a run's reasons first, so their result pass refusal is the no-op test's.
     * @return iterable<string, array{string, bool}>
     */
    public static function refusedPruneWrites(): iterable
    {
        foreach (['job_listed_files', 'job_file_reasons', 'job_files', 'job_data_groups', 'job_data_group_items', 'job_logs'] as $table) {
            if ($table !== 'job_file_reasons') {
                yield $table . ' age' => [$table, false];
            }
            yield $table . ' orphan' => [$table, true];
        }
    }

    /**
     * The no-op pass clears the skipped and unchanged files of a run past its cutoff, their
     * job_files rows, and the run's reasons. A changed or failed file stays until the result
     * cutoff, and a newer run keeps everything.
     */
    public function testTheNoopPassClearsSkippedAndUnchangedFilesOfRunsPastItsCutoff(): void
    {
        $this->insertJob(1, finishedAt: gmdate('Y-m-d H:i:s', time() - 20 * 86400));
        $this->insertJob(2, finishedAt: gmdate('Y-m-d H:i:s', time() - 5 * 86400));
        $this->insertJobFile(10, 1, 100, 'evaluated');
        $this->insertJobFile(11, 1, 102, 'skipped');
        $this->insertJobFile(12, 1, 103, 'failed');
        $this->insertJobFile(13, 1, 104, 'evaluated');
        $this->db->exec("INSERT INTO runtime.job_file_reasons (job_id, reason_id, summary) VALUES (1, 1, 'Already clean'), (2, 1, 'Already clean')");
        $this->insertListedFile(1, 1, 100, 2, null, 10);
        $this->insertListedFile(1, 2, 101, 3, 1, null);
        $this->insertListedFile(1, 3, 102, 4, null, 11);
        $this->insertListedFile(1, 4, 103, 5, null, 12);
        $this->insertListedFile(1, 5, 104, 3, null, 13);
        $this->insertListedFile(2, 1, 100, 3, 1, null);

        $deleted = self::assertSucceeded($this->createPruner(['tasks.prune.noop_age_days' => 10])->run());

        self::assertSame(6, $deleted);
        self::assertSame('[100,103]', $this->db->querySingle('SELECT json_group_array(media_file_id) FROM (SELECT media_file_id FROM runtime.job_listed_files WHERE job_id = 1 ORDER BY seq)'));
        self::assertSame('[10,12]', $this->db->querySingle('SELECT json_group_array(id) FROM (SELECT id FROM runtime.job_files ORDER BY id)'));
        self::assertSame([0, 1, 1], [
            $this->countRows('runtime.job_file_reasons', 'job_id = 1'),
            $this->countRows('runtime.job_file_reasons', 'job_id = 2'),
            $this->countRows('runtime.job_listed_files', 'job_id = 2'),
        ]);
    }

    /**
     * Edit Tracks' memory of the tracks a schedule left goes after the age cutoff like a run's data,
     * counted from the last run that left or found the tracks, so a file that is gone or a preset
     * that was edited leaves no row behind for good, and a row runs keep finding stays.
     */
    public function testTheTracksEditTracksLeftAreForgottenWhenNoRunFoundThemForTheAgeCutoff(): void
    {
        $now = time();
        $this->db->exec(sprintf(
            "INSERT INTO runtime.task_track_edit_left_states (preset_key, state_key, left_at) VALUES ('presets', 'gone', %d), ('presets', 'found', %d), ('presets', 'recent', %d)",
            $now - 40 * 86400,
            $now - 40 * 86400,
            $now - 2 * 86400,
        ));
        $leftStates = new \App\Tasks\TrackEdit\TrackEditLeftStateRepository($this->createMainDatabaseFor($this->db), self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
        self::assertTrue(self::assertSucceeded($leftStates->wasLeft('presets', 'found', $now)), 'a run finds the tracks today');

        $result = $this->createPrunerWithDefaults()->run();

        self::assertSame(1, self::assertSucceeded($result));
        self::assertSame('["found","recent"]', $this->db->querySingle('SELECT json_group_array(state_key) FROM (SELECT state_key FROM runtime.task_track_edit_left_states ORDER BY state_key)'));
    }

    /** A prune with no eligible rows succeeds with a zero count. */
    public function testPruneWithNoEligibleRowsIsSuccessful(): void
    {
        self::assertSame(0, self::assertSucceeded($this->createPrunerWithDefaults()->run()));
    }

    // Helpers


    /**
 * @param array<string, mixed> $settings Key-value pairs for app_settings overrides.
 */
    private function createPruner(array $settings = [], ?LoggerInterface $logger = null): TaskHistoryPruner
    {
        $settingsRepo = self::createStub(AppSettingsRepository::class);
        $settingsRepo->method('getByKey')
            ->willReturnCallback(function (string $key) use ($settings): Result {
                if (array_key_exists($key, $settings)) {
                    return Result::successWithArray([
                        'key' => $key, 'value' => Cast::toString($settings[$key]),
                    ]);
                }
                return Result::successWithArray([]);
            });

        $settingsRepo->method('upsertRaw')->willReturn(Result::success('upserted.')->withCategory('test'));

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);

        return new TaskHistoryPruner(
            $libraryDb,
            $settingsRepo,
            $logger ?? self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
            self::createStub(ResultHandler::class),
            new \App\Tasks\TrackEdit\TrackRevertRepository($libraryDb, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class)),
            new \App\Tasks\TrackEdit\TrackEditLeftStateRepository($libraryDb, self::createStub(LoggerInterface::class), new SqliteRunnerFactory()),
        );
    }

    private function createMainDatabaseFor(SqliteConnection $db): MainDatabase
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);

        return $main;
    }

    private function createPrunerWithDefaults(): TaskHistoryPruner
    {
        return $this->createPruner([]);
    }

    private function insertJob(
        int     $id,
        ?string $finishedAt,
        ?string $createdAt = null,
        string  $status = 'completed',
        ?string $updatedAt = null,
    ): void {
        $stmt = $this->db->prepare(
            'INSERT INTO "jobs" (id, task_key, status, trigger_source, finished_at, created_at, updated_at)
             VALUES (:id, :task_key, :status, :trigger, :finished_at, :created_at, :updated_at)',
        );
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':task_key', 'test-task', SQLITE3_TEXT);
        $stmt->bindValue(':status', $status, SQLITE3_TEXT);
        $stmt->bindValue(':trigger', 'test', SQLITE3_TEXT);
        $stmt->bindValue(':finished_at', $finishedAt, $finishedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':created_at', $createdAt ?? gmdate('Y-m-d H:i:s'), SQLITE3_TEXT);
        $stmt->bindValue(':updated_at', $updatedAt ?? gmdate('Y-m-d H:i:s'), SQLITE3_TEXT);
        $stmt->execute();
    }

    /**
 * Run data of a job that ended without ever recording a finished_at must age
     * out like any other. A progress emit carrying a terminal status would trip
 * markFinished()'s first-terminal-write-wins WHERE and leave the column NULL
 * forever; keying the prune on `finished_at IS NOT NULL` then made those
 * rows immortal. And job_logs is the bulkiest table in tasks.db. On the
 * reference library 180 such jobs had piled up, holding 81% of tasks.db as
 * unreclaimable free pages after the file rows around them were deleted.
 */
    public function testPruneDeletesRunDataOfTerminalJobsWithNoFinishedAt(): void
    {
        $stale = gmdate('Y-m-d H:i:s', (int) strtotime('-90 days'));
        $this->insertJob(9, finishedAt: null, createdAt: $stale, status: 'completed', updatedAt: $stale);
        $this->insertJobFile(9, 9, 900, 'success');
        $this->insertJobLog(9, 'raw output nobody can ever reclaim');
        $this->insertJobDataGroup(9, 'group-z');

        $pruner = $this->createPrunerWithDefaults();
        $ref = new ReflectionMethod($pruner, 'prune');
        $ref->invoke($pruner);

        self::assertNull($this->getJobFileStatus(9), 'job_files of a terminal no-finished_at job must be pruned');
        self::assertSame(0, $this->countRows('"runtime"."job_logs"', 'job_id = 9'));
        self::assertSame(0, $this->countRows('"runtime"."job_data_groups"', 'job_id = 9'));
    }

    private function insertJobFile(int $id, int $jobId, int $mediaFileId, string $status): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO "runtime"."job_files" (id, job_id, media_file_id, status)
             VALUES (:id, :job_id, :media_file_id, :status)',
        );
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':job_id', $jobId, SQLITE3_INTEGER);
        $stmt->bindValue(':media_file_id', $mediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':status', $status, SQLITE3_TEXT);
        $stmt->execute();
    }

    private function insertTrashCopy(int $jobId, int $mediaFileId): void
    {
        $this->db->exec("INSERT INTO task_trash_copies (media_file_id, source_path, job_id, task_key, role, trash_path, created_at)
            VALUES ($mediaFileId, '/tv/a.mkv', $jobId, 'test-task', 'original_subtitle', '/tv/.trash/SubCleaner/a.srt', '2020-01-01 00:00:00')");
    }

    private function insertListedFile(int $jobId, int $seq, int $mediaFileId, int $state, ?int $reasonId, ?int $jobFileId): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO "runtime"."job_listed_files" (job_id, seq, media_file_id, state, reason_id, job_file_id)
             VALUES (:job_id, :seq, :media_file_id, :state, :reason_id, :job_file_id)',
        );
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':job_id', $jobId, SQLITE3_INTEGER);
        $stmt->bindValue(':seq', $seq, SQLITE3_INTEGER);
        $stmt->bindValue(':media_file_id', $mediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':state', $state, SQLITE3_INTEGER);
        $stmt->bindValue(':reason_id', $reasonId, $reasonId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $stmt->bindValue(':job_file_id', $jobFileId, $jobFileId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $stmt->execute();
    }

    private function insertJobLog(int $jobId, string $rawOutput): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO "runtime"."job_logs" (job_id, raw_output) VALUES (:job_id, :raw_output)',
        );
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':job_id', $jobId, SQLITE3_INTEGER);
        $stmt->bindValue(':raw_output', $rawOutput, SQLITE3_TEXT);
        $stmt->execute();
    }

    private function insertJobDataGroup(int $jobId, string $groupKey): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO "runtime"."job_data_groups" (job_id, group_key) VALUES (:job_id, :group_key)',
        );
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':job_id', $jobId, SQLITE3_INTEGER);
        $stmt->bindValue(':group_key', $groupKey, SQLITE3_TEXT);
        $stmt->execute();
        $item = $this->db->prepare(
            'INSERT INTO "runtime"."job_data_group_items" (job_id, group_key, list_key, position, item_json)
             VALUES (:job_id, :group_key, \'moves\', 0, \'{}\')',
        );
        /** @var SqliteStatement $item */
        $item->bindValue(':job_id', $jobId, SQLITE3_INTEGER);
        $item->bindValue(':group_key', $groupKey, SQLITE3_TEXT);
        $item->execute();
    }

    private function getJobFileStatus(int $id): ?string
    {
        $stmt = $this->db->prepare('SELECT status FROM "runtime"."job_files" WHERE id = :id');
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        /** @var SqliteResultSet $result */
        $result = $stmt->execute();
        $row = $result->fetchArray(SQLITE3_ASSOC);

        return $row !== false ? Cast::toString($row['status']) : null;
    }

    private function getJobStatus(int $id): ?string
    {
        $stmt = $this->db->prepare('SELECT status FROM "jobs" WHERE id = :id');
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        /** @var SqliteResultSet $result */
        $result = $stmt->execute();
        $row = $result->fetchArray(SQLITE3_ASSOC);

        return $row !== false ? Cast::toString($row['status']) : null;
    }

    private function countRows(string $table, string $where): int
    {
        $result = $this->db->query("SELECT COUNT(*) FROM {$table} WHERE {$where}");
        $this->assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_NUM);
        $this->assertNotFalse($row);
        return Cast::toInt($row[0]);
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }

    /** Log retention keeps finished jobs at the cutoff and deletes only earlier logs. */
    public function testRepositoryLogsSurviveAtTheExactPruningCutoff(): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            $pruner = $this->createPrunerWithDefaults();
            do {
                $this->db->exec('DELETE FROM runtime.job_logs');
                $this->db->exec('DELETE FROM jobs');
                $now = time();
                $cutoff = (new \DateTimeImmutable('@' . $now))->modify('-30 days');
                foreach ([-1, 0, 1] as $delta) {
                    $id = $delta + 2;
                    $this->insertJob($id, finishedAt: $cutoff->modify(sprintf('%+d seconds', $delta))->format('Y-m-d H:i:s'));
                    $this->insertJobLog($id, 'log ' . $id);
                }
                $pruned = $pruner->run();
            } while (time() !== $now);
            self::assertSame(1, self::assertSucceeded($pruned));
            $main = self::createStub(MainDatabase::class);
            $main->method('getDb')->willReturn($this->db);
            $logs = new \App\Tasks\Logging\TaskLogRepository($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
            self::assertSame(['', 'log 2', 'log 3'], [self::assertSucceeded($logs->getJobLog(1)), self::assertSucceeded($logs->getJobLog(2)), self::assertSucceeded($logs->getJobLog(3))]);
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    /**
     * Restore can still write a track edit record back while its output is the live file, so
     * age alone does not take it. A record whose output was replaced or left the library is
     * spent and goes, and the run's job_files rows prune either way.
     */
    public function testATrackEditRecordOutlivesTheCutoffWhileItsOutputIsLive(): void
    {
        $oldDate = gmdate('Y-m-d H:i:s', (int) strtotime('-60 days'));
        $this->insertJob(50, finishedAt: $oldDate);
        $this->db->exec("INSERT INTO media_files (id, deleted_at) VALUES (800, '2026-01-01 00:00:00'), (801, NULL), (802, '2026-01-01 00:00:00'), (803, '2026-01-01 00:00:00'), (804, '2026-01-01 00:00:00'), (805, '2026-01-01 00:00:00')");
        $this->insertJobFile(60, 50, 800, 'success');
        $this->db->exec("INSERT INTO task_track_reverts (media_file_id, output_media_file_id, job_id, revert_json, created_at) VALUES
            (800, 801, 50, '{}', '2020-01-01 00:00:00'),
            (803, 802, 50, '{}', '2020-01-01 00:00:00'),
            (804, 805, 50, '{}', '2020-01-01 00:00:00')");

        $pruner = $this->createPrunerWithDefaults();
        (new ReflectionMethod($pruner, 'prune'))->invoke($pruner);

        self::assertSame('[800]', $this->db->querySingle('SELECT json_group_array(media_file_id) FROM task_track_reverts'));
        self::assertSame(0, $this->countRows('"runtime"."job_files"', 'id = 60'));
    }
}
