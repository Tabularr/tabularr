<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\History;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Models\ReportUnitGroup;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Execution\History\JobListedFileRepository;
use App\Tasks\Execution\History\JobReportUnitRepository;
use App\Tasks\Execution\History\OutcomeTally;
use App\Tasks\Execution\History\ReportUnitState;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\Support\BatchRunStages;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\AssertsResults;
use Tests\Support\PrepareRecordingSqliteConnection;
use Tests\Support\Tasks\StoredRuns;

/**
 * The unit rows of a run that reports by season or title: written in the run's order, named on
 * each listed file, counted by state for the chips, paged and searched by the unit's name or a
 * file's, settled at the end of the run, and read off their own index.
 */
final class JobReportUnitRepositoryTest extends TestCase
{
    use AssertsResults;

    private PrepareRecordingSqliteConnection $db;
    private JobReportUnitRepository $units;
    private TaskJobLifecycleRepository $lifecycle;
    private TaskFileHistoryRepository $files;

    protected function setUp(): void
    {
        $this->db = new PrepareRecordingSqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new SqliteConnectionFactory())->configure($this->db, $logger);
        $this->db->enableExceptions(true);
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        $this->db->exec('CREATE TABLE media_files(id INTEGER PRIMARY KEY, media_item_id INTEGER, filename TEXT, file_path TEXT, file_extension TEXT, deleted_at TEXT)');
        $this->db->exec('CREATE TABLE media_file_trash_entries(media_file_id INTEGER PRIMARY KEY, trashed_path TEXT, deleted_at TEXT)');
        $this->db->exec('CREATE TABLE media_file_snapshots (media_file_id INTEGER PRIMARY KEY, captured_at TEXT NOT NULL, snapshot_json TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE media_file_events (id INTEGER PRIMARY KEY AUTOINCREMENT, media_file_id INTEGER NOT NULL, new_media_file_id INTEGER, job_id INTEGER, task_key TEXT, kind TEXT NOT NULL, details_json TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $this->db->exec('CREATE TABLE staged_outputs (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL, media_file_id INTEGER NOT NULL, outputs_json TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE task_processed_files(task_key TEXT, media_file_id INTEGER, status TEXT, job_id INTEGER, updated_at TEXT, PRIMARY KEY(task_key, media_file_id))');
        $this->db->exec(\App\Core\Database\Schema\CurrentSchema::taskTrashCopiesDdl());
        $this->db->exec(\App\Core\Database\Schema\CurrentSchema::taskTrackRevertsDdl());
        $this->db->exec("CREATE TABLE jobs(id INTEGER PRIMARY KEY, task_key TEXT, target_count INTEGER NOT NULL DEFAULT 0, has_plan INTEGER NOT NULL DEFAULT 0, retry_of_job_id INTEGER, report_unit TEXT NOT NULL DEFAULT 'file', unit_counts_json TEXT, progress_stages_json TEXT, current_media_file_id INTEGER)");
        StoredRuns::open($this->db);
        $this->db->exec("INSERT INTO jobs (id, task_key) VALUES (1, 'test'), (2, 'test')");
        $this->db->exec('CREATE TABLE media_entry_items(media_entry_id INTEGER, media_item_id INTEGER)');
        $this->db->exec('CREATE TABLE media_entries(id INTEGER PRIMARY KEY, media_volume_id INTEGER)');
        $this->db->exec('CREATE TABLE media_volumes(id INTEGER PRIMARY KEY, number INTEGER)');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $factory = new SqliteRunnerFactory();
        $this->units = new JobReportUnitRepository($main, $factory, $logger);
        $this->files = new TaskFileHistoryRepository($main, $factory, $logger);
        $this->lifecycle = new TaskJobLifecycleRepository(new SystemMonotonicClock(), $main, $factory, $logger, self::createStub(TaskQueueRepository::class), new JobListedFileRepository($main, $factory, $logger), self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class), \Tests\Support\Tasks\StoppedRunLogs::inDirectory(), self::createStub(\App\Tasks\Execution\Support\StoppedRunEvent::class), self::createStub(\App\Tasks\Execution\Support\ClosingRunUpdate::class), self::createStub(\App\Tasks\Jobs\UnfinishedFirstScans::class), reportUnits: $this->units);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testUnitsAreWrittenInTheRunsOrderAndTheJobIsStampedWithTheUnit(): void
    {
        $ids = $this->seed();

        self::assertSame(['/tv/Alpha', '/tv/Beta', '/tv/loose.mkv'], array_keys($ids));
        self::assertSame('[1,2,3]', RowCast::string($this->db->querySingle('SELECT json_group_array(seq) FROM (SELECT seq FROM runtime.job_data_groups WHERE job_id = 1 ORDER BY id)')));
        self::assertSame('title', RowCast::string($this->db->querySingle('SELECT report_unit FROM jobs WHERE id = 1')));
        self::assertSame(3, OutcomeTally::fromStored($this->db->querySingle('SELECT unit_counts_json FROM jobs WHERE id = 1'))->pending());
        self::assertSame(
            [[$ids['/tv/Alpha'], 10], [$ids['/tv/Alpha'], 11], [$ids['/tv/Beta'], 12], [$ids['/tv/loose.mkv'], 13]],
            array_map(static fn(array $row): array => [RowCast::int($row['unit_id']), RowCast::int($row['media_file_id'])], $this->rows('SELECT unit_id, media_file_id FROM runtime.job_listed_files WHERE job_id = 1 ORDER BY seq')),
        );
    }

    public function testAUnitsStateAndMixAreItsOwnAndTheChipsCountUnits(): void
    {
        $ids = $this->seed();
        self::assertSucceeded($this->units->writeUnit(1, $ids['/tv/Alpha'], ReportUnitState::Failed, (new OutcomeTally())->plus(TaskMonitorTab::Changed)->plus(TaskMonitorTab::Failed), '{"v":1,"summary":"Asked Sonarr","details":[]}'));
        self::assertSucceeded($this->units->writeUnit(1, $ids['/tv/Beta'], ReportUnitState::Changed, (new OutcomeTally())->plus(TaskMonitorTab::Changed)));

        $tabs = self::assertSucceeded($this->units->tabCounts(1));
        self::assertSame(3, $tabs[TaskMonitorTab::All->value]);
        self::assertSame(1, $tabs[TaskMonitorTab::Failed->value]);
        self::assertSame(1, $tabs[TaskMonitorTab::Changed->value]);
        self::assertSame(0, $tabs[TaskMonitorTab::Skipped->value]);

        $failed = self::assertSucceeded($this->units->unitPage(1, 1, 50, '', TaskMonitorTab::Failed));
        self::assertSame(1, $failed['total']);
        self::assertSame('Alpha', $failed['rows'][0]['group_label']);
        self::assertSame(10, RowCast::int($failed['rows'][0]['first_media_file_id']));
        self::assertSame(1, OutcomeTally::fromStored($failed['rows'][0]['counts_json'])->of(TaskMonitorTab::Failed));

        $counts = self::assertSucceeded($this->units->refreshJobCounts(1));
        self::assertSame(1, $counts->of(TaskMonitorTab::Failed));
        self::assertSame(1, $counts->pending());
    }

    /** A title that changed a file and ended deferred counts among the units that also changed, and a failed one does not. */
    public function testTheJobsCountsKeepTheDeferredUnitsThatChangedAFile(): void
    {
        $ids = $this->seed();
        self::assertSucceeded($this->units->writeUnit(1, $ids['/tv/Alpha'], ReportUnitState::Deferred, (new OutcomeTally())->plus(TaskMonitorTab::Changed)->plus(TaskMonitorTab::Deferred)));
        self::assertSucceeded($this->units->writeUnit(1, $ids['/tv/Beta'], ReportUnitState::Failed, (new OutcomeTally())->plus(TaskMonitorTab::Changed)->plus(TaskMonitorTab::Failed)));
        self::assertSucceeded($this->units->writeUnit(1, $ids['/tv/loose.mkv'], ReportUnitState::Deferred, (new OutcomeTally())->plus(TaskMonitorTab::Deferred)));

        $counts = self::assertSucceeded($this->units->refreshJobCounts(1));
        self::assertSame(2, $counts->of(TaskMonitorTab::Deferred));
        self::assertSame(1, $counts->alsoChanged);
        self::assertSame(1, OutcomeTally::fromStored($this->db->querySingle('SELECT unit_counts_json FROM jobs WHERE id = 1'))->alsoChanged);
    }

    public function testASearchFindsAUnitByItsNameOrByAFilesName(): void
    {
        $this->seed();

        self::assertSame(['Beta'], $this->labels(self::assertSucceeded($this->units->unitPage(1, 1, 50, 'bet'))));
        self::assertSame(['Alpha'], $this->labels(self::assertSucceeded($this->units->unitPage(1, 1, 50, 'E02'))));
        self::assertSame([], $this->labels(self::assertSucceeded($this->units->unitPage(1, 1, 50, 'nothing like it'))));
    }

    public function testTheEndOfARunSettlesTheUnitsItLeftFromTheirFiles(): void
    {
        $ids = $this->seed();
        self::assertSucceeded($this->units->writeUnit(1, $ids['/tv/Alpha'], ReportUnitState::Changed, (new OutcomeTally())->plus(TaskMonitorTab::Changed, 2)));
        $this->db->exec("UPDATE jobs SET task_key = 'test' WHERE id = 1");

        self::assertSucceeded($this->lifecycle->finalizeUnresolvedJobFiles(1, 'canceled'));

        self::assertSame(ReportUnitState::Changed->value, $this->stateOf($ids['/tv/Alpha']));
        self::assertSame(ReportUnitState::Skipped->value, $this->stateOf($ids['/tv/Beta']));
        self::assertSame(ReportUnitState::Skipped->value, $this->stateOf($ids['/tv/loose.mkv']));
        $counts = OutcomeTally::fromStored($this->db->querySingle('SELECT unit_counts_json FROM jobs WHERE id = 1'));
        self::assertSame(2, $counts->of(TaskMonitorTab::Skipped));
        self::assertSame(0, $counts->pending());

        // The two units the stop never reached read as their files do, and count apart.
        $report = FileReport::fromJson(RowCast::nullableString($this->db->querySingle('SELECT report_json FROM runtime.job_data_groups WHERE id = ' . $ids['/tv/Beta'])), $problem);
        self::assertSame(JobListedFileRepository::CANCELED_REASON, $report?->summary);
        $start = count($this->db->prepared);
        self::assertSame(2, self::assertSucceeded($this->units->notReachedCount(1)));
        $query = array_values(array_filter(array_slice($this->db->prepared, $start), static fn(string $sql): bool => str_contains($sql, 'job_data_groups')));
        self::assertCount(1, $query);
        self::assertStringContainsString('idx_job_data_groups_unit', $this->plan($query[0], TaskMonitorTab::Skipped));
    }

    /**
     * A run canceled while it worked on a file says so of that file and of the title that holds it,
     * which is neither done nor unreached, and the header counts that title apart from the titles
     * the run never reached.
     */
    public function testATitleARunWasWorkingOnWhenItWasCanceledSaysSo(): void
    {
        $ids = $this->seed();
        $this->db->exec("UPDATE jobs SET task_key = 'test', current_media_file_id = 10 WHERE id = 1");

        self::assertSucceeded($this->lifecycle->finalizeUnresolvedJobFiles(1, 'canceled'));

        $summary = fn(string $key): ?string => FileReport::fromJson(RowCast::nullableString($this->db->querySingle('SELECT report_json FROM runtime.job_data_groups WHERE id = ' . $ids[$key])), $problem)?->summary;
        self::assertSame(JobListedFileRepository::CANCELED_WHILE_WORKING_REASON, $summary('/tv/Alpha'));
        self::assertSame(JobListedFileRepository::CANCELED_REASON, $summary('/tv/Beta'));
        self::assertSame(JobListedFileRepository::CANCELED_REASON, $summary('/tv/loose.mkv'));
        self::assertSame(2, self::assertSucceeded($this->units->notReachedCount(1)));
        self::assertSame(1, self::assertSucceeded($this->units->canceledWhileWorkingCount(1)));
        self::assertSame(
            [10 => JobListedFileRepository::CANCELED_WHILE_WORKING_REASON, 11 => JobListedFileRepository::CANCELED_REASON],
            array_column($this->rows('SELECT l.media_file_id, r.summary FROM runtime.job_listed_files l JOIN runtime.job_file_reasons r ON r.job_id = l.job_id AND r.reason_id = l.reason_id WHERE l.job_id = 1 AND l.media_file_id IN (10, 11) ORDER BY l.media_file_id'), 'summary', 'media_file_id'),
        );
    }

    /**
     * A run that ended while its list was still being written, its Find Files stage not done,
     * keeps no file and no season or title row, as a run that ended before it listed any keeps
     * none, rather than rows not reached whose count is only how far the listing got.
     */
    public function testARunThatEndedWhileFindingFilesKeepsNoRows(): void
    {
        $this->seed();
        $this->db->exec("UPDATE jobs SET task_key = 'test' WHERE id = 1");
        $stages = new BatchRunStages();
        $this->db->exec("UPDATE jobs SET progress_stages_json = '" . SQLite3::escapeString((string) json_encode($stages->snapshot()->toArray())) . "' WHERE id = 1");

        self::assertSame(0, self::assertSucceeded($this->lifecycle->finalizeUnresolvedJobFiles(1, 'canceled')));

        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM runtime.job_listed_files WHERE job_id = 1'));
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM runtime.job_files WHERE job_id = 1'));
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM runtime.job_data_groups WHERE job_id = 1 AND seq IS NOT NULL'));
        self::assertSame('file', $this->db->querySingle('SELECT report_unit FROM jobs WHERE id = 1'));
    }

    /** A run whose list was whole when it ended keeps its rows, and those it never reached say so. */
    public function testARunThatEndedAfterItFoundItsFilesKeepsItsRows(): void
    {
        $this->seed();
        $this->db->exec("UPDATE jobs SET task_key = 'test' WHERE id = 1");
        $stages = new BatchRunStages();
        $stages->discovered();
        $this->db->exec("UPDATE jobs SET progress_stages_json = '" . SQLite3::escapeString((string) json_encode($stages->snapshot()->toArray())) . "' WHERE id = 1");

        self::assertGreaterThan(0, self::assertSucceeded($this->lifecycle->finalizeUnresolvedJobFiles(1, 'canceled')));

        self::assertGreaterThan(0, $this->db->querySingle('SELECT count(*) FROM runtime.job_listed_files WHERE job_id = 1'));
        self::assertGreaterThan(0, $this->db->querySingle('SELECT count(*) FROM runtime.job_data_groups WHERE job_id = 1 AND seq IS NOT NULL'));
    }

    public function testARetryOfAFailedFileTakesItsWholeUnit(): void
    {
        $ids = $this->seed();
        $this->db->exec('UPDATE runtime.job_listed_files SET state = 5 WHERE job_id = 1 AND media_file_id = 11');
        $this->db->exec('UPDATE runtime.job_listed_files SET state = 2 WHERE job_id = 1 AND media_file_id IN (10, 12, 13)');

        $paths = self::assertSucceeded($this->files->getFailedFilePathsForJob(1));
        sort($paths);
        self::assertSame(['/tv/Alpha/S01/Alpha S01E01.mkv', '/tv/Alpha/S01/Alpha S01E02.mkv'], $paths);
        self::assertGreaterThan(0, $ids['/tv/Alpha']);
    }

    /**
     * A failed unit's Retry names the unit by its first file, which need not be the file that
     * failed, as in a title of one renamed file and one failed file.
     */
    public function testARetryNamedByAUnitsFirstFileTakesTheUnitWhenAnotherOfItsFilesFailed(): void
    {
        $this->seed();
        $this->db->exec('UPDATE runtime.job_listed_files SET state = 5 WHERE job_id = 1 AND media_file_id IN (11, 12)');
        $this->db->exec('UPDATE runtime.job_listed_files SET state = 2 WHERE job_id = 1 AND media_file_id IN (10, 13)');

        $paths = self::assertSucceeded($this->files->getFailedFilePathsForJob(1, [10]));
        sort($paths);
        self::assertSame(['/tv/Alpha/S01/Alpha S01E01.mkv', '/tv/Alpha/S01/Alpha S01E02.mkv'], $paths);

        // A file of a unit with no failed file picks nothing.
        self::assertSame([], self::assertSucceeded($this->files->getFailedFilePathsForJob(1, [13])));
    }

    /** Retry Deferred takes every file of a unit one of whose files was deferred, and no other unit. */
    public function testARetryOfDeferredFilesTakesTheirWholeUnits(): void
    {
        $this->seed();
        $this->db->exec("INSERT INTO runtime.job_files (id, job_id, media_file_id, status, effect) VALUES (501, 1, 11, 'deferred', 'deferred')");
        $this->db->exec('UPDATE runtime.job_listed_files SET job_file_id = 501 WHERE job_id = 1 AND media_file_id = 11');

        foreach ([[], [10]] as $named) {
            $paths = self::assertSucceeded($this->files->getDeferredFilePathsForJob(1, $named));
            sort($paths);
            self::assertSame(['/tv/Alpha/S01/Alpha S01E01.mkv', '/tv/Alpha/S01/Alpha S01E02.mkv'], $paths);
        }
        self::assertSame([], self::assertSucceeded($this->files->getDeferredFilePathsForJob(1, [12])));
    }

    public function testTheFilesOfOneUnitAreReadByItsId(): void
    {
        $ids = $this->seed();

        $page = self::assertSucceeded($this->files->getFileHistoryPageForJob(1, 1, 50, '', TaskMonitorTab::All, 0, '', $ids['/tv/Alpha']));
        self::assertSame(2, $page['total']);
        $rows = is_array($page['rows'] ?? null) ? $page['rows'] : [];
        self::assertSame([10, 11], array_map(static fn(mixed $row): int => RowCast::int(is_array($row) ? ($row['media_file_id'] ?? 0) : 0), $rows));
    }

    /** The unit page, its count, and the chips seek the unit index, with no sort and no automatic index. */
    public function testThePageCountAndChipsSeekTheUnitIndex(): void
    {
        $this->seed();
        foreach ([TaskMonitorTab::Changed, TaskMonitorTab::All] as $tab) {
            $start = count($this->db->prepared);
            self::assertSucceeded($this->units->unitPage(1, 1, 2, '', $tab));
            self::assertSucceeded($this->units->tabCounts(1));
            // The runner keeps a prepared statement, so the chips' count is prepared once.
            $queries = array_values(array_filter(array_slice($this->db->prepared, $start), static fn(string $sql): bool => str_contains($sql, 'job_data_groups')));
            self::assertGreaterThanOrEqual(2, count($queries));
            foreach ($queries as $sql) {
                $plan = $this->plan($sql, $tab);
                self::assertStringContainsString('idx_job_data_groups_unit', $plan, $sql);
                self::assertStringNotContainsString('SEARCH l USING PRIMARY KEY', $plan, $sql);
                self::assertStringNotContainsString('TEMP B-TREE FOR ORDER BY', $plan);
                self::assertStringNotContainsString('AUTOMATIC', $plan);
            }
        }
    }

    /**
     * Seeds job 1 with two titles and a file in no title folder, and job 2 with another file.
     *
     * @return array<string, int> each unit row's id by its key
     */
    private function seed(): array
    {
        $this->db->exec("INSERT INTO media_files(id, filename, file_path) VALUES
            (10, 'Alpha S01E01.mkv', '/tv/Alpha/S01/Alpha S01E01.mkv'), (11, 'Alpha S01E02.mkv', '/tv/Alpha/S01/Alpha S01E02.mkv'),
            (12, 'Beta S01E01.mkv', '/tv/Beta/S01/Beta S01E01.mkv'), (13, 'loose.mkv', '/tv/loose.mkv'), (14, 'other.mkv', '/tv/other.mkv')");
        $groups = [
            new ReportUnitGroup('/tv/Alpha', 'Alpha', '/tv/Alpha', null, ['/tv/Alpha/S01/Alpha S01E01.mkv', '/tv/Alpha/S01/Alpha S01E02.mkv']),
            new ReportUnitGroup('/tv/Beta', 'Beta', '/tv/Beta', null, ['/tv/Beta/S01/Beta S01E01.mkv']),
            new ReportUnitGroup('/tv/loose.mkv', 'loose.mkv', '', null, ['/tv/loose.mkv']),
        ];
        $ids = self::assertSucceeded($this->units->seedUnits(1, ReportUnit::Title, $groups));
        self::assertSucceeded($this->lifecycle->seedJobFiles(1, array_map(
            static fn(int $id, string $path): array => ['mediaFileId' => $id, 'path' => $path],
            [10, 11, 12, 13],
            ['/tv/Alpha/S01/Alpha S01E01.mkv', '/tv/Alpha/S01/Alpha S01E02.mkv', '/tv/Beta/S01/Beta S01E01.mkv', '/tv/loose.mkv'],
        )));
        self::assertSucceeded($this->lifecycle->seedJobFiles(2, [['mediaFileId' => 14, 'path' => '/tv/other.mkv']]));
        $byPath = [];
        foreach ($groups as $group) {
            foreach ($group->paths as $path) {
                $byPath[$path] = $ids[$group->key];
            }
        }
        self::assertSame(4, self::assertSucceeded($this->units->assignFiles(1, $byPath)));

        return $ids;
    }

    /**
     * @param array{rows: list<array<string, mixed>>} $page
     * @return list<string>
     */
    private function labels(array $page): array
    {
        return array_map(static fn(array $row): string => RowCast::string($row['group_label']), $page['rows']);
    }

    private function stateOf(int $unitId): int
    {
        return RowCast::int($this->db->querySingle('SELECT state FROM runtime.job_data_groups WHERE id = ' . $unitId));
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    /** Explains the SQL the repository prepared, with the bindings a page of `$tab` gives it. */
    private function plan(string $sql, TaskMonitorTab $tab): string
    {
        $statement = $this->db->prepare('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($statement);
        $statement->bindValue(':job_id', 1, SQLITE3_INTEGER);
        if (str_contains($sql, ':state')) {
            $statement->bindValue(':state', ReportUnitState::ofTab($tab)->value, SQLITE3_INTEGER);
        }
        if (str_contains($sql, ':limit')) {
            $statement->bindValue(':limit', 2, SQLITE3_INTEGER);
            $statement->bindValue(':offset', 0, SQLITE3_INTEGER);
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
