<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Manage\RenameFiles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use App\Web\Repositories\FileHistoryIdentities;
use App\Web\Repositories\FileHistoryRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Json\JsonErrorText;
use Tests\Support\Tasks\ListsSeededJobFiles;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * fetchFileHistoryByMediaFileId() joins task.job_files against the "jobs"
 * table. Which moved from the task schema into the main database. This
 * test locks in that cross-schema join and the durable/prunable merge
 * (media_file_events UNION job_files, deduped on the disposition identity.
 * file + produced file + job. So ANY change status dedupes, not just
 * success/changed; and skipped rows survive for the "Skipped" toggle).
 */
final class FileHistoryRepositoryTest extends TestCase
{
    use AssertsResults;

    use CreatesTemporaryDirectories;

    use ListsSeededJobFiles;

    private string $tempDir;
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('mtr-filehist');

        $libraryDb = $this->createMainDatabase();
        $this->db = $libraryDb->getDb();

        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        self::assertSucceeded($taskDb->ensureAttached($this->db));

        // v23 identity shape: media_items no longer carries media_entry_id; the
        // item to entry link lives in the media_entry_items junction. The production
        // file-history SQL reads that junction, so it must exist here too.
        $this->db->exec("CREATE TABLE media_items (id INTEGER PRIMARY KEY AUTOINCREMENT, media_title_id INTEGER, part_number INTEGER NOT NULL DEFAULT 1, kind TEXT NOT NULL DEFAULT 'media', extra_key TEXT, media_title_extra_id INTEGER, video_item_id INTEGER)");
        $this->db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT)');
        $this->db->exec('CREATE TABLE media_volumes (id INTEGER PRIMARY KEY AUTOINCREMENT, media_title_id INTEGER NOT NULL, number INTEGER)');
        $this->db->exec('CREATE TABLE media_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, media_volume_id INTEGER NOT NULL, media_title_id INTEGER NOT NULL, number INTEGER NOT NULL)');
        foreach (CurrentSchema::MEDIA_ENTRY_ITEM_HISTORY_DDL as $statement) {
            $this->db->exec($statement);
        }
        $this->db->exec('CREATE TABLE media_entry_items (
            media_entry_id INTEGER NOT NULL, media_item_id INTEGER NOT NULL, media_title_id INTEGER NOT NULL,
            position INTEGER NOT NULL DEFAULT 1, created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (media_entry_id, media_item_id), UNIQUE (media_item_id, position)
        )');
        // No trashed_path column: it was evicted to the media_file_trash_entries side table in
        // v41 to keep this append-only backbone slim (see CurrentSchema::mediaFilesColumnSql()).
        $this->db->exec('CREATE TABLE media_files (
            id INTEGER PRIMARY KEY AUTOINCREMENT, media_item_id INTEGER, file_path TEXT, filename TEXT,
            file_extension TEXT, file_size INTEGER DEFAULT 0, file_mtime INTEGER DEFAULT 0, edge_hash BLOB,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP, deleted_at TEXT, deleted_reason TEXT
        )');
        $this->db->exec('CREATE TABLE media_file_trash_entries (
            media_file_id INTEGER PRIMARY KEY, trashed_path TEXT NOT NULL,
            deleted_at TEXT, deleted_reason TEXT
        )');
        $this->db->exec('CREATE TABLE media_file_snapshots (media_file_id INTEGER PRIMARY KEY, captured_at TEXT NOT NULL, snapshot_json TEXT NOT NULL)');
        $this->db->exec("CREATE TABLE jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT, task_key TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'queued',
            started_at TEXT, finished_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, result_snapshot_json TEXT
        )");
        $this->db->exec('CREATE TABLE media_file_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT, media_file_id INTEGER NOT NULL, new_media_file_id INTEGER,
            job_id INTEGER, task_key TEXT, kind TEXT NOT NULL, details_json TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        )');
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
    }

    public function testFetchFileHistoryJoinsJobsFromMainDatabase(): void
    {
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (1, 1)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (10, 1, '/lib/movie.mkv', 'movie.mkv', 'mkv', '2026-01-01 00:00:00')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, finished_at) VALUES (5, '" . TaskKeys::of(ConvertToMkv::class) . "', 'completed', '2026-01-02 00:00:00')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (id, job_id, media_file_id, status) VALUES (1, 5, 10, 'errored')");

        $repo = $this->makeRepo();
        $result = $repo->fetchFileHistoryByMediaFileId(10);

        $this->assertTrue($result->isSuccess());
        $payload = $result->getValue();
        $this->assertSame(1, count($payload['files']));
        $this->assertCount(1, $payload['task_rows']);
        $this->assertSame(TaskKeys::of(ConvertToMkv::class), $payload['task_rows'][0]['task_key']);
        $this->assertSame('errored', $payload['task_rows'][0]['result_status']);
    }

    public function testFetchFileHistorySurfacesProducedVersionIdOnTaskRows(): void
    {
        // A task consumed file 10 and produced file 11 (recorded as a durable
        // lineage event). The task row must carry new_media_file_id so the
        // presenter can attribute the task to the version it produced.
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (9, 9)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at, deleted_at, deleted_reason)
                          VALUES (10, 9, '/lib/old.mkv', 'old.mkv', 'mkv', '2026-01-01 00:00:00', '2026-01-02 00:00:00', 'moved')");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (11, 9, '/lib/new.mkv', 'new.mkv', 'mkv', '2026-01-02 00:00:00')");
        $this->db->exec("INSERT INTO media_file_events (media_file_id, new_media_file_id, task_key, kind, created_at)
                          VALUES (10, 11, '" . TaskKeys::of(RemoveNonEnglishSubtitles::class) . "', 'success', '2026-01-02 00:00:00')");

        $repo = $this->makeRepo();
        $result = $repo->fetchFileHistoryByMediaFileId(11);

        $this->assertTrue($result->isSuccess());
        $payload = $result->getValue();
        $this->assertCount(1, $payload['task_rows']);
        $this->assertSame(10, $payload['task_rows'][0]['media_file_id']);
        $this->assertSame(11, $payload['task_rows'][0]['new_media_file_id']);
    }

    public function testEventTaskKeyIsOverriddenByItsJobsRow(): void
    {
        // media_file_events.task_key is stamped by the worker from its env; the
        // detached worker boots its Config as 'index' and stamped that literal
        // onto 73 events whose jobs row names the real task. Since the history
        // timeline now NAMES the task that replaced a version, the jobs row must
        // win. Otherwise the modal confidently reports the wrong task.
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (21, 21)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at, deleted_at, deleted_reason)
                          VALUES (30, 21, '/lib/old.mp4', 'old.mp4', 'mp4', '2026-01-01 00:00:00', '2026-01-02 00:00:00', 'processed')");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (31, 21, '/lib/new.mkv', 'new.mkv', 'mkv', '2026-01-02 00:00:00')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, finished_at) VALUES (30, '" . TaskKeys::of(ConvertToMkv::class) . "', 'completed', '2026-01-02 00:00:00')");
        $this->db->exec("INSERT INTO media_file_events (media_file_id, new_media_file_id, job_id, task_key, kind, created_at)
                          VALUES (30, 31, 30, 'index', 'success', '2026-01-02 00:00:00')");

        $repo = $this->makeRepo();
        $result = $repo->fetchFileHistoryByMediaFileId(31);

        $this->assertTrue($result->isSuccess());
        $payload = $result->getValue();
        $this->assertCount(1, $payload['task_rows']);
        $this->assertSame(TaskKeys::of(ConvertToMkv::class), $payload['task_rows'][0]['task_key']);
    }

    public function testEventTaskKeySurvivesWhenTheEventHasNoJobScope(): void
    {
        // No job_id to nothing to override with, so the event's own id stands.
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (22, 22)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at, deleted_at, deleted_reason)
                          VALUES (32, 22, '/lib/a.mkv', 'a.mkv', 'mkv', '2026-01-01 00:00:00', '2026-01-02 00:00:00', 'processed')");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (33, 22, '/lib/b.mkv', 'b.mkv', 'mkv', '2026-01-02 00:00:00')");
        $this->db->exec("INSERT INTO media_file_events (media_file_id, new_media_file_id, task_key, kind, created_at)
                          VALUES (32, 33, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'success', '2026-01-02 00:00:00')");

        $repo = $this->makeRepo();
        $result = $repo->fetchFileHistoryByMediaFileId(33);

        $this->assertTrue($result->isSuccess());
        $payload = $result->getValue();
        $this->assertCount(1, $payload['task_rows']);
        $this->assertSame(TaskKeys::of(CleanSubtitleFiles::class), $payload['task_rows'][0]['task_key']);
    }

    public function testFetchFileHistoryMergesDurableEventsWithoutDuplicatingSuccessRows(): void
    {
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (2, 2)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (20, 2, '/lib/show.mkv', 'show.mkv', 'mkv', '2026-01-01 00:00:00')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, finished_at) VALUES (6, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'completed', '2026-01-02 00:00:00')");

        // job_files still has the fresh 'success' row (not yet pruned)…
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (id, job_id, media_file_id, status) VALUES (2, 6, 20, 'success')");
        // …and the durable event was already recorded for the same disposition.
        $this->db->exec("INSERT INTO media_file_events (media_file_id, job_id, task_key, kind, created_at)
                          VALUES (20, 6, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'success', '2026-01-02 00:00:00')");

        $repo = $this->makeRepo();
        $result = $repo->fetchFileHistoryByMediaFileId(20);

        $this->assertTrue($result->isSuccess());
        $payload = $result->getValue();
        // Exactly one task row. The job_files 'success' row is excluded because
        // media_file_events already durably represents this same disposition.
        $this->assertCount(1, $payload['task_rows']);
        $this->assertSame(TaskKeys::of(CleanSubtitleFiles::class), $payload['task_rows'][0]['task_key']);
    }

    /**
     * A durable event wins the dedup but carries no report, so its row reads the report from
     * the run's job_files row, and a row only in job_files carries its own.
     */
    public function testATaskRowCarriesTheRunsReportFromEitherStore(): void
    {
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (2, 2)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (20, 2, '/lib/show.mkv', 'show.mkv', 'mkv', '2026-01-01 00:00:00')");
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        $this->db->exec("INSERT INTO jobs (id, task_key, status, finished_at) VALUES (6, '$taskKey', 'completed', '2026-01-02 00:00:00')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, finished_at) VALUES (7, '$taskKey', 'completed', '2026-01-03 00:00:00')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (id, job_id, media_file_id, status, report_json)
                          VALUES (2, 6, 20, 'evaluated', '{\"v\":1,\"summary\":\"Cleaned 1 subtitle\",\"details\":[]}')");
        $this->db->exec("INSERT INTO media_file_events (media_file_id, job_id, task_key, kind, created_at)
                          VALUES (20, 6, '$taskKey', 'success', '2026-01-02 00:00:00')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (id, job_id, media_file_id, status, report_json, created_at)
                          VALUES (3, 7, 20, 'evaluated', '{\"v\":1,\"summary\":\"1 subtitle is already clean\",\"details\":[]}', '2026-01-03 00:00:00')");

        $result = $this->makeRepo()->fetchFileHistoryByMediaFileId(20);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $summaries = array_map(
            static fn(array $row): string => $row['report_summary'],
            $result->getValue()['task_rows'],
        );
        $this->assertSame(['1 subtitle is already clean', 'Cleaned 1 subtitle'], $summaries);
    }

    /** A listed file with no job_files row reads its state, its run's reason and its run's time. */
    public function testAListedFileWithoutARowReadsItsStateReasonAndRunTime(): void
    {
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (2, 2)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (20, 2, '/lib/show.mkv', 'show.mkv', 'mkv', '2026-01-01 00:00:00')");
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        $this->db->exec("INSERT INTO jobs (id, task_key, status, started_at, finished_at) VALUES
                          (6, '$taskKey', 'completed', '2026-01-02 00:00:00', '2026-01-02 01:00:00'),
                          (7, '$taskKey', 'running', '2026-01-03 00:00:00', NULL)");
        $this->db->exec("INSERT INTO \"runtime\".\"job_file_reasons\" (job_id, reason_id, summary) VALUES (6, 1, 'No subtitles to clean')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_listed_files\" (job_id, seq, media_file_id, state, reason_id) VALUES
                          (6, 1, 20, 3, 1), (7, 1, 20, 4, NULL)");

        $result = $this->makeRepo()->fetchFileHistoryByMediaFileId(20);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertSame([
            [0, 7, 'skipped', '2026-01-03 00:00:00', ''],
            [0, 6, 'evaluated', '2026-01-02 01:00:00', 'No subtitles to clean'],
        ], array_map(static fn(array $row): array => [
            $row['task_file_history_id'], $row['task_job_id'], $row['result_status'], $row['created_at'], $row['report_summary'],
        ], $result->getValue()['task_rows']));
    }

    /** An event whose run left runtime.db reads the summary the event kept. */
    public function testAnEventWithoutItsRunReadsTheSummaryItKept(): void
    {
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (2, 2)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (20, 2, '/lib/show.mkv', 'show.mkv', 'mkv', '2026-01-01 00:00:00')");
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        $this->db->exec("INSERT INTO media_file_events (media_file_id, job_id, task_key, kind, details_json, created_at) VALUES
                          (20, 6, '$taskKey', 'success', '{\"summary\":\"Cleaned 2 subtitles\"}', '2026-01-02 00:00:00'),
                          (20, 5, '$taskKey', 'success', '{broken', '2026-01-01 00:00:00')");

        $result = $this->makeRepo()->fetchFileHistoryByMediaFileId(20);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertSame(['Cleaned 2 subtitles', ''], array_column($result->getValue()['task_rows'], 'report_summary'));
    }

    /** A damaged report reads as no summary, and one warning names the run and the file. */
    public function testADamagedReportReadsAsNoSummaryAndWarnsWithItsRun(): void
    {
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (2, 2)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (20, 2, '/lib/show.mkv', 'show.mkv', 'mkv', '2026-01-01 00:00:00')");
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        $this->db->exec("INSERT INTO jobs (id, task_key, status, finished_at) VALUES (7, '$taskKey', 'completed', '2026-01-03 00:00:00')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (id, job_id, media_file_id, status, report_json, created_at)
                          VALUES (3, 7, 20, 'evaluated', '{broken', '2026-01-03 00:00:00')");
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            'runtime.job_files.report_json of row job_id=7:media_file_id=20 is not valid JSON (' . JsonErrorText::of('{broken') . '); read as no report.',
            'FileHistoryRepository',
        );

        $result = $this->makeRepo($logger)->fetchFileHistoryByMediaFileId(20);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertSame([''], array_column($result->getValue()['task_rows'], 'report_summary'));
    }

    public function testFetchFileHistoryDoesNotDuplicateEvaluatedRowsRecordedInBothStores(): void
    {
        // The reported bug: a task that produced a new version but recorded its
        // per-file disposition as 'evaluated' writes to BOTH media_file_events
        // (because a new file was produced) and job_files. 'evaluated' was not in
        // the old hard-coded exclusion list, so it surfaced twice on the timeline.
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (4, 4)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at, deleted_at, deleted_reason)
                          VALUES (40, 4, '/lib/old.mkv', 'old.mkv', 'mkv', '2026-01-01 00:00:00', '2026-01-02 00:00:00', 'moved')");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (41, 4, '/lib/new.mkv', 'new.mkv', 'mkv', '2026-01-02 00:00:00')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, finished_at) VALUES (8, '" . TaskKeys::of(RenameFiles::class) . "', 'completed', '2026-01-02 00:00:00')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (id, job_id, media_file_id, new_media_file_id, status)
                          VALUES (4, 8, 40, 41, 'evaluated')");
        $this->db->exec("INSERT INTO media_file_events (media_file_id, new_media_file_id, job_id, task_key, kind, created_at)
                          VALUES (40, 41, 8, '" . TaskKeys::of(RenameFiles::class) . "', 'evaluated', '2026-01-02 00:00:00')");

        $repo = $this->makeRepo();
        $result = $repo->fetchFileHistoryByMediaFileId(41);

        $this->assertTrue($result->isSuccess());
        $payload = $result->getValue();
        // Exactly one row. The durable event wins; the equivalent job_files row
        // is dropped by the NOT EXISTS dedup keyed on (file, produced file, job).
        $this->assertCount(1, $payload['task_rows']);
        $this->assertSame(TaskKeys::of(RenameFiles::class), $payload['task_rows'][0]['task_key']);
        $this->assertSame('evaluated', $payload['task_rows'][0]['result_status']);
    }

    public function testFetchFileHistoryKeepsSkippedRowsForTheToggle(): void
    {
        // 'skipped' dispositions leave no durable event (nothing changed), so
        // they exist only in job_files. They used to be filtered out entirely;
        // they must now survive so the modal's "Skipped" toggle has rows to show.
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (5, 5)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (50, 5, '/lib/show.mkv', 'show.mkv', 'mkv', '2026-01-01 00:00:00')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, finished_at) VALUES (9, '" . TaskKeys::of(ConvertToMkv::class) . "', 'completed', '2026-01-02 00:00:00')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (id, job_id, media_file_id, status) VALUES (5, 9, 50, 'skipped')");
        // A later job left a pre-run 'queued' seed row for the same file (unique
        // per job, so it is a separate job). It is still filtered out as noise.
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (10, '" . TaskKeys::of(ConvertToMkv::class) . "', 'queued')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (id, job_id, media_file_id, status) VALUES (6, 10, 50, 'queued')");

        $repo = $this->makeRepo();
        $result = $repo->fetchFileHistoryByMediaFileId(50);

        $this->assertTrue($result->isSuccess());
        $payload = $result->getValue();
        $this->assertCount(1, $payload['task_rows'], 'The skipped row survives; the queued seed row does not.');
        $this->assertSame('skipped', $payload['task_rows'][0]['result_status']);
    }

    public function testFetchFileHistorySurvivesJobFilesPruning(): void
    {
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (3, 3)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (30, 3, '/lib/old.mkv', 'old.mkv', 'mkv', '2025-01-01 00:00:00')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, finished_at) VALUES (7, '" . TaskKeys::of(ConvertToMkv::class) . "', 'completed', '2025-02-01 00:00:00')");
        // job_files row was pruned. Only the durable event remains.
        $this->db->exec("INSERT INTO media_file_events (media_file_id, job_id, task_key, kind, created_at)
                          VALUES (30, 7, '" . TaskKeys::of(ConvertToMkv::class) . "', 'success', '2025-02-01 00:00:00')");

        $repo = $this->makeRepo();
        $result = $repo->fetchFileHistoryByMediaFileId(30);

        $this->assertTrue($result->isSuccess());
        $payload = $result->getValue();
        $this->assertCount(1, $payload['task_rows']);
        $this->assertSame(TaskKeys::of(ConvertToMkv::class), $payload['task_rows'][0]['task_key']);
    }

    // Grouping is by lineage + shared path, NOT media_item_id

    // A file that goes missing and is later restored at the same path shows one
    // continuous timeline. A file renamed/converted to a new path is grouped
    // via its media_file_events lineage edge. Sibling episodes that merely share
    // a title-level media_item_id are NOT grouped. See collectRelatedFileIds().

    public function testFileHistoryGroupsSoftDeletedAndLiveVersionsOfSameItem(): void
    {
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (40, 4)");

        // Old version: soft-deleted as 'missing'.
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at, deleted_at, deleted_reason)
                          VALUES (40, 40, '/lib/Show/S01E01.mkv', 'S01E01.mkv', 'mkv', '2026-01-01 00:00:00', '2026-02-01 00:00:00', 'missing')");

        // Replacement version: a later scan restored the file at the SAME path,
        // so the two are grouped as versions of one slot.
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (41, 40, '/lib/Show/S01E01.mkv', 'S01E01.mkv', 'mkv', '2026-03-01 00:00:00')");

        $repo = $this->makeRepo();

        // Looking up from either file must show BOTH versions in one timeline.
        $fromOld = $repo->fetchFileHistoryByMediaFileId(40);
        $this->assertTrue($fromOld->isSuccess());
        $oldPayload = $fromOld->getValue();
        $this->assertCount(2, $oldPayload['files'], 'History from the old (missing) file must include the replacement.');

        $fromNew = $repo->fetchFileHistoryByMediaFileId(41);
        $this->assertTrue($fromNew->isSuccess());
        $newPayload = $fromNew->getValue();
        $this->assertCount(2, $newPayload['files'], 'History from the replacement file must include the old (missing) version.');

        $ids = array_map(static fn(array $f): int => $f['id'], $newPayload['files']);
        $this->assertContains(40, $ids);
        $this->assertContains(41, $ids);
    }

    /** A rollback's discarded version must never sort above the current live file. */
    public function testFileHistoryAlwaysPutsTheLiveVersionFirst(): void
    {
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (42, 42)");
        $this->db->exec("INSERT INTO media_files
            (id, media_item_id, file_path, filename, file_extension, file_mtime, created_at)
            VALUES (90, 42, '/lib/Show/S01E01.mkv', 'S01E01.mkv', 'mkv', 100, '2026-03-01 00:00:00')");
        $this->db->exec("INSERT INTO media_files
            (id, media_item_id, file_path, filename, file_extension, file_mtime, created_at, deleted_at, deleted_reason)
            VALUES (91, 42, '/lib/Show/S01E01.mkv', 'S01E01.mkv', 'mkv', 999, '2026-03-02 00:00:00', '2026-03-03 00:00:00', 'rolled_back')");

        $result = $this->makeRepo()->fetchFileHistoryByMediaFileId(90);

        self::assertTrue($result->isSuccess());
        self::assertSame(
            [90, 91],
            array_column($result->getValue()['files'], 'id'),
            'The live version heads the timeline even when a rolled-back row has the newer file mtime.',
        );
    }

    public function testFileHistoryDoesNotGroupSiblingEpisodesSharingAMediaItem(): void
    {
        // Unmatched content: a single media_item spans the whole title, so
        // several DIFFERENT episodes share one media_item_id. They must not be
        // treated as versions of each other. This was the core bug (grouping
        // by media_item_id showed E01 to E02 to E01 in one file's history).
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (6, 6)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (60, 6, '/lib/Anime/E01.mkv', 'E01.mkv', 'mkv', '2026-01-01 00:00:00')");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (61, 6, '/lib/Anime/E02.mkv', 'E02.mkv', 'mkv', '2026-01-02 00:00:00')");

        $repo = $this->makeRepo();
        $result = $repo->fetchFileHistoryByMediaFileId(60);

        $this->assertTrue($result->isSuccess());
        $payload = $result->getValue();
        $ids = array_map(static fn(array $f): int => $f['id'], $payload['files']);
        $this->assertSame([60], $ids, 'A single episode is its own history — siblings sharing the media_item are excluded.');
    }

    public function testFileHistoryKeepsDistinctWorksUnderATitleLevelItemApart(): void
    {
        // A music album is a title-level item whose files have no SxxExx marker.
        // Different tracks must NOT be grouped, but a re-encode of the same track
        // (differing only in a [bracket] tag) must be. The normalized-stem key.
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (8, 8)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (80, 8, '/lib/Album/01 - Song A.flac', '01 - Song A.flac', 'flac', '2026-01-01 00:00:00')");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (81, 8, '/lib/Album/02 - Song B.flac', '02 - Song B.flac', 'flac', '2026-01-01 00:00:00')");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at, deleted_at, deleted_reason)
                          VALUES (82, 8, '/lib/Album/01 - Song A [v2].flac', '01 - Song A [v2].flac', 'flac', '2026-01-02 00:00:00', '2026-01-02 00:00:00', 'replaced')");

        $repo = $this->makeRepo();
        $ids = array_map(static fn(array $f): int => $f['id'], $repo->fetchFileHistoryByMediaFileId(80)->getValue()['files']);
        sort($ids);
        $this->assertSame([80, 82], $ids, 'Track A and its re-encode group; the different track B does not.');
    }

    public function testADiscClipsNavigationFileIsNotAVersionOfTheClip(): void
    {
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (9, 9)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (90, 9, '/lib/Movies/The Kid (1921)/BDMV/STREAM/00800.m2ts', '00800.m2ts', 'm2ts', '2026-01-01 00:00:00')");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (91, 9, '/lib/Movies/The Kid (1921)/BDMV/CLIPINF/00800.clpi', '00800.clpi', 'clpi', '2026-01-01 00:00:00')");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at, deleted_at, deleted_reason)
                          VALUES (92, 9, '/lib/Movies/The Kid (1921)/00800.mkv', '00800.mkv', 'mkv', '2026-01-02 00:00:00', '2026-01-02 00:00:00', 'replaced')");

        $repo = $this->makeRepo();
        $history = static fn(int $id): array => array_map(static fn(array $f): int => $f['id'], $repo->fetchFileHistoryByMediaFileId($id)->getValue()['files']);

        self::assertSame([[90, 92], [91]], [$history(90), $history(91)], 'A video of the same stem is a version, and the navigation file is neither one nor has one.');
    }

    public function testFileHistoryGroupsRenamedVersionsViaLineageEvent(): void
    {
        // A convert/rename produced a new file at a DIFFERENT path, recorded as
        // a media_file_events edge. Both versions must appear from either end,
        // even though they share no path.
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at, deleted_at, deleted_reason)
                          VALUES (70, 7, '/lib/Show/old.mkv', 'old.mkv', 'mkv', '2026-01-01 00:00:00', '2026-02-01 00:00:00', 'converted')");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (71, 7, '/lib/Show/new.mkv', 'new.mkv', 'mkv', '2026-02-01 00:00:00')");
        $this->db->exec("INSERT INTO media_file_events (media_file_id, new_media_file_id, kind, created_at)
                          VALUES (70, 71, 'changed', '2026-02-01 00:00:00')");

        $repo = $this->makeRepo();

        $idsOld = array_map(static fn(array $f): int => $f['id'], $repo->fetchFileHistoryByMediaFileId(70)->getValue()['files']);
        sort($idsOld);
        $this->assertSame([70, 71], $idsOld, 'History from the original must include the renamed replacement.');

        $idsNew = array_map(static fn(array $f): int => $f['id'], $repo->fetchFileHistoryByMediaFileId(71)->getValue()['files']);
        sort($idsNew);
        $this->assertSame([70, 71], $idsNew, 'History from the replacement must include the original.');
    }

    public function testFileHistoryResolvesWhenMediaItemIdIsNull(): void
    {
        // media_item_id is no longer a grouping key, so a file with a NULL
        // media_item_id still resolves its own single-version history rather
        // than failing outright.
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at, deleted_at, deleted_reason)
                          VALUES (50, NULL, '/lib/Orphaned/S01E01.mkv', 'S01E01.mkv', 'mkv', '2026-01-01 00:00:00', '2026-02-01 00:00:00', 'missing')");

        $repo = $this->makeRepo();
        $result = $repo->fetchFileHistoryByMediaFileId(50);

        $this->assertTrue($result->isSuccess());
        $payload = $result->getValue();
        $this->assertCount(1, $payload['files']);
        $this->assertSame(50, $payload['files'][0]['id']);
    }

    // Helpers

    /**
     * A file related to nothing is still its own history.
     *
     * `collectRelatedFileIds()` documents "always including $seedId", and the seed is
     * put into the walk's `$known` set as its literal starting entry. Nothing else ever
     * adds it, because a file with no lineage edge, no path-sharing sibling and no
     * item-and-episode sibling is returned by none of the three neighbor queries. Drop
     * that entry and the panel opens on a file whose own version list does not contain
     * it, which reads as "this file has no history" for every file in the library that
     * has never been through a task.
     *
     * Every other case in this file seeds a file that has at least one relation, so all
     * of them would survive that.
     */
    public function testAFileRelatedToNothingIsStillItsOwnHistory(): void
    {
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (70, 70)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (700, 70, '/lib/lonely.mkv', 'lonely.mkv', 'mkv', '2026-01-01 00:00:00')");

        $result = $this->makeRepo()->fetchFileHistoryByMediaFileId(700);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue();
        $this->assertCount(1, $payload['files'], 'The seed file must be its own single version.');
        $this->assertSame(700, (int) $payload['files'][0]['id']);
    }

    /**
     * The version walk follows a chain of replacements, not just its first hop.
     *
     * Four files, each its own media_item and its own path, joined *only* by lineage
     * edges 900 to 901 to 902 to 903. Nothing but the walk's frontier can reach 900 from 903:
     * the same-path and item-and-episode queries relate none of them, so each id is one
     * more iteration of the loop.
     *
     * That loop had never run a second time. Every existing case here relates its files
     * in a single hop, so the whole bounded breadth-first search. The frontier rebuild,
     * the iteration counter and the visited-set dedupe. Was exercised only for its
     * first pass, and `$frontier = array_keys($next)` could be reduced to
     * `$frontier = $next` with all 101 tests green. (That reduction is a hard TypeError
     * on the second hop: the neighbor fetchers filter with a `static fn(int $id)`, and
     * `$next` is keyed by id with `true` for a value.)
     *
     * Asserted newest-first as well as by membership: the panel lists versions, and a
     * walk that finds all four in the wrong order is a different bug with the same
     * count.
     */
    public function testAChainOfReplacementsIsWalkedEndToEnd(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $item = 90 + $i;
            $file = 900 + $i;
            $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES ({$item}, {$item})");
            $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                              VALUES ({$file}, {$item}, '/lib/v{$i}.mkv', 'v{$i}.mkv', 'mkv', '2026-01-0" . ($i + 1) . " 00:00:00')");
        }

        // 900 -> 901 -> 902 -> 903, one durable lineage edge per step.
        for ($i = 0; $i < 3; $i++) {
            $from = 900 + $i;
            $to = 901 + $i;
            $this->db->exec("INSERT INTO media_file_events (media_file_id, new_media_file_id, task_key, kind, created_at)
                              VALUES ({$from}, {$to}, '" . TaskKeys::of(ConvertToMkv::class) . "', 'success', '2026-01-0" . ($i + 2) . " 00:00:00')");
        }

        $result = $this->makeRepo()->fetchFileHistoryByMediaFileId(903);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue();

        $ids = array_map(static fn(array $f): int => (int) $f['id'], $payload['files']);
        sort($ids);
        $this->assertSame(
            [900, 901, 902, 903],
            $ids,
            'The walk must follow the chain past its first hop, from either end.',
        );

        // ...and from the other end, so the walk is not merely following new_media_file_id.
        $fromOldest = $this->makeRepo()->fetchFileHistoryByMediaFileId(900);
        $this->assertTrue($fromOldest->isSuccess(), $fromOldest->getMessage());
        $backwards = array_map(static fn(array $f): int => (int) $f['id'], $fromOldest->getValue()['files']);
        sort($backwards);
        $this->assertSame([900, 901, 902, 903], $backwards);
    }

    /**
     * The lowest id a `media_files` row can have is still a valid seed.
     *
     * `collectRelatedFileIds()` floors at `$seedId < 1`, and `<=` there would make id 1
     * The first row of a freshly built library, and the one a new install looks at
     * first. Return an empty component. The public method's own `< 1` guard is asserted
     * elsewhere; this is the private walk's, and the two are separate comparisons.
     */
    public function testTheLowestValidFileIdIsStillWalked(): void
    {
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (1, 1)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (1, 1, '/lib/first.mkv', 'first.mkv', 'mkv', '2026-01-01 00:00:00')");

        $result = $this->makeRepo()->fetchFileHistoryByMediaFileId(1);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertCount(1, $result->getValue()['files']);
        $this->assertSame(1, (int) $result->getValue()['files'][0]['id']);
    }

    /**
     * The history payload carries all five of its keys, and a task row all eight of its.
     *
     * Both shapes are read by name on the other side. The history modal's presenter and
     * its partial index into them directly. So a key that stops being emitted does not
     * raise anything here; it arrives at a view that renders an empty cell, or at a
     * presenter whose `??` default quietly stands in for the real value. Nothing in this
     * file was asserting `selected_media_file_id`, `media_item_id`, `scope_path`,
     * `task_file_history_id`, `task_job_id`, `created_at` or `task_job_status` at all,
     * so each could be deleted from the builder with the suite green.
     *
     * The key *set* is asserted, not just the values: a renamed key satisfies every
     * value assertion in the file while breaking every reader of it.
     */
    public function testTheHistoryPayloadAndItsTaskRowsKeepTheirWholeShape(): void
    {
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (80, 80)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at, deleted_at, deleted_reason)
                          VALUES (800, 80, '/lib/before.mkv', 'before.mkv', 'mkv', '2026-01-01 00:00:00', '2026-01-02 00:00:00', 'replaced')");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (801, 80, '/lib/after.mkv', 'after.mkv', 'mkv', '2026-01-02 00:00:00')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, finished_at) VALUES (88, '" . TaskKeys::of(ConvertToMkv::class) . "', 'completed', '2026-01-02 00:00:00')");
        $this->db->exec("INSERT INTO media_file_events (media_file_id, new_media_file_id, job_id, task_key, kind, created_at)
                          VALUES (800, 801, 88, '" . TaskKeys::of(ConvertToMkv::class) . "', 'success', '2026-01-02 03:04:05')");

        $result = $this->makeRepo()->fetchFileHistoryByMediaFileId(801);
        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue();

        $this->assertSame(
            ['selected_media_file_id', 'media_item_id', 'scope_path', 'files', 'identities', 'task_rows'],
            array_keys($payload),
            'The history payload lost or renamed a key its presenter reads by name.',
        );
        $this->assertSame(801, $payload['selected_media_file_id']);
        $this->assertSame(80, $payload['media_item_id']);
        $this->assertSame('/lib/after.mkv', $payload['scope_path']);

        $this->assertNotSame([], $payload['task_rows'], 'The fixture must produce a task row to shape-check.');
        $taskRow = $payload['task_rows'][0];

        $this->assertSame(
            [
                'task_file_history_id', 'media_file_id', 'new_media_file_id', 'task_job_id',
                'result_status', 'created_at', 'task_key', 'task_job_status', 'report_summary', 'effect', 'matched',
                'result_match_word', 'first_output_id',
            ],
            array_keys($taskRow),
            'A task row lost or renamed a key the history modal reads by name.',
        );
        $this->assertSame(800, $taskRow['media_file_id']);
        $this->assertSame(801, $taskRow['new_media_file_id']);
        $this->assertSame(88, $taskRow['task_job_id']);
        $this->assertSame(TaskKeys::of(ConvertToMkv::class), $taskRow['task_key']);
        $this->assertSame('2026-01-02 03:04:05', $taskRow['created_at']);

        // The durable branch selects `'' AS task_job_status` on purpose: a
        // media_file_events row records what happened to the FILE, and the job that did
        // it may have been pruned from runtime.db long since. Only the live job_files
        // branch can answer "what is that job doing now", which is asserted below.
        $this->assertSame('', $taskRow['task_job_status']);
    }

    /**
     * The live branch fills in `task_job_status`, and it is the job's status, not the
     * file's.
     *
     * The two columns are adjacent in the row and both are short lowercase words, so
     * `result_status` standing in for `task_job_status` reads correctly in every sample
     * anyone would look at by hand. 'success' beside 'completed'. While the history
     * modal's job badge then shows the file's disposition instead of the job's state.
     */
    public function testALiveJobFileRowCarriesTheJobStatusSeparatelyFromTheFileStatus(): void
    {
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (81, 81)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (810, 81, '/lib/live.mkv', 'live.mkv', 'mkv', '2026-01-01 00:00:00')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, finished_at) VALUES (89, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'failed', '2026-01-02 00:00:00')");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (id, job_id, media_file_id, status)
                          VALUES (89, 89, 810, 'success')");

        $result = $this->makeRepo()->fetchFileHistoryByMediaFileId(810);
        $this->assertTrue($result->isSuccess(), $result->getMessage());

        $taskRows = $result->getValue()['task_rows'];
        $this->assertCount(1, $taskRows);
        $this->assertSame('success', $taskRows[0]['result_status'], 'The file was processed successfully…');
        $this->assertSame('failed', $taskRows[0]['task_job_status'], '…by a job that failed overall.');
        $this->assertSame(89, $taskRows[0]['task_job_id']);
        $this->assertSame(TaskKeys::of(CleanSubtitleFiles::class), $taskRows[0]['task_key']);
    }

    public function testAFinderRowCarriesTheMatchWordItsRunStored(): void
    {
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES (82, 82)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, created_at)
                          VALUES (820, 82, '/lib/found.mkv', 'found.mkv', 'mkv', '2026-01-01 00:00:00')");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, finished_at, result_snapshot_json) VALUES
                          (90, 'finder', 'completed', '2026-01-02 00:00:00', '{\"profile\":\"finder\",\"words\":{\"match\":\"Orphaned\"},\"layout\":[]}'),
                          (91, 'finder', 'completed', '2026-01-03 00:00:00', NULL)");
        $this->db->exec("INSERT INTO \"runtime\".\"job_files\" (id, job_id, media_file_id, status, matched)
                          VALUES (90, 90, 820, 'evaluated', 1), (91, 91, 820, 'evaluated', 1)");

        $result = $this->makeRepo()->fetchFileHistoryByMediaFileId(820);
        $this->assertTrue($result->isSuccess(), $result->getMessage());

        $words = array_column($result->getValue()['task_rows'], 'result_match_word', 'task_job_id');
        $this->assertSame([91 => '', 90 => 'Orphaned'], $words, 'A run from before V147 stored no word.');
    }

    public function testInvalidAndUnknownIdsKeepTheirFailureMessages(): void
    {
        foreach ([0, -1, 9999] as $id) {
            $result = $this->makeRepo()->fetchFileHistoryByMediaFileId($id);
            self::assertSame([
                true,
                $id < 1 ? \App\Core\Models\ResultSubtype::InvalidArgumentFailure : \App\Core\Models\ResultSubtype::FileNotFoundFailure,
                $id < 1 ? 'media_file_id must be > 0.' : 'Media file not found for id=9999.',
            ], [$result->isFailure(), $result->getSubtype(), $result->getMessage()]);
        }
    }

    public function testRelatedVersionsStopAt512AndKeepTheSeed(): void
    {
        $statement = $this->db->prepare("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, deleted_at) VALUES (:id, '/lib/Same/file.mkv', 'file.mkv', 'mkv', 1, 1, '2026-01-01 00:00:00')");
        self::assertNotFalse($statement);
        for ($id = 1; $id <= 600; $id++) {
            $statement->bindValue(':id', $id, SQLITE3_INTEGER);
            $rows = $statement->execute();
            self::assertNotFalse($rows);
            $rows->finalize();
        }
        $statement->close();

        foreach ([1, 600] as $seed) {
            $result = $this->makeRepo()->fetchFileHistoryByMediaFileId($seed);
            self::assertTrue($result->isSuccess());
            $payload = $result->getValue();
            self::assertCount(512, $payload['files']);
            self::assertContains($seed, array_column($payload['files'], 'id'));
        }
    }

    /**
     * Two files at one path are versions of one file when the second took the place of the first. A
     * file renamed away from a path, or to it, is not the version beside it, as a trailer renamed to
     * a new name is not the trailer that came to its old one. Each row of `$rows` has a line of its
     * own, so only the path can join them.
     *
     * @param list<array{string, string, string, string|null, string|null}> $rows Name, content, created, deleted, and reason.
     * @param list<int> $versions The rows the history of the last one holds, by their number from 1.
     */
    #[DataProvider('filesOfOnePath')]
    public function testAFileARenameTookFromAPathOrBroughtToItIsNotTheVersionBesideIt(array $rows, array $versions): void
    {
        foreach ($rows as $index => [$name, $content, $created, $deleted, $reason]) {
            $line = 100 + $index;
            $this->db->exec("INSERT INTO media_items (id, media_title_id, kind) VALUES ($line, $line, 'extra')");
            $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, edge_hash, created_at, deleted_at, deleted_reason)
                VALUES (" . ($index + 1) . ", $line, '/lib/Film/Trailers/$name', '$name', 'mkv', 5, '$content', '$created', " . ($deleted === null ? 'NULL' : "'$deleted'") . ', ' . ($reason === null ? 'NULL' : "'$reason'") . ')');
        }

        $history = self::assertSucceeded($this->makeRepo()->fetchFileHistoryByMediaFileId(count($rows)));

        $own = array_column(array_filter($history['files'], static fn(array $file): bool => $file['line'] === FileHistoryIdentities::OWN_LINE), 'id');
        sort($own);
        self::assertSame($versions, $own);
    }

    /** @return iterable<string, array{list<array{string, string, string, string|null, string|null}>, list<int>}> */
    public static function filesOfOnePath(): iterable
    {
        $one = '2026-12-01 10:00:00';
        $two = '2026-12-02 10:00:00';
        $three = '2026-12-03 10:00:00';
        yield 'replaced at its path' => [[['a.mkv', 'A', $one, $two, 'changed'], ['a.mkv', 'B', $two, null, null]], [1, 2]];
        yield 'gone, then another at its path' => [[['a.mkv', 'A', $one, $two, 'missing'], ['a.mkv', 'B', $three, null, null]], [1, 2]];
        yield 'renamed away, then another at its path' => [[['a.mkv', 'A', $one, $two, 'renamed'], ['b.mkv', 'A', $two, null, null], ['a.mkv', 'B', $three, null, null]], [3]];
        yield 'moved away, then another at its path' => [[['a.mkv', 'A', $one, $two, 'moved'], ['a.mkv', 'B', $three, null, null]], [2]];
        yield 'gone, then another renamed to its path' => [[['a.mkv', 'A', $one, $two, 'missing'], ['b.mkv', 'B', $one, $three, 'renamed'], ['a.mkv', 'B', $three, null, null]], [3]];
        yield 'renamed away and the same file back' => [[['a.mkv', 'A', $one, $two, 'renamed'], ['a.mkv', 'A', $three, null, null]], [1, 2]];
        yield 'replaced once more after a rename to the path' => [[['a.mkv', 'A', $one, $two, 'missing'], ['b.mkv', 'B', $one, $two, 'renamed'], ['a.mkv', 'B', $two, $three, 'changed'], ['a.mkv', 'C', $three, null, null]], [3, 4]];
    }

    /** The history is sent as JSON, which holds no raw bytes, so a version's content names its hash in hex digits. */
    public function testAVersionsContentNamesItsHashInDigitsThatJsonHolds(): void
    {
        $this->db->exec("INSERT INTO media_items (id, media_title_id, kind) VALUES (900, 900, 'media')");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, edge_hash, created_at)
            VALUES (900, 900, '/lib/Show/a.mkv', 'a.mkv', 'mkv', 5, x'FF00D8', '2026-12-01 10:00:00')");

        $history = self::assertSucceeded($this->makeRepo()->fetchFileHistoryByMediaFileId(900));

        self::assertSame(['5:ff00d8'], array_column($history['files'], 'content'));
        self::assertJson((string) json_encode($history));
    }

    /** A refused source read keeps its database error and permits a later read. */
    public function testSourceReadFailureReportsDatabaseFailure(): void
    {
        $repo = $this->makeRepo();
        $this->db->setAuthorizer(static fn(int $action): int => $action === \SQLite3::READ ? \SQLite3::DENY : \SQLite3::OK);
        try {
            $result = $repo->fetchFileHistoryByMediaFileId(1);
            self::assertTrue($result->isDatabaseFailure(), $result->getMessage());
            self::assertSame(\App\Core\Models\LogLevel::Error, $result->getLogLevel());
            self::assertStringContainsString('media_files', $result->getMessage());
            self::assertStringNotContainsString('Media file not found', $result->getMessage());
        } finally {
            $this->db->setAuthorizer(null);
        }
        $missing = $this->makeRepo()->fetchFileHistoryByMediaFileId(1);
        self::assertTrue($missing->isFileNotFoundFailure());
        self::assertSame(\App\Core\Models\LogLevel::Debug, $missing->getLogLevel());
    }

    /** The repository, after the fixture's job_files rows are listed in their runs. */
    private function makeRepo(?LoggerInterface $logger = null): FileHistoryRepository
    {
        $this->listSeededJobFiles($this->db);
        $logger ??= self::createStub(LoggerInterface::class);
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);

        return new FileHistoryRepository(
            new \App\Core\Utils\SystemMonotonicClock(),
            $libraryDb,
            $logger,
            new SqliteRunnerFactory(),
            new FileHistoryIdentities($libraryDb, $logger, new SqliteRunnerFactory()),
        );
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);

        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }
}
