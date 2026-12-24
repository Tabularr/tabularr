<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\History;

use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Tasks\Batch\DetailedMediaInfoCheck;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Execution\History\BlockedFileCounts;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\User\Convert\ConvertToMp4;
use App\Tasks\User\Fix\RepairDurationMismatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\ListsSeededJobFiles;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class TaskFileHistoryRepositoryTest extends TestCase
{
    use AssertsResults;

    use CreatesTemporaryDirectories;
    use ListsSeededJobFiles;

    private string $tempDir;
    private SqliteConnection $db;
    private TaskFileHistoryRepository $repo;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('tfhrepo');

        // Create a library database in the temp dir.
        $dbPath = $this->tempDir . '/library.db';
        $this->db = new SqliteConnection($dbPath);
        (new \App\Core\Database\SqliteConnectionFactory())->configure($this->db, self::createStub(\App\Core\Logging\LoggerInterface::class));
        $this->db->enableExceptions(true);

        // Create minimal media_files table (needed by LEFT JOIN queries). The trash
        // location lives in the media_file_trash_entries side table since v41, not on this
        // append-only backbone table.
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS media_files (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                file_path TEXT,
                filename TEXT,
                file_extension TEXT,
                deleted_at TEXT
            )',
        );
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS media_file_trash_entries (
                media_file_id  INTEGER PRIMARY KEY,
                trashed_path   TEXT NOT NULL,
                deleted_at     TEXT,
                deleted_reason TEXT
            )',
        );
        $this->db->exec('CREATE TABLE media_file_snapshots (media_file_id INTEGER PRIMARY KEY, captured_at TEXT NOT NULL, snapshot_json TEXT NOT NULL)');
        $this->db->exec(\App\Core\Database\Schema\CurrentSchema::taskTrashCopiesDdl());
        $this->db->exec(\App\Core\Database\Schema\CurrentSchema::taskTrackRevertsDdl());
        // The row's marks read what happened to a file after the run: an event that put its
        // original back or added a file it made, and the outputs it left in Staged Files.
        $this->db->exec('CREATE TABLE media_file_events (id INTEGER PRIMARY KEY AUTOINCREMENT, media_file_id INTEGER NOT NULL, new_media_file_id INTEGER, job_id INTEGER, task_key TEXT, kind TEXT NOT NULL, details_json TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $this->db->exec('CREATE TABLE staged_outputs (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL, media_file_id INTEGER NOT NULL, outputs_json TEXT NOT NULL)');
        // A rejected row reads whether the task still skips its file from the task's processed memory.
        $this->db->exec('CREATE TABLE task_processed_files (task_key TEXT NOT NULL, media_file_id INTEGER NOT NULL, status TEXT NOT NULL, job_id INTEGER, updated_at TEXT, PRIMARY KEY (task_key, media_file_id))');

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

        // Attach task schema.
        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        self::assertSucceeded($taskDb->ensureAttached($this->db));

        // Insert a test job.
        $this->db->exec(
            "INSERT INTO \"jobs\" (id, task_key, status, percent)
             VALUES (1, 'test-task', 'running', 0)",
        );

        $logger = self::createStub(LoggerInterface::class);
        $logger->method('debug')->willReturnCallback(function (string $msg): void {
            // swallow
        });
        $logger->method('warning')->willReturnCallback(function (string $msg): void {
            // swallow
        });
        $logger->method('verbose')->willReturnCallback(function (string $msg): void {
            // swallow
        });
        $logger->method('error')->willReturnCallback(function (string $msg): void {
            // swallow
        });

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);
        $libraryDb->method('getDatabasePath')->willReturn($dbPath);

        $sqliteRunnerFactory = new SqliteRunnerFactory();
        $this->repo = new TaskFileHistoryRepository($libraryDb, $sqliteRunnerFactory, $logger);
    }

    /** Unicode search matches original, replacement, and saved paths regardless of letter case. */
    #[DataProvider('unicodeSearchSources')]
    public function testPagingAndUnicodeSubstringSearch(?string $path, ?string $filename, ?string $newPath, ?string $newFilename, ?string $savedPath): void
    {
        $statement = $this->db->prepare('INSERT INTO media_files (id, file_path, filename) VALUES (10, :path, :name), (11, :new_path, :new_name)');
        self::assertNotFalse($statement);
        foreach ([':path' => $path, ':name' => $filename, ':new_path' => $newPath, ':new_name' => $newFilename] as $key => $value) {
            $statement->bindValue($key, $value, $value === null ? SQLITE3_NULL : SQLITE3_TEXT);
        }
        $inserted = $statement->execute();
        self::assertNotFalse($inserted);
        $inserted->finalize();
        $statement->close();
        $statement = $this->db->prepare("INSERT INTO \"runtime\".\"job_files\" (id, job_id, media_file_id, new_media_file_id, file_path, status)
            VALUES (100, 1, 10, 11, :saved_path, 'failed'), (101, 2, 0, NULL, '/x/CAFÉ-abc.mkv', 'failed')");
        self::assertNotFalse($statement);
        $statement->bindValue(':saved_path', $savedPath, $savedPath === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $inserted = $statement->execute();
        self::assertNotFalse($inserted);
        $inserted->finalize();
        $statement->close();

        foreach (['CAFÉ-abc', 'FÉ-ab', 'fé-AB'] as $query) {
            $searched = $this->repo()->getFileHistoryPageForJob(1, 99, 2, $query);
            self::assertTrue($searched->isSuccess(), $searched->getMessage());
            $page = $searched->getValue();
            self::assertIsArray($page['rows']);
            self::assertSame([1, 1, 1, [100]], [
                $page['page'], $page['total_pages'], $page['total'], array_column($page['rows'], 'id'),
            ], $query);
        }
    }

    /** @return array<string, array{?string, ?string, ?string, ?string, ?string}> */
    public static function unicodeSearchSources(): array
    {
        return [
            'original path' => ['/x/CAFÉ-abc.mkv', null, null, null, null],
            'original filename' => [null, 'CAFÉ-abc.mkv', null, null, null],
            'replacement path' => [null, null, '/x/CAFÉ-abc.mkv', null, null],
            'replacement filename' => [null, null, null, 'CAFÉ-abc.mkv', null],
            'saved path' => [null, null, null, null, '/x/CAFÉ-abc.mkv'],
        ];
    }

    /** The repository, after the fixture's job_files rows are listed in their runs. */
    private function repo(): TaskFileHistoryRepository
    {
        $this->listSeededJobFiles($this->db);

        return $this->repo;
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
    }


    /** The tab counts take every listed file, a path-only one included, and All counts the queued ones too. */
    public function testTabCountsIncludeEveryDisposition(): void
    {
        $this->db->exec(
            "INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, status)
             VALUES (1, 101, 'queued'), (1, 102, 'success'), (1, 103, 'skipped')",
        );
        $this->db->exec(
            "INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, file_path, status)
             VALUES (1, 0, '/unresolved/skipped.mkv', 'skipped')",
        );

        $counts = self::assertSucceeded($this->repo()->getTabCountsForJob(1));

        self::assertSame(['all' => 4, 'changed' => 0, 'related' => 0, 'unchanged' => 1, 'staged' => 0, 'skipped' => 2, 'deferred' => 0, 'blocked' => 0, 'failed' => 0], $counts);
    }

    /** A run that skipped every file counts them all under Skipped. */
    public function testSkippedOnlyJobCountsEveryFileAsSkipped(): void
    {
        $this->db->exec(
            "INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, file_path, status)
             VALUES
                (1, 201, NULL, 'skipped'),
                (1, 202, NULL, 'skipped'),
                (1, 0, '/unresolved/one.mkv', 'skipped'),
                (1, 0, '/unresolved/two.mkv', 'skipped')",
        );

        $counts = self::assertSucceeded($this->repo()->getTabCountsForJob(1));

        self::assertSame([4, 4], [$counts['all'], $counts['skipped']]);
    }


    // getFileHistoryPageForJob() includes unresolved rows (LEFT JOIN)


    public function testFileHistoryPageIncludesUnresolvedRows(): void
    {
        // Insert a resolved row.
        $this->db->exec(
            "INSERT INTO media_files (id, file_path, filename, file_extension)
             VALUES (301, '/movies/movie.mkv', 'movie.mkv', 'mkv')",
        );
        $this->db->exec(
            "INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, status)
             VALUES (1, 301, 'success')",
        );

        // Insert an unresolved row.
        $this->db->exec(
            "INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, file_path, status)
             VALUES (1, 0, '/unresolved/path.mkv', 'queued')",
        );

        $result = $this->repo()->getFileHistoryPageForJob(1, 1, 100);

        $this->assertTrue($result->isSuccess());
        /** @var array{total: int, rows: list<array{file_path: string}>} $payload */
        $payload = $result->getValue();
        $this->assertSame(2, $payload['total']);
        $this->assertCount(2, $payload['rows']);

        // The unresolved row should have file_path from tfh.file_path.
        $paths = array_map(static fn(array $row): string => $row['file_path'] ?? '', $payload['rows']);
        sort($paths);
        $this->assertContains('/movies/movie.mkv', $paths);
        $this->assertContains('/unresolved/path.mkv', $paths);
    }

    /**
     * Each outcome tab keeps exactly its own rows, and the four settled tabs plus the rows
     * still in flight add up to All.
     *
     * Changed reads `effect`, the successor id of a row written before `effect` existed, a
     * finder's `matched`, and the status words that meant changed at the time. Unchanged
     * is every other settled row. A NULL in any of those columns must not drop a row from
     * both, which is what a bare `NOT` over a NULL comparison does.
     */
    public function testEachTabKeepsExactlyItsOwnRows(): void
    {
        $this->db->exec(
            "INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, new_media_file_id, status, matched, effect) VALUES
                (1, 501, NULL, 'evaluated', NULL, 'changed'),
                (1, 502, NULL, 'evaluated', NULL, 'would_change'),
                (1, 503, 900,  'evaluated', NULL, NULL),
                (1, 504, NULL, 'evaluated', 1,    NULL),
                (1, 505, NULL, 'changed',   NULL, NULL),
                (1, 506, NULL, 'evaluated', NULL, NULL),
                (1, 507, NULL, 'no-op',     0,    NULL),
                (1, 508, NULL, 'skipped',   NULL, NULL),
                (1, 509, NULL, 'failed',    NULL, NULL),
                (1, 510, NULL, 'errored',   NULL, NULL),
                (1, 511, NULL, 'queued',    NULL, NULL),
                (1, 512, NULL, 'processing', NULL, NULL),
                (1, 513, NULL, 'evaluated', NULL, 'staged'),
                (1, 514, NULL, 'evaluated', NULL, 'rejected')",
        );

        $idsFor = function (TaskMonitorTab $tab): array {
            $result = $this->repo()->getFileHistoryPageForJob(1, 1, 100, '', $tab);
            $this->assertTrue($result->isSuccess());
            /** @var array{rows: list<array{media_file_id: int}>} $payload */
            $payload = $result->getValue();
            $ids = array_map(static fn(array $row): int => (int) ($row['media_file_id'] ?? 0), $payload['rows']);
            sort($ids);
            return $ids;
        };

        $this->assertSame([501, 502, 503, 504, 505], $idsFor(TaskMonitorTab::Changed));
        $this->assertSame([506, 507, 514], $idsFor(TaskMonitorTab::Unchanged), 'a rejected output left the original as it was');
        $this->assertSame([513], $idsFor(TaskMonitorTab::Staged));
        $this->assertSame([508], $idsFor(TaskMonitorTab::Skipped));
        $this->assertSame([509, 510], $idsFor(TaskMonitorTab::Failed));
        $this->assertCount(14, $idsFor(TaskMonitorTab::All));
    }

    /**
     * A blocked file leaves the Skipped and Unchanged tabs for its own, whether its reason is in
     * its report or among the run's reasons, and a broken report reads as no reason.
     */
    public function testABlockedFileIsCountedAndListedOnItsOwnTab(): void
    {
        $blocked = 'The difference of 12.5 s is over the 10 s that is trimmed automatically';
        $report = static fn(string $summary): string => "'" . (new FileReport($summary))->toJson() . "'";
        $this->db->exec(
            'INSERT INTO "runtime"."job_files" (job_id, media_file_id, status, effect, report_json) VALUES
                (1, 701, \'evaluated\', \'changed\', ' . $report($blocked) . '),
                (1, 702, \'evaluated\', NULL, ' . $report($blocked) . '),
                (1, 703, \'evaluated\', NULL, ' . $report('Nothing to trim') . '),
                (1, 704, \'skipped\', NULL, ' . $report($blocked) . '),
                (1, 705, \'skipped\', NULL, \'{broken\'),
                (1, 706, \'skipped\', NULL, NULL),
                (1, 707, \'skipped\', NULL, NULL),
                (2, 708, \'skipped\', NULL, ' . $report($blocked) . ')',
        );
        $repo = $this->repo();
        $this->db->exec('INSERT INTO "runtime"."job_file_reasons" (job_id, reason_id, summary) VALUES (1, 1, \'' . $blocked . '\'), (1, 2, \'In use\')');
        $this->db->exec('UPDATE "runtime"."job_listed_files" SET reason_id = 1 WHERE media_file_id IN (706, 703)');
        $this->db->exec('UPDATE "runtime"."job_listed_files" SET reason_id = 2 WHERE media_file_id = 707');
        $this->db->exec('UPDATE "runtime"."job_listed_files" SET job_file_id = NULL WHERE media_file_id = 707');

        $task = RepairDurationMismatch::class;
        $ids = static fn(TaskMonitorTab $tab): array => array_column((array) (self::assertSucceeded($repo->getFileHistoryPageForJob(1, 1, 100, '', $tab, 0, $task))['rows'] ?? []), 'media_file_id');
        self::assertSame([702, 704, 706], $ids(TaskMonitorTab::Blocked));
        self::assertSame([705, 707], $ids(TaskMonitorTab::Skipped));
        self::assertSame([703], $ids(TaskMonitorTab::Unchanged));
        self::assertSame([701], $ids(TaskMonitorTab::Changed));
        self::assertSame(
            ['all' => 7, 'changed' => 1, 'related' => 0, 'unchanged' => 1, 'staged' => 0, 'skipped' => 2, 'deferred' => 0, 'blocked' => 3, 'failed' => 0],
            self::assertSucceeded($repo->getTabCountsForJob(1, $task)),
        );
        $counts = self::assertSucceeded($repo->blockedCountsForJobs([1, 2, 3], $task));
        self::assertEquals([1 => new BlockedFileCounts(2, 1), 2 => new BlockedFileCounts(1, 0)], $counts);
        self::assertSame([], self::assertSucceeded($repo->blockedCountsForJobs([1, 2], ConvertToMp4::class)));
        self::assertSame([], self::assertSucceeded($repo->blockedCountsForJobs([], $task)));
    }

    /**
     * A run says how many files it skipped because an output waited for them, by the task that made
     * the output, whether the reason stands in the file's report or in the run's list of reasons. A
     * skip for another reason counts for none.
     */
    public function testWaitingOutputsAreCountedByTheTaskThatMadeThem(): void
    {
        $other = static fn(string $task): string => "'" . FileReport::summary(sprintf(FileReport::REASON_STAGED_BY_OTHER_TASK, $task))
            ->withCode(FileReport::CODE_STAGED_BY_OTHER_TASK)->toJson() . "'";
        $this->db->exec(
            'INSERT INTO "runtime"."job_files" (job_id, media_file_id, status, effect, report_json) VALUES
                (1, 701, \'skipped\', NULL, ' . $other('Convert to MKV') . '),
                (1, 702, \'skipped\', NULL, ' . $other('Convert to MKV') . '),
                (1, 703, \'skipped\', NULL, ' . $other('Fix Audio Sync Delay') . '),
                (1, 704, \'skipped\', NULL, \'' . FileReport::summary(FileReport::REASON_STAGED)->toJson() . '\'),
                (1, 705, \'skipped\', NULL, NULL),
                (1, 706, \'skipped\', NULL, \'{broken\'),
                (2, 707, \'skipped\', NULL, NULL)',
        );
        $repo = $this->repo();
        $this->db->exec('INSERT INTO "runtime"."job_file_reasons" (job_id, reason_id, summary) VALUES (1, 1, \'' . FileReport::REASON_STAGED . '\'), (2, 1, \'In use\')');
        $this->db->exec('UPDATE "runtime"."job_listed_files" SET reason_id = 1 WHERE media_file_id IN (705, 707)');

        self::assertSame(
            [1 => ['' => 2, 'Convert to MKV' => 2, 'Fix Audio Sync Delay' => 1]],
            self::assertSucceeded($repo->waitingInStagedFilesForJobs([1, 2, 3])),
        );
        self::assertSame([], self::assertSucceeded($repo->waitingInStagedFilesForJobs([])));
    }

    /**
     * A file the run put off leaves the Skipped tab for Deferred, so a run that waits on files
     * shows which ones Retry Deferred takes, and a skip for another reason stays under Skipped.
     */
    public function testADeferredFileIsCountedAndListedOnItsOwnTab(): void
    {
        $report = static fn(string $summary): string => "'" . (new FileReport($summary))->toJson() . "'";
        $this->db->exec(
            'INSERT INTO "runtime"."job_files" (job_id, media_file_id, status, effect, report_json) VALUES
                (1, 801, \'skipped\', \'deferred\', ' . $report(FileReport::REASON_IN_USE) . '),
                (1, 802, \'skipped\', \'deferred\', ' . $report(FileReport::REASON_IN_USE) . '),
                (1, 803, \'skipped\', NULL, ' . $report(FileReport::REASON_PROCESSED) . '),
                (1, 804, \'evaluated\', NULL, NULL),
                (2, 805, \'skipped\', \'deferred\', NULL)',
        );
        $repo = $this->repo();

        $ids = static fn(TaskMonitorTab $tab): array => array_column((array) (self::assertSucceeded($repo->getFileHistoryPageForJob(1, 1, 100, '', $tab))['rows'] ?? []), 'media_file_id');
        self::assertSame([801, 802], $ids(TaskMonitorTab::Deferred));
        self::assertSame([803], $ids(TaskMonitorTab::Skipped));
        self::assertSame([], $ids(TaskMonitorTab::Blocked));
        self::assertSame(
            ['all' => 4, 'changed' => 0, 'related' => 0, 'unchanged' => 1, 'staged' => 0, 'skipped' => 1, 'deferred' => 2, 'blocked' => 0, 'failed' => 0],
            self::assertSucceeded($repo->getTabCountsForJob(1)),
        );
    }

    /**
     * A Finder's file that it recorded as context, such as a file changed since its checksum, is
     * counted and listed under Related rather than under its not-match tab, and another task's
     * evaluated files with task data stay under Unchanged.
     */
    public function testAFindersRelatedFileIsCountedAndListedOnItsOwnTab(): void
    {
        $this->db->exec(
            "INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, status, effect, matched, data_json) VALUES
                (1, 901, 'evaluated', NULL, 1, '{\"damaged\":true}'),
                (1, 902, 'evaluated', NULL, 0, '{\"changed\":true}'),
                (1, 903, 'evaluated', NULL, 0, NULL),
                (1, 904, 'evaluated', NULL, 0, NULL),
                (1, 905, 'skipped', NULL, NULL, NULL)",
        );
        $repo = $this->repo();

        $ids = static fn(TaskMonitorTab $tab, bool $finder): array => array_column((array) (self::assertSucceeded($repo->getFileHistoryPageForJob(1, 1, 100, '', $tab, 0, '', 0, $finder))['rows'] ?? []), 'media_file_id');
        self::assertSame([902], $ids(TaskMonitorTab::Related, true));
        self::assertSame([903, 904], $ids(TaskMonitorTab::Unchanged, true));
        self::assertSame([901], $ids(TaskMonitorTab::Changed, true));
        self::assertSame([902, 903, 904], $ids(TaskMonitorTab::Unchanged, false));
        self::assertSame(
            ['all' => 5, 'changed' => 1, 'related' => 1, 'unchanged' => 2, 'staged' => 0, 'skipped' => 1, 'deferred' => 0, 'blocked' => 0, 'failed' => 0],
            self::assertSucceeded($repo->getTabCountsForJob(1, '', true)),
        );
        self::assertSame(
            ['all' => 5, 'changed' => 1, 'related' => 0, 'unchanged' => 3, 'staged' => 0, 'skipped' => 1, 'deferred' => 0, 'blocked' => 0, 'failed' => 0],
            self::assertSucceeded($repo->getTabCountsForJob(1)),
        );
    }

    /**
     * A tab's count is the size of the list it opens, so the count query and the page query
     * cannot drift apart.
     */
    public function testTabCountsMatchTheListEachTabOpens(): void
    {
        $this->db->exec(
            "INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, status, effect) VALUES
                (1, 601, 'evaluated', 'changed'),
                (1, 602, 'evaluated', NULL),
                (1, 603, 'evaluated', NULL),
                (1, 604, 'skipped', NULL),
                (1, 605, 'failed', NULL),
                (1, 606, 'queued', NULL),
                (1, 607, 'evaluated', 'staged')",
        );

        $counts = $this->repo()->getTabCountsForJob(1);
        $this->assertTrue($counts->isSuccess());
        $this->assertSame(
            ['all' => 7, 'changed' => 1, 'related' => 0, 'unchanged' => 2, 'staged' => 1, 'skipped' => 1, 'deferred' => 0, 'blocked' => 0, 'failed' => 1],
            $counts->getValue(),
        );

        foreach (TaskMonitorTab::cases() as $tab) {
            $page = $this->repo()->getFileHistoryPageForJob(1, 1, 100, '', $tab);
            $this->assertTrue($page->isSuccess());
            /** @var array{total: int} $payload */
            $payload = $page->getValue();
            $this->assertSame($counts->getValue()[$tab->value], $payload['total'], 'Count and list disagree for ' . $tab->value);
        }
    }

    /**
     * Failures group by their report's summary, the most common cause first, and a cause
     * whose files share one folder names it. A failure written before reports existed
     * groups as "Failed".
     */
    public function testFailuresGroupByCauseWithTheirSharedFolder(): void
    {
        $this->db->exec(
            "INSERT INTO media_files (id, file_path, filename, file_extension) VALUES
                (901, '/tv/Show/Season 01/a.mkv', 'a.mkv', 'mkv'),
                (902, '/tv/Show/Season 01/b.mkv', 'b.mkv', 'mkv'),
                (903, '/tv/Other/c.mkv', 'c.mkv', 'mkv'),
                (904, '/tv/Else/d.mkv', 'd.mkv', 'mkv')",
        );
        $denied = '{"v":1,"summary":"Permission denied","details":[]}';
        $this->db->exec(
            "INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, status, report_json) VALUES
                (1, 901, 'failed', '$denied'),
                (1, 902, 'failed', '$denied'),
                (1, 903, 'failed', NULL),
                (1, 904, 'evaluated', NULL)",
        );

        $groups = $this->repo()->getFailureGroupsForJob(1);
        $paths = $this->repo()->getFailedFilePathsForJob(1);
        $onePath = $this->repo()->getFailedFilePathsForJob(1, [903]);

        $this->assertTrue($groups->isSuccess());
        $this->assertSame([
            ['reason' => 'Permission denied', 'count' => 2, 'folder' => '/tv/Show/Season 01'],
            ['reason' => 'Failed', 'count' => 1, 'folder' => '/tv/Other'],
        ], $groups->getValue());
        $this->assertTrue($paths->isSuccess());
        $failed = $paths->getValue();
        sort($failed);
        $this->assertSame(['/tv/Other/c.mkv', '/tv/Show/Season 01/a.mkv', '/tv/Show/Season 01/b.mkv'], $failed);
        $this->assertTrue($onePath->isSuccess());
        $this->assertSame(['/tv/Other/c.mkv'], $onePath->getValue());
    }

    /**
     * A failure message that names its own file still groups with its siblings: the file's
     * path and name are masked, so one refused folder reads as one cause.
     */
    public function testFailuresThatNameTheirOwnFileGroupAsOneCause(): void
    {
        $this->db->exec(
            "INSERT INTO media_files (id, file_path, filename, file_extension) VALUES
                (911, '/tv/Show/Season 01/Show - S01E01.mkv', 'Show - S01E01.mkv', 'mkv'),
                (912, '/tv/Show/Season 01/Show - S01E02.mkv', 'Show - S01E02.mkv', 'mkv')",
        );
        $report = static fn(string $name): string => json_encode([
            'v'       => 1,
            'summary' => 'trash: rename failed on one filesystem: /tv/Show/Season 01/' . $name
                . ' to /trash/Show/Season 01/' . $name
                . ' (rename(/tv/Show/Season 01/' . $name . ',/trash/Show/Season 01/' . $name . '): Operation not permitted).',
            'details' => [],
        ], JSON_THROW_ON_ERROR);
        foreach ([911 => 'Show - S01E01.mkv', 912 => 'Show - S01E02.mkv'] as $id => $name) {
            $this->db->exec(sprintf(
                "INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, file_path, status, report_json) VALUES (1, %d, '/tv/Show/Season 01/%s', 'failed', '%s')",
                $id,
                $name,
                $report($name),
            ));
        }

        $groups = $this->repo()->getFailureGroupsForJob(1);

        $this->assertTrue($groups->isSuccess());
        $this->assertSame([[
            'reason' => 'trash: rename failed on one filesystem: … to /trash/Show/Season 01/… (rename(…,/trash/Show/Season 01/…): Operation not permitted).',
            'count'  => 2,
            'folder' => '/tv/Show/Season 01',
        ]], $groups->getValue());
    }

    /** Several runs' failures group in one read, each run on its own, and a run without failures is absent. */
    public function testFailureGroupsForSeveralJobsAreKeptApart(): void
    {
        $denied = '{"v":1,"summary":"Permission denied","details":[]}';
        $busy = '{"v":1,"summary":"File is busy","details":[]}';
        $this->db->exec(
            "INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, file_path, status, report_json) VALUES
                (1, 0, '/tv/a.mkv', 'failed', '$denied'),
                (1, 0, '/tv/b.mkv', 'failed', '$busy'),
                (1, 0, '/tv/c.mkv', 'failed', '$busy'),
                (2, 0, '/tv/a.mkv', 'errored', '$denied'),
                (3, 0, '/tv/a.mkv', 'evaluated', NULL)",
        );

        $groups = $this->repo()->getFailureGroupsForJobs([1, 2, 3, 4]);

        $this->assertTrue($groups->isSuccess());
        $this->assertSame([
            1 => [
                ['reason' => 'File is busy', 'count' => 2, 'folder' => '/tv'],
                ['reason' => 'Permission denied', 'count' => 1, 'folder' => '/tv'],
            ],
            2 => [['reason' => 'Permission denied', 'count' => 1, 'folder' => '/tv']],
        ], $groups->getValue());
        $this->assertSame([], $this->repo()->getFailureGroupsForJobs([])->getValue());
    }

    /**
     * A failure written before reports existed takes its cause from the first error line of
     * its file log, without the level, time, component and caller, and with its own file
     * masked. A log with no error line groups as "Failed".
     */
    public function testALegacyFailureTakesItsCauseFromItsFileLog(): void
    {
        $path = '/tv/Re-CREATORS (2017)/Season 01/Re-CREATORS - S01E21.mkv';
        $log = "[INFO] 2026-09-18 07:05:01.002 -07:00: Removing...\n"
            . "[ERROR] 2026-09-18 07:05:07.794 -07:00: [MediaInfoService] Command timed out after 10s: mediainfo --Output=JSON '$path' [MediaInfoService::generateMediaInfoJson]\n"
            . "[ERROR] 2026-09-18 07:05:07.794 -07:00: [MediaInfoService] MediaInfo command failed for: $path [MediaInfoService::generateMediaInfoRecord]";
        $insert = $this->db->prepare('INSERT INTO "runtime"."job_files" (job_id, media_file_id, file_path, status, report_json, raw_output) VALUES (1, 0, :path, :status, :report, :log)');
        self::assertNotFalse($insert);
        foreach ([
            [$path, 'failed', null, $log],
            ['/tv/Other/b.mkv', 'failed', null, "[INFO] 2026-09-18 07:05:01.002 -07:00: Removing..."],
            ['/tv/Other/c.mkv', 'failed', '{"v":1,"summary":"Permission denied","details":[]}', "[ERROR] 2026-09-18 07:05:07.794 -07:00: Something else"],
        ] as [$rowPath, $status, $report, $rowLog]) {
            $insert->bindValue(':path', $rowPath);
            $insert->bindValue(':status', $status);
            $insert->bindValue(':report', $report);
            $insert->bindValue(':log', $rowLog);
            self::assertNotFalse($insert->execute());
        }

        $groups = $this->repo()->getFailureGroupsForJob(1);

        $this->assertTrue($groups->isSuccess());
        $reasons = array_column($groups->getValue(), 'reason');
        sort($reasons);
        $this->assertSame([
            "Command timed out after 10s: mediainfo --Output=JSON '…'",
            'Failed',
            'Permission denied',
        ], $reasons);
    }

    /** Each run reads at most its cap of failed rows, so one huge run does not crowd out the others. */
    public function testEachJobReadsAtMostTheFailureRowCap(): void
    {
        $cap = \App\Config\SettingsRegistry::TASK_MONITOR_FAILURE_ROWS_READ;
        $this->db->exec(
            'WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < ' . ($cap + 1) . ')
             INSERT INTO "runtime"."job_files" (job_id, media_file_id, status) SELECT 1, i, \'failed\' FROM n',
        );
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, status) VALUES (2, 1, 'failed'), (2, 2, 'failed')");

        $groups = $this->repo()->getFailureGroupsForJobs([1, 2]);

        $this->assertTrue($groups->isSuccess());
        $this->assertSame($cap, $groups->getValue()[1][0]['count']);
        $this->assertSame(2, $groups->getValue()[2][0]['count']);
    }

    /**
     * Files keep the order the run listed them in across statuses and pages, including files
     * without library rows, and resolving a file never moves it.
     */
    public function testRowsKeepTheListOrderAcrossStatusesAndPages(): void
    {
        $this->db->exec(
            "INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, file_path, status, resolved_at) VALUES
                (1, 701, '/z/Bravo.mkv', 'evaluated', '2026-09-22 10:00:01'),
                (1, 702, '/a/delta.mkv', 'queued', NULL),
                (1, 703, '/z/alpha.mkv', 'evaluated', '2026-09-22 10:00:03'),
                (1, 704, '/a/zulu.mkv', 'processing', NULL),
                (1, 705, '/b/bravo.mkv', 'queued', NULL),
                (1, 706, '/a/echo.mkv', 'skipped', '2026-09-22 10:00:02')",
        );
        $this->db->exec(
            "INSERT INTO media_files (id, file_path, filename, file_extension)
             VALUES (704, '/a/zulu.mkv', 'CHARLIE.mkv', 'mkv')",
        );

        $result = $this->repo()->getFileHistoryPageForJob(1, 1, 100);
        $this->assertTrue($result->isSuccess());
        /** @var array{rows: list<array{media_file_id: int}>} $payload */
        $payload = $result->getValue();
        $ids = array_map(static fn(array $row): int => (int) ($row['media_file_id'] ?? 0), $payload['rows']);

        $this->assertSame([701, 702, 703, 704, 705, 706], $ids);

        $this->db->exec("UPDATE \"runtime\".\"job_files\" SET status = 'evaluated', resolved_at = '2026-09-22 11:00:00' WHERE media_file_id IN (702, 704, 705)");
        $this->db->exec('UPDATE "runtime"."job_listed_files" SET state = 3 WHERE media_file_id IN (702, 704, 705)');
        foreach ([[701, 702], [703, 704], [705, 706]] as $index => $expected) {
            $page = $this->repo()->getFileHistoryPageForJob(1, $index + 1, 2);
            $this->assertTrue($page->isSuccess());
            /** @var array{rows: list<array{media_file_id: int}>} $pagePayload */
            $pagePayload = $page->getValue();
            self::assertSame($expected, array_column($pagePayload['rows'], 'media_file_id'));
        }
    }

    /** A listed file with no job_files row reads its state's word, an id of 0 and its reason as the report. */
    public function testAListedFileWithoutARowReadsItsStateAndReason(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension) VALUES (801, '/a/one.mkv', 'one.mkv', 'mkv')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_file_reasons\" (job_id, reason_id, summary) VALUES (1, 1, 'Already processed by this task')");
        $this->db->exec('INSERT INTO "runtime"."job_listed_files" (job_id, seq, media_file_id, state, reason_id)
            VALUES (1, 1, 801, 4, 1), (1, 2, 802, 3, NULL), (1, 3, 803, 1, NULL)');

        $payload = self::assertSucceeded($this->repo()->getFileHistoryPageForJob(1, 1, 10));
        self::assertIsArray($payload['rows']);
        $read = static fn(mixed $row): array => is_array($row) ? [$row['id'], $row['status'], $row['report_json'], $row['file_path']] : [];
        $reason = '{"v":1,"summary":"Already processed by this task","details":[]}';
        self::assertSame([
            [0, 'skipped', $reason, '/a/one.mkv'],
            [0, 'evaluated', null, null],
            [0, 'processing', null, null],
        ], array_map($read, $payload['rows']));
        self::assertSame([0, 'skipped', $reason, '/a/one.mkv'], $read(self::assertSucceeded($this->repo()->getLatestFileHistoryForJobAndMediaFile(1, 801))));
    }

    /** Following locates the current file without changing the list order or filters. */
    public function testFollowingLocatesTheCurrentFilesFilteredPage(): void
    {
        $this->db->exec(
            "INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, file_path, status) VALUES
                (1, 701, '/z/alpha.mkv', 'evaluated'),
                (1, 702, '/z/Bravo.mkv', 'failed'),
                (1, 703, '/z/charlie.mkv', 'processing'),
                (1, 704, '/z/delta.mkv', 'failed')",
        );
        $cases = [
            [703, '', TaskMonitorTab::All, 1, 2, [703, 704]],
            [704, '', TaskMonitorTab::Failed, 1, 1, [702, 704]],
            [704, 'delta', TaskMonitorTab::All, 1, 1, [704]],
            [703, '', TaskMonitorTab::Failed, 1, 1, [702, 704]],
            [999, '', TaskMonitorTab::All, 2, 2, [703, 704]],
        ];
        foreach ($cases as [$followId, $query, $tab, $requestedPage, $expectedPage, $expectedIds]) {
            $payload = self::assertSucceeded($this->repo()->getFileHistoryPageForJob(1, $requestedPage, 2, $query, $tab, $followId));
            self::assertSame($expectedPage, $payload['page']);
            self::assertIsArray($payload['rows']);
            self::assertSame($expectedIds, array_column($payload['rows'], 'media_file_id'));
        }
    }

    /**
     * The two read paths must produce identically-shaped rows.
     *
     * getFileHistoryPageForJob() feeds the full-page task-monitor refresh;
     * getLatestFileHistoryForJobAndMediaFile() feeds the Mercure per-row partial. Both
     * render through task-monitor-row.php, and the column list of the second is a hand-copy
     * of the first. The docblock says so.
     *
     * A column added to one and not the other does not fail: PHP reads a missing key as
     * null, so the partial renders with that piece of the row blank. The live-updating row
     * would then quietly lose a column the same row shows after a manual refresh, which
     * looks like a Mercure delivery problem rather than a SELECT list that grew on one side.
     * That is the same "works one way, not the other" asymmetry that is nearly impossible
     * to attribute from a bug report.
     */
    public function testBothReadPathsReturnTheSameColumns(): void
    {
        $this->db->exec(
            "INSERT INTO media_files (id, file_path, filename, file_extension)
             VALUES (401, '/movies/live.mkv', 'live.mkv', 'mkv')",
        );
        $this->db->exec(
            "INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, status)
             VALUES (1, 401, 'success')",
        );

        $page = $this->repo()->getFileHistoryPageForJob(1, 1, 100);
        $latest = $this->repo()->getLatestFileHistoryForJobAndMediaFile(1, 401);

        $this->assertTrue($page->isSuccess(), 'The page query failed.');
        $this->assertTrue($latest->isSuccess(), 'The per-row query failed.');

        $payload = $page->getValue();
        $this->assertIsArray($payload);
        $this->assertArrayHasKey('rows', $payload);
        $this->assertIsArray($payload['rows']);
        $this->assertNotEmpty($payload['rows'], 'The page returned no rows to compare against.');

        $pageRow = $payload['rows'][0];
        $this->assertIsArray($pageRow);
        $latestRow = $latest->getValue();
        $this->assertIsArray($latestRow);
        $this->assertNotEmpty($latestRow, 'The per-row query returned nothing to compare.');

        $pageColumns = array_keys($pageRow);
        $latestColumns = array_keys($latestRow);
        sort($pageColumns);
        sort($latestColumns);

        $this->assertSame(
            $pageColumns,
            $latestColumns,
            "The two task-monitor read paths select different columns, so the live row and "
            . "the refreshed row render differently.\n"
            . 'Only in the page query: ' . implode(', ', array_diff($pageColumns, $latestColumns)) . "\n"
            . 'Only in the per-row query: ' . implode(', ', array_diff($latestColumns, $pageColumns)),
        );
    }


    public function testAcceptedOutputIdsResolveToPreviewableFiles(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension)
            VALUES (501, '/movies/original.mkv', 'original.mkv', 'mkv'),
                   (502, '/movies/part-one.mkv', 'part-one.mkv', 'mkv'),
                   (503, '/movies/part-two.mkv', 'part-two.mkv', 'mkv')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\"
            (job_id, media_file_id, status, output_media_file_ids_json)
            VALUES (1, 501, 'evaluated', '[502,503]')");

        $page = $this->repo()->getFileHistoryPageForJob(1, 1, 100);
        self::assertTrue($page->isSuccess());
        $value = $page->getValue();
        self::assertIsArray($value);
        $rows = $value['rows'];
        self::assertIsArray($rows);
        self::assertCount(1, $rows);
        self::assertIsArray($rows[0]);
        $outputFilesJson = $rows[0]['output_files_json'];
        self::assertIsString($outputFilesJson);
        $outputs = json_decode($outputFilesJson, true);
        self::assertIsArray($outputs);
        self::assertSame([502, 503], array_column($outputs, 'id'));
        self::assertSame(['part-one.mkv', 'part-two.mkv'], array_column($outputs, 'name'));

        $latest = $this->repo()->getLatestFileHistoryForJobAndMediaFile(1, 501);
        self::assertTrue($latest->isSuccess());
        $latestValue = $latest->getValue();
        self::assertIsArray($latestValue);
        self::assertSame($outputFilesJson, $latestValue['output_files_json']);
    }

    /**
     * Retry Blocked takes the files the Blocked tab lists, whether the reason is in the file's
     * report or among the run's reasons, and not a file skipped or unchanged for a reason the task
     * does not declare blocked, a failed file, or a file of another run.
     */
    public function testBlockedPathsAreTheFilesTheBlockedTabLists(): void
    {
        $blocked = 'The difference of 12.5 s is over the 10 s that is trimmed automatically';
        $report = static fn(string $summary): string => "'" . (new FileReport($summary))->toJson() . "'";
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension) VALUES
            (711, '/tv/a.mkv', 'a.mkv', 'mkv'), (712, '/tv/b.mkv', 'b.mkv', 'mkv'), (713, '/tv/c.mkv', 'c.mkv', 'mkv'),
            (714, '/tv/d.mkv', 'd.mkv', 'mkv'), (715, '/tv/e.mkv', 'e.mkv', 'mkv'), (716, '/tv/f.mkv', 'f.mkv', 'mkv')");
        $this->db->exec(
            'INSERT INTO "runtime"."job_files" (job_id, media_file_id, status, effect, report_json) VALUES
                (1, 711, \'skipped\', NULL, ' . $report($blocked) . '),
                (1, 712, \'evaluated\', NULL, ' . $report($blocked) . '),
                (1, 713, \'skipped\', NULL, ' . $report('Nothing to trim') . '),
                (1, 714, \'failed\', NULL, NULL),
                (1, 715, \'skipped\', NULL, NULL),
                (2, 716, \'skipped\', NULL, ' . $report($blocked) . ')',
        );
        $repo = $this->repo();
        $this->db->exec('INSERT INTO "runtime"."job_file_reasons" (job_id, reason_id, summary) VALUES (1, 1, \'' . $blocked . '\')');
        $this->db->exec('UPDATE "runtime"."job_listed_files" SET reason_id = 1, job_file_id = NULL WHERE media_file_id = 715');

        $task = RepairDurationMismatch::class;
        $paths = self::assertSucceeded($repo->getBlockedFilePathsForJob(1, $task));
        sort($paths);
        self::assertSame(['/tv/a.mkv', '/tv/b.mkv', '/tv/e.mkv'], $paths);
        self::assertSame(['/tv/b.mkv'], self::assertSucceeded($repo->getBlockedFilePathsForJob(1, $task, [712, 713])));
        self::assertSame([], self::assertSucceeded($repo->getBlockedFilePathsForJob(1, ConvertToMp4::class)), 'A task that declares no blocked reason has no blocked file.');
    }

    public function testDeferredPathsExcludeOrdinarySkipsAndOtherJobs(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension) VALUES
            (901, '/tv/a.mkv', 'a.mkv', 'mkv'), (902, '/tv/b.mkv', 'b.mkv', 'mkv'), (903, '/tv/c.mkv', 'c.mkv', 'mkv')");
        $this->db->exec("INSERT INTO runtime.job_files (job_id, media_file_id, status, effect) VALUES
            (1, 901, 'skipped', 'deferred'), (1, 902, 'skipped', NULL), (2, 903, 'skipped', 'deferred')");
        $paths = $this->repo()->getDeferredFilePathsForJob(1);
        self::assertTrue($paths->isSuccess());
        self::assertSame(['/tv/a.mkv'], $paths->getValue());
        $filtered = $this->repo()->getDeferredFilePathsForJob(1, [902]);
        self::assertTrue($filtered->isSuccess());
        self::assertSame([], $filtered->getValue());
    }

    /**
     * The files Read Detailed MediaInfo and Run Again takes are the deferred files whose sentence
     * says they wait for their Detailed MediaInfo, read from the file's report or from the run's
     * reasons, and not a file deferred for another reason or one of another run.
     */
    public function testTheFilesThatWaitForDetailedMediaInfoAreTheDeferredFilesThatSaySo(): void
    {
        $report = static fn(string $summary): string => "'" . str_replace("'", "''", (new FileReport($summary))->toJson()) . "'";
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension) VALUES
            (901, '/tv/a.mkv', 'a.mkv', 'mkv'), (902, '/tv/b.mkv', 'b.mkv', 'mkv'), (903, '/tv/c.mkv', 'c.mkv', 'mkv'),
            (904, '/tv/d.mkv', 'd.mkv', 'mkv'), (905, '/tv/e.mkv', 'e.mkv', 'mkv'), (906, '/tv/f.mkv', 'f.mkv', 'mkv')");
        $this->db->exec('INSERT INTO "runtime"."job_files" (job_id, media_file_id, status, effect, report_json) VALUES
            (1, 901, \'skipped\', \'deferred\', ' . $report(DetailedMediaInfoCheck::STILL_BEING_READ) . '),
            (1, 902, \'skipped\', \'deferred\', ' . $report('This file is open in Plex.') . '),
            (1, 903, \'skipped\', NULL, ' . $report(DetailedMediaInfoCheck::NEEDS_DETAILED) . '),
            (1, 904, \'skipped\', \'deferred\', ' . $report(DetailedMediaInfoCheck::READ_FAILED_NOW . ': The file did not open.') . '),
            (1, 905, \'skipped\', \'deferred\', NULL),
            (2, 906, \'skipped\', \'deferred\', ' . $report(DetailedMediaInfoCheck::LAST_READ_FAILED) . ')');
        $repo = $this->repo();
        $this->db->exec('INSERT INTO "runtime"."job_file_reasons" (job_id, reason_id, summary) VALUES (1, 1, \'' . DetailedMediaInfoCheck::SCHEDULE_TAKES_IT_NEXT . '\')');
        $this->db->exec('UPDATE "runtime"."job_listed_files" SET reason_id = 1 WHERE media_file_id = 905');

        $paths = self::assertSucceeded($repo->getDetailedMediaInfoWaitPathsForJob(1));
        sort($paths);
        self::assertSame(['/tv/a.mkv', '/tv/d.mkv', '/tv/e.mkv'], $paths);
        self::assertSame(['/tv/d.mkv'], self::assertSucceeded($repo->getDetailedMediaInfoWaitPathsForJob(1, [904, 902])));
        self::assertSame([1 => 3, 2 => 1], self::assertSucceeded($repo->detailedMediaInfoWaitCounts([1, 2, 3])));
    }

    /**
     * The monitor's rows, by media file id, for the marks a row shows about what happened to
     * its file after the run.
     *
     * @return array<int, array<mixed>>
     */
    private function monitorRowsByFile(): array
    {
        $page = self::assertSucceeded($this->repo()->getFileHistoryPageForJob(1, 1, 100));
        self::assertIsArray($page);
        $rows = $page['rows'] ?? [];
        self::assertIsArray($rows);
        $byFile = [];
        foreach ($rows as $row) {
            self::assertIsArray($row);
            self::assertIsInt($row['media_file_id']);
            $byFile[$row['media_file_id']] = $row;
        }
        return $byFile;
    }

    /** A deferred file that Retry Deferred handed to a later task names that task, and only that file does. */
    public function testARowNamesTheTaskThatRetriesItsFile(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension)
            VALUES (601, '/movies/deferred.mkv', 'deferred.mkv', 'mkv'),
                   (602, '/movies/other.mkv', 'other.mkv', 'mkv')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, status, effect)
            VALUES (1, 601, 'skipped', 'deferred'), (1, 602, 'skipped', 'deferred')");
        StoredRuns::open($this->db);
        $this->db->exec("INSERT INTO stored_runs (id, task_key, target_paths_json, retry_of_job_id)
            VALUES (5, 'test-task', '[\"/movies/deferred.mkv\"]', 1),
                   (6, 'test-task', '[\"/movies/deferred.mkv\"]', NULL)");

        $rows = $this->monitorRowsByFile();

        self::assertSame(5, $rows[601]['retried_in_job_id']);
        self::assertNull($rows[602]['retried_in_job_id']);
    }

    /**
     * A row whose staged output a person rejected reads whether its task still skips the file, from
     * the task's processed memory, so the row offers Allow Again exactly while the skip stands. Any
     * other status of the memory, another task's skip, and a row that was not rejected read 0.
     */
    public function testARejectedRowReadsWhetherItsTasksSkipOfTheFileStands(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension)
            VALUES (631, '/movies/skipped.mkv', 'skipped.mkv', 'mkv'),
                   (632, '/movies/kept.mkv', 'kept.mkv', 'mkv'),
                   (633, '/movies/other-task.mkv', 'other-task.mkv', 'mkv'),
                   (634, '/movies/staged.mkv', 'staged.mkv', 'mkv')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, status, effect)
            VALUES (1, 631, 'evaluated', 'rejected'), (1, 632, 'evaluated', 'rejected'),
                   (1, 633, 'evaluated', 'rejected'), (1, 634, 'evaluated', 'staged')");
        $this->db->exec("INSERT INTO task_processed_files (task_key, media_file_id, status, job_id)
            VALUES ('test-task', 631, 'rejected', 1), ('test-task', 632, 'success', 1),
                   ('another-task', 633, 'rejected', 7), ('test-task', 634, 'rejected', 1)");

        $rows = $this->monitorRowsByFile();

        self::assertSame(1, $rows[631]['skip_stands']);
        self::assertSame(0, $rows[632]['skip_stands']);
        self::assertSame(0, $rows[633]['skip_stands']);
        self::assertSame(0, $rows[634]['skip_stands']);

        $this->db->exec("DELETE FROM task_processed_files WHERE task_key = 'test-task' AND media_file_id = 631");
        self::assertSame(0, $this->monitorRowsByFile()[631]['skip_stands']);
    }

    /** An original put back after the run marks its row restored, and one put back before the run does not. */
    public function testARowIsMarkedRestoredOnlyByARestoreAfterTheRun(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, deleted_at)
            VALUES (611, '/movies/restored.mkv', 'restored.mkv', 'mkv', NULL),
                   (612, '/movies/restored.mp4', 'restored.mp4', 'mp4', '2026-11-30 11:00:00'),
                   (613, '/movies/earlier.mkv', 'earlier.mkv', 'mkv', NULL)");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, new_media_file_id, status, effect, resolved_at)
            VALUES (1, 611, 612, 'success', 'changed', '2026-11-30 10:00:00'),
                   (1, 613, NULL, 'success', 'changed', '2026-11-30 10:00:00')");
        $this->db->exec("INSERT INTO media_file_events (media_file_id, new_media_file_id, kind, created_at)
            VALUES (612, 611, 'restored', '2026-11-30 11:00:00'),
                   (613, NULL, 'restored', '2026-11-30 09:00:00')");

        $rows = $this->monitorRowsByFile();

        self::assertSame(1, $rows[611]['restored']);
        self::assertSame(0, $rows[613]['restored']);
    }

    /** A file the run added from a row's file, and the outputs it left in Staged Files, reach that row. */
    public function testARowCarriesTheFilesItsRunAddedAndTheOutputsItStaged(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension)
            VALUES (621, '/music/album.mka', 'album.mka', 'mka'),
                   (622, '/music/album.ac3', 'album.ac3', 'ac3'),
                   (623, '/movies/staged.mkv', 'staged.mkv', 'mkv')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, status, effect)
            VALUES (1, 621, 'success', 'changed'), (1, 623, 'success', 'staged')");
        $this->db->exec("INSERT INTO media_file_events (media_file_id, new_media_file_id, job_id, kind, details_json)
            VALUES (622, 622, 1, 'added', '{\"made_from\":621}')");
        $this->db->exec("INSERT INTO staged_outputs (job_id, media_file_id, outputs_json)
            VALUES (1, 623, '[{\"role\":\"replacement\",\"final_path\":\"/movies/staged.mp4\"}]')");

        $rows = $this->monitorRowsByFile();

        self::assertIsString($rows[621]['added_files_json']);
        $added = json_decode($rows[621]['added_files_json'], true);
        self::assertIsArray($added);
        self::assertSame([622], array_column($added, 'id'));
        self::assertNull($rows[621]['staged_outputs_json']);
        self::assertIsString($rows[623]['staged_outputs_json']);
        self::assertStringContainsString('/movies/staged.mp4', $rows[623]['staged_outputs_json']);
        self::assertIsString($rows[623]['added_files_json']);
        self::assertSame([], json_decode($rows[623]['added_files_json'], true));
    }

    /**
     * A row of a run that stands for no library file and changed its file, as a written tvshow.nfo
     * does, names that file, and a row of a library file, an unchanged row, or a row of another run
     * names none.
     */
    public function testARowThatWroteItsOwnFileNamesIt(): void
    {
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (id, job_id, media_file_id, status, effect, file_path, created_at)
            VALUES (51, 1, 0, 'evaluated', 'changed', '/tv/A/tvshow.nfo', '2026-11-30 10:00:00'),
                   (52, 1, 0, 'evaluated', 'would_change', '/tv/B/tvshow.nfo', '2026-11-30 10:00:00'),
                   (53, 1, 7, 'evaluated', 'changed', '/tv/C/tvshow.nfo', '2026-11-30 10:00:00')");

        $found = self::assertSucceeded($this->repo()->findWrittenRowFile(1, 51));
        self::assertInstanceOf(\App\Library\Files\WrittenSidecar::class, $found);
        self::assertSame(['tvshow.nfo', '/tv/A/tvshow.nfo'], [$found->name, $found->path]);
        foreach ([[1, 52], [1, 53], [2, 51], [1, 99]] as [$job, $row]) {
            self::assertNull(self::assertSucceeded($this->repo()->findWrittenRowFile($job, $row)), 'row ' . $row . ' of run ' . $job);
        }
    }

    /** The row's report keeps the time and size the run read from the file it wrote, and an older report keeps none. */
    public function testARowThatWroteItsOwnFileCarriesTheTimeAndSizeTheRunRead(): void
    {
        $report = \App\Tasks\Batch\Results\FileReport::summary('Wrote tvshow.nfo')->withWritten(new \App\Library\Files\WrittenStamp(1764500000, 412));
        $stmt = $this->db->prepare("INSERT INTO \"runtime\".\"job_files\" (id, job_id, media_file_id, status, effect, file_path, report_json, created_at)
            VALUES (61, 1, 0, 'evaluated', 'changed', '/tv/D/tvshow.nfo', :report, '2026-11-30 10:00:00'),
                   (62, 1, 0, 'evaluated', 'changed', '/tv/E/tvshow.nfo', '{\"v\":1,\"summary\":\"Wrote tvshow.nfo\",\"details\":[]}', '2026-11-30 10:00:00')");
        self::assertNotFalse($stmt);
        $stmt->bindValue(':report', $report->toJson(), SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());

        $stamped = self::assertSucceeded($this->repo()->findWrittenRowFile(1, 61));
        $older = self::assertSucceeded($this->repo()->findWrittenRowFile(1, 62));

        self::assertInstanceOf(\App\Library\Files\WrittenSidecar::class, $stamped);
        self::assertEquals(new \App\Library\Files\WrittenStamp(1764500000, 412), $stamped->stamp);
        self::assertInstanceOf(\App\Library\Files\WrittenSidecar::class, $older);
        self::assertNull($older->stamp);
    }

    /**
     * The .plexmatch or NFO files a run wrote reach the row of its file, by the event that
     * recorded each one, and a sidecar recorded without its path, by another run, or for another
     * file does not.
     */
    public function testARowCarriesTheFilesItsRunWrote(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension)
            VALUES (631, '/tv/A/S01E01.mkv', 'S01E01.mkv', 'mkv'), (632, '/tv/B/S01E01.mkv', 'S01E01.mkv', 'mkv')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, status, effect)
            VALUES (1, 631, 'success', 'changed'), (1, 632, 'success', 'changed')");
        $this->db->exec("INSERT INTO media_file_events (id, media_file_id, job_id, kind, details_json) VALUES
            (71, 631, 1, 'sidecar_written', '{\"detail\":\"tvshow.nfo\",\"path\":\"/tv/A/tvshow.nfo\"}'),
            (72, 631, 1, 'sidecar_written', '{\"detail\":\"S01E01.nfo\",\"path\":\"/tv/A/S01E01.nfo\"}'),
            (73, 631, 1, 'sidecar_written', '{\"detail\":\"mediainfo\"}'),
            (74, 631, 2, 'sidecar_written', '{\"detail\":\".plexmatch\",\"path\":\"/tv/A/.plexmatch\"}'),
            (75, 632, 1, 'tag_added', '{\"detail\":\"x\",\"path\":\"/tv/B/x\"}')");

        $rows = $this->monitorRowsByFile();

        self::assertIsString($rows[631]['written_files_json']);
        self::assertSame(
            [['id' => 71, 'name' => 'tvshow.nfo', 'path' => '/tv/A/tvshow.nfo'], ['id' => 72, 'name' => 'S01E01.nfo', 'path' => '/tv/A/S01E01.nfo']],
            json_decode($rows[631]['written_files_json'], true),
        );
        self::assertIsString($rows[632]['written_files_json']);
        self::assertSame([], json_decode($rows[632]['written_files_json'], true));
    }
}
