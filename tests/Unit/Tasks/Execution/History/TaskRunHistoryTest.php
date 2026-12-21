<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\History;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteResultSet;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileEventRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Execution\History\TaskRunHistory;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\ConvertVttToSrt;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class TaskRunHistoryTest extends TestCase
{
    use AssertsResults;

    use CreatesTemporaryDirectories;

    private string $tempDir;
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('runhist');

        $libraryDb = $this->createMainDatabase();
        $this->db = $libraryDb->getDb();

        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        self::assertSucceeded($taskDb->ensureAttached($this->db));

        // The worker names the running task by its key in TASK_ID.
        putenv('TASK_ID=test-task');

        // Durable main-DB tables normally created by SchemaMigrator.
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
        $this->db->exec("CREATE TABLE IF NOT EXISTS media_file_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            media_file_id INTEGER NOT NULL, new_media_file_id INTEGER, job_id INTEGER,
            task_key TEXT, kind TEXT NOT NULL, details_json TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $this->db->exec("CREATE TABLE IF NOT EXISTS task_processed_files (
            task_key TEXT NOT NULL, media_file_id INTEGER NOT NULL,
            status TEXT NOT NULL, job_id INTEGER,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (task_key, media_file_id)
        )");
        // Minimal media_files shape for fetchProcessedAmong()'s JOIN.
        $this->db->exec("CREATE TABLE IF NOT EXISTS media_files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            media_item_id INTEGER, library_id INTEGER,
            file_path TEXT NOT NULL, filename TEXT NOT NULL, file_extension TEXT NOT NULL,
            file_size INTEGER NOT NULL, file_mtime INTEGER NOT NULL,
            deleted_at TEXT, deleted_reason TEXT,
            created_at TEXT NOT NULL
        )");
        $this->db->exec('CREATE TABLE IF NOT EXISTS media_file_trash_entries (media_file_id INTEGER PRIMARY KEY, trashed_path TEXT NOT NULL, deleted_at TEXT)');
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
        putenv('TASK_JOB_ID');
        putenv('TASK_ID');
    }


    // add()


    public function testAddSkipsWhenNoMediaFileId(): void
    {
        $history = $this->createHistory();
        $item = $this->createTaskRunFile(mediaFileId: null);

        $result = $history->add($item, 'success');

        $this->assertTrue($result->isNoOp());
    }

    public function testAddInsertsNewRow(): void
    {
        putenv('TASK_JOB_ID=1');
        $this->insertJob(1, 'test-add-insert');
        $history = $this->createHistory();
        $item = $this->createTaskRunFile(mediaFileId: 42);

        $result = $history->add($item, 'success', null, null, true);

        $this->assertTrue($result->isSuccess());
        $this->assertGreaterThan(0, $result->getValue());

        // A change the run never listed is listed and keeps its job_files row.
        $row = $this->getJobFileByMediaFileId(42);
        $this->assertNotNull($row);
        $this->assertSame('success', $row['status'] ?? '');
        $this->assertSame([1, 2, $result->getValue()], $this->listedRow(1, 42));
    }

    /** A no-op the run never listed is listed with its state and keeps no job_files row. */
    public function testAddListsANoOpWithoutADetailRow(): void
    {
        putenv('TASK_JOB_ID=1');
        $this->insertJob(1, 'test-add-insert');

        $result = $this->createHistory()->add($this->createTaskRunFile(mediaFileId: 42), 'evaluated', null, null, false, false);

        $this->assertSame(0, $result->isSuccess() ? $result->getValue() : null);
        $this->assertNull($this->getJobFileByMediaFileId(42));
        $this->assertSame([1, 3, null], $this->listedRow(1, 42));
    }

    public function testAddUpdatesExistingSeedRow(): void
    {
        // Seed: insert a 'queued' job_files row
        $this->insertJob(10, 'test-add');
        $this->insertJobFileRow(1, 10, 100, 'queued');
        putenv('TASK_JOB_ID=10');

        $history = $this->createHistory();
        $item = $this->createTaskRunFile(mediaFileId: 100);

        $result = $history->add($item, 'success');

        $this->assertTrue($result->isSuccess());
        $this->assertSame(1, $result->getValue()); // Updated existing, returns existing ID

        $row = $this->getJobFileByMediaFileId(100);
        $this->assertSame('success', $row['status'] ?? '');
    }

    /**
     * A change is recorded on the row as its effect, both where the seed row is updated
     * and where a row is inserted, so the task monitor can tell a changed file from one
     * the task left alone. A file with no change keeps a NULL effect.
     */
    public function testAddRecordsTheEffectOfAChange(): void
    {
        $this->insertJob(11, 'test-add-effect');
        $this->insertJobFileRow(3, 11, 110, 'queued');
        putenv('TASK_JOB_ID=11');
        $history = $this->createHistory();

        $this->assertTrue($history->add($this->createTaskRunFile(mediaFileId: 110), 'evaluated', null, null, true)->isSuccess());
        $this->assertTrue($history->add($this->createTaskRunFile(mediaFileId: 111), 'evaluated', null, null, true)->isSuccess());
        $this->assertTrue($history->add($this->createTaskRunFile(mediaFileId: 112), 'evaluated')->isSuccess());

        $this->assertSame('changed', $this->getJobFileByMediaFileId(110)['effect'] ?? null);
        $this->assertSame('changed', $this->getJobFileByMediaFileId(111)['effect'] ?? null);
        $this->assertNull($this->getJobFileByMediaFileId(112), 'An unchanged file keeps no job_files row.');
        $this->assertSame([3, 3, null], $this->listedRow(11, 112));
    }

    /**
     * The file's report is stored with its row on the immediate path and on the batched
     * one, so a skip's reason and a change's summary both reach the task monitor.
     */
    public function testTheReportIsStoredOnBothWritePaths(): void
    {
        $this->insertJob(12, 'test-add-report');
        $this->insertJobFileRow(4, 12, 120, 'queued');
        $this->insertJobFileRow(5, 12, 121, 'queued');
        putenv('TASK_JOB_ID=12');
        $history = $this->createHistory();

        $this->assertTrue($history->add($this->createTaskRunFile(mediaFileId: 120), 'evaluated', null, null, true, null, '{"v":1,"summary":"Removed 2 subtitle tracks","details":[]}')->isSuccess());
        $this->assertTrue($history->addResolvedBatch([
            ['mediaFileId' => 121, 'status' => 'skipped', 'writeHistory' => false, 'report' => '{"v":1,"summary":"Already processed by this task","details":[]}'],
        ])->isSuccess());

        $this->assertSame(
            '{"v":1,"summary":"Removed 2 subtitle tracks","details":[]}',
            $this->db->querySingle('SELECT report_json FROM "runtime"."job_files" WHERE media_file_id = 120'),
        );
        // A skip's one sentence is the file's reason, so its kept row drops the report.
        $this->assertSame(
            'Already processed by this task',
            $this->db->querySingle('SELECT r.summary FROM "runtime"."job_listed_files" l
                JOIN "runtime"."job_file_reasons" r ON r.job_id = l.job_id AND r.reason_id = l.reason_id WHERE l.media_file_id = 121'),
        );
        $this->assertNull($this->db->querySingle('SELECT report_json FROM "runtime"."job_files" WHERE media_file_id = 121'));
        $this->assertNotNull($this->db->querySingle('SELECT resolved_at FROM "runtime"."job_files" WHERE media_file_id = 121'));
    }

    public function testAddWithNewMediaFileId(): void
    {
        putenv('TASK_JOB_ID=2');
        $this->insertJob(2, 'test-add-new');
        $history = $this->createHistory();
        $item = $this->createTaskRunFileWithItemData(mediaFileId: 50, itemData: []);
        $result = $history->add($item, 'completed', 99);

        $this->assertTrue($result->isSuccess());
        $row = $this->getJobFileByMediaFileId(50);
        $this->assertNotNull($row);
        $this->assertSame(99, (int) $row['new_media_file_id']);

        // A file replacement is a change -> durable media_file_events row.
        $event = $this->fetchOne('SELECT new_media_file_id FROM media_file_events WHERE media_file_id = 50');
        $this->assertNotNull($event);
        $this->assertSame(99, Cast::toInt($event['new_media_file_id']));
    }

    /**
     * A task that says its output is processed marks the file it made as well as the file it
     * took, so Skip Processed Files passes over the output on the task's next run. Another
     * task marks the file it took alone, and a later run takes its output again.
     */
    public function testAddMarksTheOutputProcessedOnlyWhenTheTaskAsksForIt(): void
    {
        putenv('TASK_JOB_ID=2');
        $this->insertJob(2, 'test-add-output');
        $history = $this->createHistory(taskKey: 'output-task');

        self::assertTrue($history->add($this->createTaskRunFileWithItemData(mediaFileId: 60, itemData: []), 'evaluated', 61, isChange: true)->isSuccess());
        self::assertSame([60 => true], $this->processedAmong($history, [60, 61]));

        $result = $history->add($this->createTaskRunFileWithItemData(mediaFileId: 70, itemData: []), 'evaluated', 71, isChange: true, outputIsProcessed: true);

        self::assertTrue($result->isSuccess());
        self::assertSame([60 => true, 70 => true, 71 => true], $this->processedAmong($history, [60, 61, 70, 71]));
    }

    /** A file that only failed, or that the task left as it was, marks no output. */
    public function testAddMarksNoOutputForAFileThatDidNotChange(): void
    {
        putenv('TASK_JOB_ID=2');
        $this->insertJob(2, 'test-add-output-none');
        $history = $this->createHistory(taskKey: 'output-task');

        self::assertTrue($history->add($this->createTaskRunFileWithItemData(mediaFileId: 80, itemData: []), 'failed', 81, outputIsProcessed: true)->isSuccess());
        self::assertTrue($history->add($this->createTaskRunFileWithItemData(mediaFileId: 82, itemData: []), 'evaluated', null, isChange: true, outputIsProcessed: true)->isSuccess());

        self::assertSame([82 => true], $this->processedAmong($history, [80, 81, 82, 83]));
    }

    /**
     * Which of these library files the output task processed, asked one file at a time.
     *
     * @param list<int> $ids
     * @return array<int, true>
     */
    private function processedAmong(TaskRunHistory $history, array $ids): array
    {
        $set = [];
        foreach ($ids as $id) {
            if ($history->wasProcessedBefore($id, 'output-task')->getValue() === true) {
                $set[$id] = true;
            }
        }

        return $set;
    }

    public function testAddRecordsEventForInPlaceChange(): void
    {
        // status 'success' without a new file id = in-place mutation (e.g. clean-subtitle-files).
        putenv('TASK_JOB_ID=4');
        $this->insertJob(4, TaskKeys::of(CleanSubtitleFiles::class));
        $history = $this->createHistory(taskKey: TaskKeys::of(CleanSubtitleFiles::class));

        $result = $history->add($this->createTaskRunFile(mediaFileId: 60), 'success');

        $this->assertTrue($result->isSuccess());
        $event = $this->fetchOne('SELECT kind, task_key FROM media_file_events WHERE media_file_id = 60');
        $this->assertNotNull($event);
        $this->assertSame('success', $event['kind']);
        $this->assertSame(TaskKeys::of(CleanSubtitleFiles::class), $event['task_key']);
    }

    /** A written sidecar's event keeps the path the run wrote, which the task monitor opens it by, and one without a path stores none. */
    public function testAWrittenSidecarKeepsItsPath(): void
    {
        putenv('TASK_JOB_ID=7');
        $this->insertJob(7, 'write-nfo');
        $history = $this->createHistory(taskKey: 'write-nfo');

        $history->recordMetadataChanges(63, [
            \App\Tasks\Batch\Results\MetadataChangeFact::sidecarWritten('tvshow.nfo', '/tv/A/tvshow.nfo'),
            \App\Tasks\Batch\Results\MetadataChangeFact::sidecarWritten('mediainfo'),
        ]);

        $events = $this->db->query('SELECT kind, job_id, details_json FROM media_file_events WHERE media_file_id = 63 ORDER BY id');
        self::assertNotFalse($events);
        $rows = [];
        while (is_array($row = $events->fetchArray(SQLITE3_ASSOC))) {
            $rows[] = $row;
        }
        self::assertSame([
            ['kind' => 'sidecar_written', 'job_id' => 7, 'details_json' => '{"detail":"tvshow.nfo","path":"/tv/A/tvshow.nfo"}'],
            ['kind' => 'sidecar_written', 'job_id' => 7, 'details_json' => '{"detail":"mediainfo"}'],
        ], $rows);
    }

    /** A written sidecar's event keeps the time and size the task read from the file right after it wrote it. */
    public function testAWrittenSidecarKeepsTheTimeAndSizeOfTheFile(): void
    {
        putenv('TASK_JOB_ID=7');
        $this->insertJob(7, 'write-nfo');
        $history = $this->createHistory(taskKey: 'write-nfo');
        $dir = $this->createTemporaryDirectory('written-stamp');
        file_put_contents($dir . '/tvshow.nfo', "<tvshow/>\n");
        touch($dir . '/tvshow.nfo', 1764500000);

        $history->recordMetadataChanges(64, [\App\Tasks\Batch\Results\MetadataChangeFact::sidecarWritten('tvshow.nfo', $dir . '/tvshow.nfo')]);

        $event = $this->fetchOne('SELECT details_json FROM media_file_events WHERE media_file_id = 64');
        self::assertNotNull($event);
        self::assertSame(
            ['detail' => 'tvshow.nfo', 'path' => $dir . '/tvshow.nfo', 'written' => ['mtime' => 1764500000, 'size' => 10]],
            json_decode(is_string($event['details_json']) ? $event['details_json'] : '', true),
        );
    }

    public function testDurableTaskKeyComesFromTheEnvironmentOfEachJob(): void
    {
        // The detached worker runs many tasks in one process and names each job's task by
        // its key in TASK_ID. The durable last-run and event rows record that key.
        putenv('TASK_JOB_ID=6');
        putenv('TASK_ID=' . TaskKeys::of(ConvertVttToSrt::class));
        $this->insertJob(6, TaskKeys::of(ConvertVttToSrt::class));
        $history = $this->createHistory();

        $result = $history->add($this->createTaskRunFile(mediaFileId: 62), 'success');
        $this->assertTrue($result->isSuccess());

        $lastRun = $this->fetchOne('SELECT task_key FROM task_processed_files WHERE media_file_id = 62');
        $this->assertNotNull($lastRun);
        $this->assertSame(TaskKeys::of(ConvertVttToSrt::class), $lastRun['task_key']);

        $event = $this->fetchOne('SELECT task_key FROM media_file_events WHERE media_file_id = 62');
        $this->assertNotNull($event);
        $this->assertSame(TaskKeys::of(ConvertVttToSrt::class), $event['task_key']);
    }

    public function testAddDoesNotRecordEventForNoOpDisposition(): void
    {
        // 'completed' with no new file = nothing changed -> no event row.
        putenv('TASK_JOB_ID=5');
        $this->insertJob(5, 'noop-task');
        $history = $this->createHistory(taskKey: 'noop-task');

        $result = $history->add($this->createTaskRunFile(mediaFileId: 61), 'completed');

        $this->assertTrue($result->isSuccess());
        $this->assertNull($this->fetchOne('SELECT id FROM media_file_events WHERE media_file_id = 61'));

        // ...but the last-run memory is still updated.
        $lastRun = $this->fetchOne("SELECT status FROM task_processed_files WHERE task_key = 'noop-task' AND media_file_id = 61");
        $this->assertNotNull($lastRun);
        $this->assertSame('completed', $lastRun['status']);
    }


    // exists()


    public function testExistsReturnsTrueWhenRowFound(): void
    {
        $this->insertJob(20, 'test-exists');
        $this->insertJobFileRow(2, 20, 200, 'success');

        $history = $this->createHistory(taskKey: 'test-exists');
        $item = $this->createTaskRunFile(mediaFileId: 200);

        $result = $history->exists($item);
        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }

    public function testExistsReturnsFalseWhenNoRow(): void
    {
        $history = $this->createHistory(taskKey: 'no-match');
        $item = $this->createTaskRunFile(mediaFileId: 999);

        $result = $history->exists($item);
        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    public function testExistsReturnsFalseWhenNoMediaFileId(): void
    {
        $history = $this->createHistory();
        $item = $this->createTaskRunFile(mediaFileId: null);

        $result = $history->exists($item);
        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }


    // wasProcessedBefore()


    public function testWasProcessedBeforeReturnsTrueWhenProcessed(): void
    {
        // wasProcessedBefore reads the durable task_processed_files table, which
        // add() maintains. Populate it through the real write path.
        putenv('TASK_JOB_ID=30');
        $this->insertJob(30, 'convert-task', 'completed', true);
        $history = $this->createHistory(taskKey: 'convert-task');
        $addResult = $history->add($this->createTaskRunFile(mediaFileId: 300), 'success');
        $this->assertTrue($addResult->isSuccess());

        $result = $history->wasProcessedBefore(300, 'convert-task');
        $this->assertTrue($result->isSuccess() && $result->getValue());
    }

    public function testWasProcessedBeforeReturnsFalseWhenNoMatch(): void
    {
        $history = $this->createHistory();

        $result = $history->wasProcessedBefore(999, 'no-task');
        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    public function testWasProcessedBeforeReturnsFalseForFailedResolution(): void
    {
        // A 'failed' resolution must not count as processed. The user likely wants
        // a retry.
        putenv('TASK_JOB_ID=31');
        $this->insertJob(31, 'convert-task', 'completed', true);
        $history = $this->createHistory(taskKey: 'convert-task');
        $addResult = $history->add($this->createTaskRunFile(mediaFileId: 301), 'failed');
        $this->assertTrue($addResult->isSuccess());

        $result = $history->wasProcessedBefore(301, 'convert-task');
        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    public function testWasProcessedBeforeReturnsTrueForEvaluatedResolution(): void
    {
        // An 'evaluated' resolution (task logic ran and returned) counts as processed.
        putenv('TASK_JOB_ID=32');
        $this->insertJob(32, 'convert-task', 'completed', true);
        $history = $this->createHistory(taskKey: 'convert-task');
        $addResult = $history->add($this->createTaskRunFile(mediaFileId: 302), 'evaluated');
        $this->assertTrue($addResult->isSuccess());

        $result = $history->wasProcessedBefore(302, 'convert-task');
        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }


    // fetchProcessedAmong(). Skip Processed for a chunk of the run's own files


    public function testFetchProcessedAmongMatchesWasProcessedBeforePredicate(): void
    {
        // Seed every disposition for the task plus a foreign task's row: a path is processed
        // exactly when per-file wasProcessedBefore() answers true for its file. Resolved rows of
        // THIS task, leaving out 'queued', 'failed', and 'rejected'. A rejection is skipped by
        // its own check, which says why.
        $this->seedLiveFiles([601 => '/lib/a.mkv', 602 => '/lib/b.mkv', 603 => '/lib/c.mkv', 604 => '/lib/d.mkv', 605 => '/lib/e.mkv', 606 => '/lib/f.mkv']);
        $seed = "INSERT INTO task_processed_files (task_key, media_file_id, status) VALUES
            ('set-task', 601, 'success'),
            ('set-task', 602, 'evaluated'),
            ('set-task', 603, 'failed'),
            ('set-task', 604, 'queued'),
            ('set-task', 606, 'rejected'),
            ('other-task', 605, 'success')";
        $this->assertTrue($this->db->exec($seed));

        $history = $this->createHistory(taskKey: 'set-task');
        $result = $history->fetchProcessedAmong('set-task', ['/lib/a.mkv', '/lib/b.mkv', '/lib/c.mkv', '/lib/d.mkv', '/lib/e.mkv', '/lib/f.mkv']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame([
            '/lib/a.mkv' => [601, true], '/lib/b.mkv' => [602, true], '/lib/c.mkv' => [603, false],
            '/lib/d.mkv' => [604, false], '/lib/e.mkv' => [605, false], '/lib/f.mkv' => [606, false],
        ], $result->getValue());
        $this->assertFalse($history->wasProcessedBefore(606, 'set-task')->getValue());
    }

    /**
     * A run reads the processed memory of the files it names alone, so a file the task processed
     * in another library, or elsewhere in this one, is never read, which is what keeps a second
     * run over a large library inside the worker's memory.
     */
    public function testFetchProcessedAmongReadsOnlyTheNamedFiles(): void
    {
        $this->seedLiveFiles([701 => '/lib/one/a.mkv', 702 => '/lib/one/b.mkv', 703 => '/other/c.mkv']);
        $this->assertTrue($this->db->exec("INSERT INTO task_processed_files (task_key, media_file_id, status) VALUES
            ('only-task', 701, 'success'), ('only-task', 702, 'success'), ('only-task', 703, 'success')"));

        $result = $this->createHistory(taskKey: 'only-task')->fetchProcessedAmong('only-task', ['/lib/one/b.mkv', '/lib/one/gone.mkv']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(['/lib/one/b.mkv' => [702, true]], $result->getValue());
    }

    /**
     * A path is answered by its CURRENT live file: a soft-deleted file, and a processed id with no
     * media_files row at all, give no answer, and a renamed file is found at its new path only.
     * Those cases fall through to the id-keyed backstop, or a fresh evaluation.
     */
    public function testFetchProcessedAmongKeysOnCurrentLivePaths(): void
    {
        $now = '2026-07-23 10:00:00';
        $seedFiles = "INSERT INTO media_files
                (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at)
            VALUES
                (601, NULL, '/lib/a.mkv', 'a.mkv', 'mkv', 1, 1, '{$now}', NULL),
                (602, NULL, '/lib/b.mkv', 'b.mkv', 'mkv', 1, 1, '{$now}', '{$now}')";
        $this->assertTrue($this->db->exec($seedFiles));
        $this->assertTrue($this->db->exec("INSERT INTO task_processed_files (task_key, media_file_id, status) VALUES
            ('path-task', 601, 'evaluated'), ('path-task', 602, 'success'), ('path-task', 699, 'evaluated')"));

        $result = $this->createHistory(taskKey: 'path-task')->fetchProcessedAmong('path-task', ['/lib/a.mkv', '/lib/b.mkv', '/lib/z.mkv']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(['/lib/a.mkv' => [601, true]], $result->getValue());
    }

    /** More paths than one statement binds are read in several statements and answered together. */
    public function testFetchProcessedAmongReadsALongListInSeveralStatements(): void
    {
        $files = [];
        for ($id = 1; $id <= 1201; $id++) {
            $files[$id] = sprintf('/lib/many/%04d.mkv', $id);
        }
        $this->seedLiveFiles($files);
        $this->assertTrue($this->db->exec("INSERT INTO task_processed_files (task_key, media_file_id, status) VALUES ('many-task', 1, 'success'), ('many-task', 1201, 'success')"));

        $result = $this->createHistory(taskKey: 'many-task')->fetchProcessedAmong('many-task', array_values($files));

        $this->assertTrue($result->isSuccess());
        $this->assertCount(1201, $result->getValue());
        $this->assertSame([1, true], $result->getValue()['/lib/many/0001.mkv']);
        $this->assertSame([600, false], $result->getValue()['/lib/many/0600.mkv']);
        $this->assertSame([1201, true], $result->getValue()['/lib/many/1201.mkv']);
    }

    /** @param array<int, string> $paths each live file's path by its library ID */
    private function seedLiveFiles(array $paths): void
    {
        foreach ($paths as $id => $path) {
            $this->assertTrue($this->db->exec(sprintf(
                "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (%d, NULL, '%s', '%s', 'mkv', 1, 1, '2026-07-23 10:00:00')",
                $id,
                $path,
                basename($path),
            )));
        }
    }


    // getHistory()


    public function testGetHistoryReturnsRowWhenFound(): void
    {
        $this->insertJob(50, 'history-task');
        $this->insertJobFileRow(6, 50, 500, 'success');

        $history = $this->createHistory();
        $item = $this->createTaskRunFile(mediaFileId: 500);

        $result = $history->getHistory($item);
        $this->assertTrue($result->isSuccess());
        $row = $result->getValue();
        $this->assertNotEmpty($row);
        $this->assertSame([50, 1, 6], [$row['job_id'], $row['seq'], $row['job_file_id']]);
    }

    public function testGetHistoryReturnsEmptyWhenNoMediaFileId(): void
    {
        $history = $this->createHistory();
        $item = $this->createTaskRunFile(mediaFileId: null);

        $result = $history->getHistory($item);
        $this->assertTrue($result->isSuccess());
        $this->assertSame([], $result->getValue());
    }


    // update()


    public function testUpdateSetsStatus(): void
    {
        $this->insertJob(60, 'update-task');
        $this->insertJobFileRow(7, 60, 600, 'queued');

        $history = $this->createHistory();
        $item = $this->createTaskRunFile(mediaFileId: 600);

        $result = $history->update($item, ['status' => 'completed']);
        $this->assertTrue($result->isSuccess());

        $row = $this->getJobFileByMediaFileId(600);
        $this->assertSame('completed', $row['status'] ?? '');
    }

    public function testUpdateNoOpWhenNoHistory(): void
    {
        $history = $this->createHistory();
        $item = $this->createTaskRunFile(mediaFileId: 999);

        $result = $history->update($item, ['status' => 'done']);
        $this->assertTrue($result->isNoOp());
    }


    // delete()


    public function testDeleteRemovesRows(): void
    {
        $this->insertJob(70, 'delete-task');
        $this->insertJobFileRow(8, 70, 700, 'success');

        $history = $this->createHistory(taskKey: 'delete-task');
        $item = $this->createTaskRunFile(mediaFileId: 700);

        $result = $history->delete($item);
        $this->assertTrue($result->isSuccess());

        $this->assertNull($this->getJobFileByMediaFileId(700));
    }

    public function testDeleteNoOpWhenNoMediaFileId(): void
    {
        $history = $this->createHistory();
        $item = $this->createTaskRunFile(mediaFileId: null);

        $result = $history->delete($item);
        $this->assertTrue($result->isNoOp());
    }


    // Characterization: conversion file-replacement behavior


    /**
 * When a conversion task replaces a file, add() must update the seed
 * 'queued' row in place (same id) and set new_media_file_id. It must
 * NOT insert a duplicate row.
 */
    public function testAddUpdatesSeedRowWithNewMediaFileIdAndDoesNotInsertDuplicate(): void
    {
        // Seed: a 'queued' row for media_file_id=100, job_id=10
        $this->insertJob(10, 'convert-task');
        $this->insertJobFileRow(1, 10, 100, 'queued');
        putenv('TASK_JOB_ID=10');

        $history = $this->createHistory();

        // Simulate a conversion: input=100, output=200
        $item = $this->createTaskRunFileWithItemData(mediaFileId: 200, itemData: []);

        $result = $history->add($item, 'success', 200, 100);

        // The seed row should be updated, not replaced by a new INSERT.
        $this->assertTrue($result->isSuccess());
        $this->assertSame(1, $result->getValue(), 'Returned id should match the existing seed row id');

        // Verify the row was updated in place.
        $row = $this->getJobFileByMediaFileId(100);
        $this->assertNotNull($row, 'Seed row must still exist');
        $this->assertSame(1, (int) $row['id'], 'Row id must be unchanged');
        $this->assertSame('success', $row['status']);
        $this->assertSame(200, (int) $row['new_media_file_id'], 'new_media_file_id must be 200');

        // Verify no duplicate was inserted. Exactly one row for media_file_id=100.
        $count = $this->countJobFilesByMediaFileId(100);
        $this->assertSame(1, $count, 'Must not insert a duplicate row');
    }

    /**
 * Without a seed row, a conversion still INSERTs a new row with both
 * the input media_file_id and the output new_media_file_id populated.
 */
    public function testAddInsertsNewRowWithNewMediaFileIdWhenNoSeedRowExists(): void
    {
        putenv('TASK_JOB_ID=3');
        $this->insertJob(3, 'convert-no-seed');

        $history = $this->createHistory();

        $item = $this->createTaskRunFileWithItemData(mediaFileId: 50, itemData: []);

        $result = $history->add($item, 'completed', 77);

        $this->assertTrue($result->isSuccess());
        $this->assertGreaterThan(0, $result->getValue());

        $row = $this->getJobFileByMediaFileId(50);
        $this->assertNotNull($row);
        $this->assertSame('completed', $row['status']);
        $this->assertSame(77, (int) $row['new_media_file_id']);

        // Must still be exactly one row.
        $count = $this->countJobFilesByMediaFileId(50);
        $this->assertSame(1, $count);
    }

    // Note: optimize() cross-references media_files table from the main schema.
    // Not tested here as it requires a fully migrated main database.


    // addResolvedBatch(). The deferred-resolution batched path


    public function testAddResolvedBatchEmptyIsNoOp(): void
    {
        $history = $this->createHistory();

        $result = $history->addResolvedBatch([]);

        $this->assertTrue($result->isSuccess());
        $this->assertSame([], $result->getValue());
    }

    public function testAddResolvedBatchWriteHistoryUpdatesSeedRowAndProcessedMemory(): void
    {
        putenv('TASK_JOB_ID=80');
        $this->insertJob(80, 'batch-task');
        $this->insertJobFileRow(801, 80, 800, 'queued');
        $history = $this->createHistory(taskKey: 'batch-task');

        $result = $history->addResolvedBatch([
            ['mediaFileId' => 800, 'status' => 'evaluated', 'writeHistory' => true],
        ]);

        $this->assertTrue($result->isSuccess());
        // The seed row is updated in place. Its id comes back for the entry.
        $this->assertSame(801, $result->getValue()[0]);

        $row = $this->getJobFileByMediaFileId(800);
        $this->assertSame('evaluated', $row['status'] ?? '');
        $this->assertSame(1, $this->countJobFilesByMediaFileId(800), 'must not insert a duplicate');

        // Durable --skip-processed memory is written for a history entry.
        $processed = $this->fetchOne("SELECT status FROM task_processed_files WHERE task_key = 'batch-task' AND media_file_id = 800");
        $this->assertNotNull($processed);
        $this->assertSame('evaluated', $processed['status']);

        // A no-op resolution never writes a durable change event.
        $this->assertNull($this->fetchOne('SELECT id FROM media_file_events WHERE media_file_id = 800'));
    }

    public function testAddResolvedBatchWriteHistoryInsertsWhenNoSeedRow(): void
    {
        putenv('TASK_JOB_ID=81');
        $this->insertJob(81, 'batch-task');
        $history = $this->createHistory(taskKey: 'batch-task');

        $result = $history->addResolvedBatch([
            ['mediaFileId' => 810, 'status' => 'evaluated', 'writeHistory' => true],
        ]);

        $this->assertTrue($result->isSuccess());
        // A no-op keeps no job_files row, and the run lists it at its end.
        $this->assertSame(0, $result->getValue()[0]);
        $this->assertNull($this->getJobFileByMediaFileId(810));
        $this->assertSame([1, 3, null], $this->listedRow(81, 810));
        $this->assertNotNull($this->fetchOne("SELECT status FROM task_processed_files WHERE task_key = 'batch-task' AND media_file_id = 810"));
    }

    public function testAddResolvedBatchStatusOnlyUpdatesJobFilesWithoutProcessedMemory(): void
    {
        putenv('TASK_JOB_ID=82');
        $this->insertJob(82, 'batch-task');
        $this->insertJobFileRow(821, 82, 820, 'queued');
        $history = $this->createHistory(taskKey: 'batch-task');

        $result = $history->addResolvedBatch([
            ['mediaFileId' => 820, 'status' => 'skipped', 'writeHistory' => false],
        ]);

        $this->assertTrue($result->isSuccess());
        // A status-only entry still resolves the file, and names its kept row.
        $this->assertSame(821, $result->getValue()[0]);

        // job_files.status still converges…
        $row = $this->getJobFileByMediaFileId(820);
        $this->assertSame('skipped', $row['status'] ?? '');

        // …but a skip is never written to the durable --skip-processed memory.
        $this->assertNull($this->fetchOne('SELECT status FROM task_processed_files WHERE media_file_id = 820'));
    }

    public function testAddResolvedBatchPersistsTrueAndFalseMatchEffects(): void
    {
        putenv('TASK_JOB_ID=84');
        $this->insertJob(84, 'batch-task');
        $this->insertJobFileRow(841, 84, 8410, 'queued');
        $this->insertJobFileRow(842, 84, 8420, 'queued');
        $history = $this->createHistory(taskKey: 'batch-task');

        $result = $history->addResolvedBatch([
            ['mediaFileId' => 8410, 'status' => 'evaluated', 'writeHistory' => false, 'matched' => true],
            ['mediaFileId' => 8420, 'status' => 'evaluated', 'writeHistory' => false, 'matched' => false],
        ]);

        self::assertTrue($result->isSuccess());
        $matching = $this->getJobFileByMediaFileId(8410);
        $nonMatching = $this->getJobFileByMediaFileId(8420);
        self::assertNotNull($matching);
        self::assertNotNull($nonMatching);
        self::assertSame(1, $matching['matched']);
        self::assertSame(0, $nonMatching['matched']);
    }

    public function testAddResolvedBatchMixedEntriesInOneCall(): void
    {
        putenv('TASK_JOB_ID=83');
        $this->insertJob(83, 'batch-task');
        $this->insertJobFileRow(831, 83, 830, 'queued'); // history entry seed
        $this->insertJobFileRow(832, 83, 840, 'queued'); // status-only seed
        $history = $this->createHistory(taskKey: 'batch-task');

        $result = $history->addResolvedBatch([
            ['mediaFileId' => 830, 'status' => 'evaluated', 'writeHistory' => true],
            ['mediaFileId' => 840, 'status' => 'skipped', 'writeHistory' => false],
        ]);

        $this->assertTrue($result->isSuccess());
        $ids = $result->getValue();
        $this->assertSame([831, 832], $ids);

        $this->assertSame('evaluated', $this->getJobFileByMediaFileId(830)['status'] ?? '');
        $this->assertSame('skipped', $this->getJobFileByMediaFileId(840)['status'] ?? '');
        // Only the history entry left --skip-processed memory.
        $this->assertNotNull($this->fetchOne('SELECT status FROM task_processed_files WHERE media_file_id = 830'));
        $this->assertNull($this->fetchOne('SELECT status FROM task_processed_files WHERE media_file_id = 840'));
    }


    // Helpers


    /** A history whose running task is `$taskKey`, as the worker names it in TASK_ID. */
    private function createHistory(?string $taskKey = null): TaskRunHistory
    {
        if ($taskKey !== null) {
            putenv('TASK_ID=' . $taskKey);
        }
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);

        $eventRepository = new MediaFileEventRepository(
            $libraryDb,
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
        );

        return new TaskRunHistory(
            self::createStub(LoggerInterface::class),
            $libraryDb,
            new SqliteRunnerFactory(),
            $eventRepository,
            self::createStub(ResultHandler::class),
            new \App\Tasks\Execution\History\JobListedFileRepository($libraryDb, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class)),
            \Tests\Support\TrashRecordRepositoryFactory::trashCopies($libraryDb, \Tests\Support\TrashLocationsFactory::forConfig(self::createStub(\App\Config\Config::class)), self::createStub(LoggerInterface::class)),
            \Tests\Support\TrashRecordRepositoryFactory::trackReverts($libraryDb, self::createStub(LoggerInterface::class)),
        );
    }

    private function createTaskRunFile(?int $mediaFileId): TaskRunFile
    {
        $item = self::createStub(TaskRunFile::class);
        $item->method('getMediaFileId')->willReturn($mediaFileId);
        $item->method('getRealPath')->willReturn('/test/file.mkv');
        $item->method('getItemDataValue')->willReturn(null);

        return $item;
    }

    /**
 * @param array<string, mixed> $itemData
 */
    private function createTaskRunFileWithItemData(?int $mediaFileId, array $itemData): TaskRunFile
    {
        $item = self::createStub(TaskRunFile::class);
        $item->method('getMediaFileId')->willReturn($mediaFileId);
        $item->method('getRealPath')->willReturn('/test/file.mkv');
        $item->method('getItemDataValue')
            ->willReturnCallback(fn(string $key) => $itemData[$key] ?? null);

        return $item;
    }

    private function insertJob(int $id, string $taskKey, string $status = 'completed', bool $setFinishedAt = true): void
    {
        $finishedAt = $setFinishedAt ? gmdate('Y-m-d H:i:s') : null;

        $stmt = $this->db->prepare(
            'INSERT INTO "jobs" (id, task_key, status, trigger_source, finished_at, created_at)
             VALUES (:id, :task_key, :status, :trigger, :finished_at, :created_at)',
        );
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':task_key', $taskKey, SQLITE3_TEXT);
        $stmt->bindValue(':status', $status, SQLITE3_TEXT);
        $stmt->bindValue(':trigger', 'test', SQLITE3_TEXT);
        $stmt->bindValue(':finished_at', $finishedAt, $finishedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':created_at', gmdate('Y-m-d H:i:s'), SQLITE3_TEXT);
        $stmt->execute();
    }

    /** Lists a file in a run with a job_files row of id `$id` holding `$status`. */
    private function insertJobFileRow(int $id, int $jobId, int $mediaFileId, string $status): void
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
        // The run lists the file and links the job_files row, as a file with detail to keep is.
        $listed = $this->db->prepare(
            'INSERT INTO "runtime"."job_listed_files" (job_id, seq, media_file_id, job_file_id)
             VALUES (:job_id, (SELECT COALESCE(MAX(seq), 0) + 1 FROM "runtime"."job_listed_files" WHERE job_id = :job_id), :media_file_id, :id)',
        );
        /** @var SqliteStatement $listed */
        $listed->bindValue(':id', $id, SQLITE3_INTEGER);
        $listed->bindValue(':job_id', $jobId, SQLITE3_INTEGER);
        $listed->bindValue(':media_file_id', $mediaFileId, SQLITE3_INTEGER);
        $listed->execute();
    }

    /**
 * @return array{id: int, status: string, matched: int|null, effect: string|null, new_media_file_id: int|null}|null
 */
    private function getJobFileByMediaFileId(int $mediaFileId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, status, matched, effect, new_media_file_id FROM "runtime"."job_files"
             WHERE media_file_id = :id ORDER BY id DESC LIMIT 1',
        );
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':id', $mediaFileId, SQLITE3_INTEGER);
        /** @var SqliteResultSet $result */
        $result = $stmt->execute();
        /** @var array{id: int, status: string, matched: int|null, effect: string|null, new_media_file_id: int|null}|false $row */
        $row = $result->fetchArray(SQLITE3_ASSOC);

        return $row !== false ? $row : null;
    }

    /** @return array<string, mixed>|null */
    private function fetchOne(string $sql): ?array
    {
        $result = $this->db->query($sql);
        $this->assertNotFalse($result, 'Query failed: ' . $sql . ' - ' . $this->db->lastErrorMsg());
        $row = $result->fetchArray(SQLITE3_ASSOC);
        $result->finalize();
        return $row === false ? null : $row;
    }

    /**
     * A file's list position, state and job_files row id in a run.
     *
     * @return array{0: int, 1: int, 2: int|null}|null
     */
    private function listedRow(int $jobId, int $mediaFileId): ?array
    {
        $stmt = $this->db->prepare('SELECT seq, state, job_file_id FROM "runtime"."job_listed_files" WHERE job_id = :job_id AND media_file_id = :media_file_id');
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':job_id', $jobId, SQLITE3_INTEGER);
        $stmt->bindValue(':media_file_id', $mediaFileId, SQLITE3_INTEGER);
        /** @var SqliteResultSet $result */
        $result = $stmt->execute();
        /** @var array{0: int, 1: int, 2: int|null}|false $row */
        $row = $result->fetchArray(SQLITE3_NUM);

        return $row !== false ? $row : null;
    }

    private function countJobFilesByMediaFileId(int $mediaFileId): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM "runtime"."job_files" WHERE media_file_id = :id',
        );
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':id', $mediaFileId, SQLITE3_INTEGER);
        /** @var SqliteResultSet $result */
        $result = $stmt->execute();
        /** @var array{0: int}|false $row */
        $row = $result->fetchArray(SQLITE3_NUM);

        return $row !== false ? Cast::toInt($row[0]) : 0;
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }

    /** A change event keeps the report's sentence, so file history can name the change after the run is pruned. */
    public function testAChangeEventCarriesTheReportSummary(): void
    {
        putenv('TASK_JOB_ID=13');
        $this->insertJob(13, 'test-change-summary');
        $item = $this->createTaskRunFileWithItemData(mediaFileId: 130, itemData: ['__trash_files' => [['filename' => 'a.srt']]]);

        $result = $this->createHistory()->add($item, 'evaluated', null, null, true, null, '{"v":1,"summary":"Removed 2 subtitle tracks","details":[{"kind":"output","text":"kept"}]}');

        self::assertTrue($result->isSuccess());
        self::assertSame(
            '{"trash_files":[{"filename":"a.srt"}],"summary":"Removed 2 subtitle tracks"}',
            $this->db->querySingle('SELECT details_json FROM media_file_events WHERE media_file_id = 130'),
        );
        self::assertNull(
            $this->createHistory()->add($this->createTaskRunFile(mediaFileId: 131), 'evaluated', null, null, false, null, '{"v":1,"summary":"No change","details":[]}')->isSuccess()
                ? $this->db->querySingle('SELECT details_json FROM media_file_events WHERE media_file_id = 131')
                : 'failed',
            'A file the run left alone records no change event.',
        );
    }


    /**
     * A change the task made to the file's records, such as a recorded checksum, is the run's
     * change, so its row carries the run's sentence and trash copies and the run writes no row of
     * its own beside it, which File History listed as a second line of the same run.
     */
    public function testAMetadataChangeIsTheRunsOnlyEventAndCarriesItsSentence(): void
    {
        putenv('TASK_JOB_ID=14');
        $this->insertJob(14, 'record-checksums');
        $item = $this->createTaskRunFileWithItemData(mediaFileId: 140, itemData: ['__trash_files' => [['filename' => 'a.srt']]]);

        $result = $this->createHistory()->add($item, 'evaluated', null, null, true, null, '{"v":1,"summary":"Recorded the checksum","details":[]}', false, [
            \App\Tasks\Batch\Results\MetadataChangeFact::checksumRecorded('xxh128', 'ab12'),
            \App\Tasks\Batch\Results\MetadataChangeFact::sidecarWritten('mediainfo'),
        ]);

        self::assertTrue($result->isSuccess());
        self::assertSame([
            ['kind' => 'checksum_recorded', 'job_id' => 14, 'details_json' => '{"detail":"xxh128 ab12","summary":"Recorded the checksum","trash_files":[{"filename":"a.srt"}]}'],
            ['kind' => 'sidecar_written', 'job_id' => 14, 'details_json' => '{"detail":"mediainfo","summary":"Recorded the checksum"}'],
        ], $this->eventsOf(140));
    }

    /**
     * A run that made a new file keeps its own row beside its metadata changes, because that row is
     * the step from the old file to the new one that File History and a checksum walk back along.
     */
    public function testARunThatMadeANewFileKeepsItsOwnRowBesideItsMetadataChanges(): void
    {
        putenv('TASK_JOB_ID=15');
        $this->insertJob(15, 'rename-folders');

        $result = $this->createHistory()->add($this->createTaskRunFile(mediaFileId: 150), 'evaluated', 151, null, true, null, '{"v":1,"summary":"Renamed the folder","details":[]}', false, [
            \App\Tasks\Batch\Results\MetadataChangeFact::titleFolderRenamed('Show (2020)'),
        ]);

        self::assertTrue($result->isSuccess());
        self::assertSame([
            ['kind' => 'title_folder_renamed', 'job_id' => 15, 'details_json' => '{"detail":"Show (2020)"}'],
            ['kind' => 'evaluated', 'job_id' => 15, 'details_json' => '{"summary":"Renamed the folder"}'],
        ], $this->eventsOf(150));
    }

    /** A metadata change is written only for a real file, because a row keyed on 0 points at nothing and File History would show it for good. */
    public function testAMetadataChangeOfNoRealFileWritesNoEvent(): void
    {
        putenv('TASK_JOB_ID=16');
        $this->insertJob(16, 'record-checksums');

        $result = $this->createHistory()->add($this->createTaskRunFile(mediaFileId: 0), 'evaluated', null, null, true, null, null, false, [
            \App\Tasks\Batch\Results\MetadataChangeFact::checksumRecorded('xxh128', 'ab12'),
        ]);

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_file_events'));
    }

    /** @return list<array<string, mixed>> */
    private function eventsOf(int $mediaFileId): array
    {
        $events = $this->db->query('SELECT kind, job_id, details_json FROM media_file_events WHERE media_file_id = ' . $mediaFileId . ' ORDER BY id');
        self::assertNotFalse($events);
        $rows = [];
        while (is_array($row = $events->fetchArray(SQLITE3_ASSOC))) {
            $rows[] = $row;
        }

        return $rows;
    }

    public function testBufferedDeferralStoresItsEffectWithoutRememberingTheFileAsProcessed(): void
    {
        putenv('TASK_JOB_ID=81');
        $this->insertJob(81, 'batch-task');
        $this->insertJobFileRow(1, 81, 810, 'queued');
        $result = $this->createHistory(taskKey: 'batch-task')->addResolvedBatch([
            ['mediaFileId' => 810, 'status' => 'skipped', 'writeHistory' => false, 'effect' => 'deferred'],
        ]);
        self::assertTrue($result->isSuccess());
        $row = $this->getJobFileByMediaFileId(810);
        self::assertNotNull($row);
        self::assertSame('skipped', $row['status']);
        self::assertSame('deferred', $row['effect']);
        self::assertNull($this->fetchOne('SELECT status FROM task_processed_files WHERE media_file_id = 810'));
    }

    /** The event is the record of where the version went, so its trash path keeps its bytes. */
    public function testAChangeEventOfAFileThatIsNotUtf8KeepsItsBytes(): void
    {
        putenv('TASK_JOB_ID=14');
        $this->insertJob(14, 'test-change-bytes');
        $item = $this->createTaskRunFileWithItemData(mediaFileId: 140, itemData: ['__trash_files' => [['path' => "/trash/Film \xE9.mkv"]]]);

        self::assertTrue($this->createHistory()->add($item, 'evaluated', null, null, true)->isSuccess());

        self::assertSame("{\"trash_files\":[{\"path\":\"/trash/Film \xE9.mkv\"}]}", $this->db->querySingle('SELECT details_json FROM media_file_events WHERE media_file_id = 140'));
    }
}
