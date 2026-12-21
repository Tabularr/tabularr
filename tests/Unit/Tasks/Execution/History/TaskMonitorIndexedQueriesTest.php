<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\History;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Files\MediaFileEventRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\History\TaskRunHistory;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\PrepareRecordingSqliteConnection;
use Tests\Support\Tasks\StoredRuns;

/** Monitor pages read ordered index entries before joining their bounded file details. */
final class TaskMonitorIndexedQueriesTest extends TestCase
{
    use AssertsResults;

    private PrepareRecordingSqliteConnection $db;
    private MainDatabase $main;
    private LoggerInterface $logger;
    private TaskFileHistoryRepository $repo;
    private TaskJobLifecycleRepository $lifecycle;
    protected function setUp(): void
    {
        $this->db = new PrepareRecordingSqliteConnection(':memory:');
        $this->logger = self::createStub(LoggerInterface::class);
        (new SqliteConnectionFactory())->configure($this->db, $this->logger);
        $this->db->enableExceptions(true);
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        $this->db->exec('CREATE TABLE media_files(id INTEGER PRIMARY KEY, filename TEXT, file_path TEXT, file_extension TEXT, deleted_at TEXT)');
        $this->db->exec('CREATE TABLE media_file_trash_entries(media_file_id INTEGER PRIMARY KEY, trashed_path TEXT, deleted_at TEXT)');
        $this->db->exec('CREATE TABLE media_file_snapshots (media_file_id INTEGER PRIMARY KEY, captured_at TEXT NOT NULL, snapshot_json TEXT NOT NULL)');
        $this->db->exec("CREATE TABLE jobs(id INTEGER PRIMARY KEY, task_key TEXT, target_count INTEGER NOT NULL DEFAULT 0, has_plan INTEGER NOT NULL DEFAULT 0, retry_of_job_id INTEGER); INSERT INTO jobs (id, task_key) VALUES (1, 'test'), (2, 'test')");
        StoredRuns::open($this->db);
        // The row's marks read what happened to a file after the run: an event that put its
        // original back or added a file it made, and the outputs it left in Staged Files.
        $this->db->exec('CREATE TABLE media_file_events (id INTEGER PRIMARY KEY AUTOINCREMENT, media_file_id INTEGER NOT NULL, new_media_file_id INTEGER, job_id INTEGER, task_key TEXT, kind TEXT NOT NULL, details_json TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $this->db->exec('CREATE TABLE staged_outputs (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL, media_file_id INTEGER NOT NULL, outputs_json TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE task_processed_files(task_key TEXT, media_file_id INTEGER, status TEXT, job_id INTEGER, updated_at TEXT, PRIMARY KEY(task_key, media_file_id))');
        $this->db->exec(\App\Core\Database\Schema\CurrentSchema::taskTrashCopiesDdl());
        $this->db->exec(\App\Core\Database\Schema\CurrentSchema::taskTrackRevertsDdl());
        $this->main = self::createStub(MainDatabase::class);
        $this->main->method('getDb')->willReturn($this->db);
        $factory = new SqliteRunnerFactory();
        $this->repo = new TaskFileHistoryRepository($this->main, $factory, $this->logger);
        $this->lifecycle = new TaskJobLifecycleRepository(new SystemMonotonicClock(), $this->main, $factory, $this->logger, self::createStub(TaskQueueRepository::class), new \App\Tasks\Execution\History\JobListedFileRepository($this->main, $factory, $this->logger), self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class), \Tests\Support\Tasks\StoppedRunLogs::inDirectory(), self::createStub(\App\Tasks\Execution\Support\StoppedRunEvent::class), self::createStub(\App\Tasks\Execution\Support\ClosingRunUpdate::class), self::createStub(\App\Tasks\Jobs\UnfinishedFirstScans::class));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** The list keeps discovery order, a rebound path keeps its place, and a result for an unlisted file appends it. */
    public function testListOrderFollowsDiscoveryAndRebindingKeepsAFilesPlace(): void
    {
        $this->db->exec("INSERT INTO media_files(id, filename, file_path) VALUES
            (10, 'Named.mkv', '/a/different.mkv'), (11, '', '/a/fallback.mkv'),
            (12, 'Later.mkv', '/a/later.mkv')");
        self::assertSame(3, self::assertSucceeded($this->lifecycle->seedJobFiles(1, [
            ['mediaFileId' => 11, 'path' => '/a/fallback.mkv'], ['mediaFileId' => 10, 'path' => '/a/different.mkv'],
            ['mediaFileId' => 999, 'path' => '/a/missing.mkv'],
        ])));
        self::assertSame('[11,10,999]', $this->listed(1));
        self::assertSame(1, self::assertSucceeded($this->lifecycle->seedJobFiles(1, [['mediaFileId' => 0, 'path' => '/new/original.mkv']])));
        self::assertSame(1, self::assertSucceeded($this->lifecycle->rebindJobFileByPath(1, '/new/original.mkv', 12)));
        self::assertSame('[11,10,999,12]', $this->listed(1));

        $previousJob = getenv('TASK_JOB_ID');
        $previousTask = getenv('TASK_ID');
        putenv('TASK_JOB_ID=2');
        putenv('TASK_ID=test');
        try {
            $history = new TaskRunHistory($this->logger, $this->main, new SqliteRunnerFactory(), self::createStub(MediaFileEventRepository::class), new ResultHandler($this->logger), new \App\Tasks\Execution\History\JobListedFileRepository($this->main, new SqliteRunnerFactory(), $this->logger), \Tests\Support\TrashRecordRepositoryFactory::trashCopies($this->main, \Tests\Support\TrashLocationsFactory::forConfig(self::createStub(\App\Config\Config::class)), $this->logger), \Tests\Support\TrashRecordRepositoryFactory::trackReverts($this->main, $this->logger));
            $file = self::createStub(TaskRunFile::class);
            $file->method('getMediaFileId')->willReturn(10);
            $file->method('getRealPath')->willReturn('/a/different.mkv');
            self::assertSucceeded($history->add($file, 'evaluated'));
            self::assertSucceeded($history->addResolvedBatch([
                ['mediaFileId' => 11, 'status' => 'evaluated', 'writeHistory' => true],
                ['mediaFileId' => 999, 'status' => 'evaluated', 'writeHistory' => true],
            ]));
            self::assertSame('[10,11,999]', $this->listed(2));
        } finally {
            putenv($previousJob === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $previousJob);
            putenv($previousTask === false ? 'TASK_ID' : 'TASK_ID=' . $previousTask);
        }
    }

    /** Pages, tab counts, search and the followed file all read the list in its own order. */
    public function testPagesCountsSearchAndFollowShareTheSameOrderingAndOutcomes(): void
    {
        $this->seed();
        $expected = [
            'all' => [3, 4, 1, 2, 5, 6, 7, 8], 'changed' => [1, 2], 'unchanged' => [4], 'related' => [],
            'staged' => [5], 'skipped' => [3], 'deferred' => [], 'blocked' => [], 'failed' => [6, 7],
        ];
        $counts = self::assertSucceeded($this->repo->getTabCountsForJob(1));
        foreach (TaskMonitorTab::cases() as $tab) {
            $first = self::assertSucceeded($this->repo->getFileHistoryPageForJob(1, 1, 1, '', $tab));
            self::assertSame(count($expected[$tab->value]), $first['total']);
            self::assertSame($first['total'], $counts[$tab->value]);
            $ids = [];
            for ($page = 1; $page <= $first['total_pages']; $page++) {
                $payload = self::assertSucceeded($this->repo->getFileHistoryPageForJob(1, $page, 1, '', $tab));
                $ids = array_merge($ids, array_column(is_array($payload['rows']) ? $payload['rows'] : [], 'media_file_id'));
            }
            self::assertSame($expected[$tab->value], $ids);
        }
        self::assertSame(8, $counts['all']);
        self::assertSame(7, array_sum(array_diff_key($counts, ['all' => true])));
        $search = self::assertSucceeded($this->repo->getFileHistoryPageForJob(1, 1, 10, 'replacement', TaskMonitorTab::Changed));
        self::assertSame([2], array_column(is_array($search['rows']) ? $search['rows'] : [], 'media_file_id'));
        self::assertSame(1, $search['total']);
        foreach ([[1, 2], [7, 4], [3, 1]] as [$fileId, $page]) {
            $payload = self::assertSucceeded($this->repo->getFileHistoryPageForJob(1, 1, 2, '', TaskMonitorTab::All, $fileId));
            self::assertSame($page, $payload['page']);
        }
        $payload = self::assertSucceeded($this->repo->getFileHistoryPageForJob(1, 1, 1, '', TaskMonitorTab::Changed, 2));
        self::assertSame(2, $payload['page']);
        self::assertSame([2], array_column(is_array($payload['rows']) ? $payload['rows'] : [], 'media_file_id'));
        $payload = self::assertSucceeded($this->repo->getFileHistoryPageForJob(1, 1, 1, 'replacement', TaskMonitorTab::Changed, 2));
        self::assertSame(1, $payload['page']);
    }

    /** A tab's page and count seek the state index, and the All page walks the primary key, with no sort. */
    public function testRealPageAndCountPlansSeekTheMonitorIndexesWithoutSorting(): void
    {
        $this->seed();
        foreach ([TaskMonitorTab::Changed, TaskMonitorTab::All] as $tab) {
            $start = count($this->db->prepared);
            self::assertSucceeded($this->repo->getFileHistoryPageForJob(1, 2, 2, '', $tab));
            $queries = array_values(array_filter(array_slice($this->db->prepared, $start), static fn(string $sql): bool => str_contains($sql, 'SELECT COUNT(1)') || str_contains($sql, 'LIMIT :limit OFFSET :offset')));
            self::assertCount(2, $queries);
            foreach ($queries as $sql) {
                $plan = $this->plan($sql);
                $index = $tab === TaskMonitorTab::All ? 'PRIMARY KEY' : 'idx_job_listed_files_state';
                if ($tab !== TaskMonitorTab::All || str_contains($sql, 'LIMIT :limit')) {
                    self::assertStringContainsString($index, $plan);
                }
                self::assertStringNotContainsString('TEMP B-TREE FOR ORDER BY', $plan);
                self::assertStringNotContainsString('AUTOMATIC', $plan);
            }
        }
    }

    /** Lists files out of id order in every state, one with a kept row, and one unrelated job. */
    private function seed(): void
    {
        $this->db->exec("INSERT INTO media_files(id, filename, file_path) VALUES
            (1, 'same.mkv', '/z/same.mkv'), (2, 'SAME.mkv', '/a/SAME.mkv'),
            (3, 'alpha.mkv', '/a/alpha.mkv'), (4, 'beta.mkv', '/b/beta.mkv'),
            (5, 'staged.mkv', '/b/staged.mkv'), (6, 'x.mkv', '/b/x.mkv'),
            (7, 'y.mkv', '/b/y.mkv'), (8, 'z.mkv', '/b/z.mkv'),
            (9, 'replacement.mkv', '/b/replacement.mkv')");
        $files = static fn(int ...$ids): array => array_map(static fn(int $id): array => ['mediaFileId' => $id, 'path' => ''], array_values($ids));
        self::assertSucceeded($this->lifecycle->seedJobFiles(1, $files(3, 4, 1, 2, 5, 6, 7, 8)));
        self::assertSucceeded($this->lifecycle->seedJobFiles(2, $files(9)));
        $this->db->exec('UPDATE runtime.job_listed_files SET state = CASE media_file_id
            WHEN 3 THEN 4 WHEN 4 THEN 3 WHEN 5 THEN 6 WHEN 6 THEN 5 WHEN 7 THEN 5 WHEN 8 THEN 1 ELSE 2 END
            WHERE job_id = 1');
        // The file that produced a replacement keeps its row, which the search reads.
        $this->db->exec("INSERT INTO runtime.job_files(job_id, media_file_id, new_media_file_id, status, effect)
            VALUES (1, 2, 9, 'evaluated', 'changed')");
        $this->db->exec('UPDATE runtime.job_listed_files SET job_file_id = last_insert_rowid() WHERE job_id = 1 AND media_file_id = 2');
    }

    /** The run's media file ids in list order, including missing media rows. */
    private function listed(int $jobId): string
    {
        return RowCast::string($this->db->querySingle('SELECT json_group_array(media_file_id) FROM (SELECT media_file_id FROM runtime.job_listed_files WHERE job_id = ' . $jobId . ' ORDER BY seq)'));
    }

    /** Explains the SQL prepared by the repository with the same page bindings. */
    private function plan(string $sql): string
    {
        $statement = $this->db->prepare('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($statement);
        $statement->bindValue(':job_id', 1, SQLITE3_INTEGER);
        if (str_contains($sql, ':limit')) {
            $statement->bindValue(':limit', 2, SQLITE3_INTEGER);
            $statement->bindValue(':offset', 2, SQLITE3_INTEGER);
        }
        $rows = $statement->execute();
        self::assertNotFalse($rows);
        $details = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $details[] = RowCast::string($row['detail']);
        }
        $rows->finalize();
        $statement->close();
        return implode("\n", $details);
    }
}
