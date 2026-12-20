<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Tasks\Execution\FailedTaskHealthCheck;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\ReviewSource;
use App\Tasks\Jobs\TaskHistoryFilter;
use App\Tasks\Jobs\TaskHistorySummary;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Web\Config\AppDestination;
use App\Web\Presenters\AppLink;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Web\CheckedViewRenderer;

/** The reviewed mark: who may carry it, how the history hides it and what the counts say. */
final class TaskJobReviewTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private TaskJobRepository $jobs;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);
        $logger = new SpyLogger();
        (new CurrentSchema($library, new SchemaDdlOperations($library, $logger)))->create();
        (new RuntimeSchema())->ensure($this->db);
        $this->jobs = new TaskJobRepository(new \App\Core\Utils\SystemMonotonicClock(), $library, new SqliteRunnerFactory(), $logger, taskRegistry: new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler($logger), );

        $this->db->exec("INSERT INTO jobs (id, task_key, status, finished_at, updated_at) VALUES
            (1, 'remux', 'failed', '2026-10-10 10:00:00', '2026-10-10 10:00:00'),
            (2, 'remux', 'completed_with_errors', '2026-10-11 10:00:00', '2026-10-11 10:00:00'),
            (3, 'remux', 'completed', '2026-10-12 10:00:00', '2026-10-12 10:00:00'),
            (4, 'remux', 'canceled', '2026-10-12 11:00:00', '2026-10-12 11:00:00'),
            (5, 'scan', 'failed', '2026-09-01 10:00:00', '2026-09-01 10:00:00'),
            (6, 'remux', 'running', NULL, '2026-10-13 10:00:00')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testMarkingTouchesOnlyErrorRunsAndCountsWhatChanged(): void
    {
        $changed = $this->jobs->setReviewed([1, 2, 3, 4, 6, 99], true, ReviewSource::Manual);

        self::assertSame(2, self::assertSucceeded($changed));
        self::assertSame([1, 2], $this->reviewedIds());
        self::assertSame('manual', $this->db->querySingle('SELECT review_source FROM jobs WHERE id = 1'));
        self::assertNotNull($this->db->querySingle('SELECT reviewed_at FROM jobs WHERE id = 2'));
    }

    public function testARunReviewedEarlierKeepsItsFirstSourceAndTime(): void
    {
        $this->db->exec("UPDATE jobs SET reviewed_at = '2026-10-01 00:00:00', review_source = 'retry' WHERE id = 1");

        $changed = $this->jobs->setReviewed([1, 2], true, ReviewSource::Health);

        self::assertSame(1, self::assertSucceeded($changed));
        self::assertSame('2026-10-01 00:00:00', $this->db->querySingle('SELECT reviewed_at FROM jobs WHERE id = 1'));
        self::assertSame('retry', $this->db->querySingle('SELECT review_source FROM jobs WHERE id = 1'));
        self::assertSame('health', $this->db->querySingle('SELECT review_source FROM jobs WHERE id = 2'));
    }

    public function testMarkingLeavesUpdatedAtAloneSoTheHistoryOrderHolds(): void
    {
        self::assertSucceeded($this->jobs->setReviewed([1], true, ReviewSource::Manual));

        self::assertSame('2026-10-10 10:00:00', $this->db->querySingle('SELECT updated_at FROM jobs WHERE id = 1'));
    }

    public function testClearingRemovesBothColumnsOnReviewedErrorRunsOnly(): void
    {
        $this->db->exec("UPDATE jobs SET reviewed_at = '2026-10-01 00:00:00', review_source = 'manual' WHERE id IN (1, 3)");

        $changed = $this->jobs->setReviewed([1, 2, 3], false, ReviewSource::Manual);

        self::assertSame(1, self::assertSucceeded($changed));
        self::assertNull($this->db->querySingle('SELECT review_source FROM jobs WHERE id = 1'));
        self::assertNull($this->db->querySingle('SELECT reviewed_at FROM jobs WHERE id = 1'));
        // The completed run is outside the mark's reach, both ways.
        self::assertSame('manual', $this->db->querySingle('SELECT review_source FROM jobs WHERE id = 3'));
    }

    public function testNoIdsChangeNothing(): void
    {
        self::assertSame(0, self::assertSucceeded($this->jobs->setReviewed([], true, ReviewSource::Manual)));
        self::assertSame(0, self::assertSucceeded($this->jobs->setReviewed([0, -3], true, ReviewSource::Manual)));
    }

    public function testTheErrorFiltersHideReviewedRunsUnlessAsked(): void
    {
        self::assertSucceeded($this->jobs->setReviewed([1], true, ReviewSource::Manual));

        foreach (['errors', 'failed'] as $status) {
            $hiding = new TaskHistoryFilter(status: $status);
            self::assertNotContains(1, self::ids(self::assertSucceeded($this->jobs->listHistory($hiding))), $status);
            self::assertNotContains(1, self::assertSucceeded($this->jobs->historyJobIds($hiding)), $status);

            $showing = new TaskHistoryFilter(status: $status, showReviewed: true);
            self::assertContains(1, self::ids(self::assertSucceeded($this->jobs->listHistory($showing))), $status);
        }
        self::assertSame(1, self::assertSucceeded($this->jobs->countHistory(new TaskHistoryFilter(status: 'failed'))));
        self::assertSame(2, self::assertSucceeded($this->jobs->countHistory(new TaskHistoryFilter(status: 'failed', showReviewed: true))));
    }

    /** The health destination renders both error statuses and leaves successful runs out. */
    public function testTheHealthAlertDestinationListsBothErrorStatuses(): void
    {
        $url = FailedTaskHealthCheck::DASHBOARD_PATH;
        self::assertSame(AppLink::url(AppDestination::Tasks), parse_url($url, PHP_URL_PATH));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('errors', $query['status']);
        $filter = new TaskHistoryFilter(status: $query['status']);
        $runs = self::assertSucceeded($this->jobs->listHistory($filter));
        $ids = self::ids($runs);
        sort($ids);
        self::assertSame([1, 2, 5], $ids);
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/task-dashboard-content.php', [
            'jobs' => $runs,
            'status' => $filter->status,
            'summary' => self::assertSucceeded($this->jobs->summarizeHistory($filter)),
        ]);
        foreach ($runs as $run) {
            self::assertStringContainsString('id="td-history-job-' . $run->id . '"', $html);
        }
        self::assertStringContainsString('td-is-failed', $html);
        self::assertStringContainsString('td-is-completed_with_errors', $html);
        self::assertStringNotContainsString('id="td-history-job-3"', $html);
    }

    /** Each error filter hides reviewed runs and restores them with their original statuses. */
    public function testEachErrorStatusKeepsItsReviewAndShowReviewedBehavior(): void
    {
        foreach (['errors' => [1, 2], 'failed' => [1], 'completed_with_errors' => [2]] as $status => $ids) {
            self::assertSame(count($ids), self::assertSucceeded($this->jobs->setReviewed($ids, true, ReviewSource::Manual)));
            $filter = new TaskHistoryFilter(status: $status, search: 'remux');
            self::assertSame([], self::ids(self::assertSucceeded($this->jobs->listHistory($filter))));
            $showing = new TaskHistoryFilter(status: $status, search: 'remux', showReviewed: true);
            $listed = self::ids(self::assertSucceeded($this->jobs->listHistory($showing)));
            sort($listed);
            self::assertSame($ids, $listed);
            self::assertSame(count($ids), self::assertSucceeded($this->jobs->countHistory($showing)));
            foreach (self::assertSucceeded($this->jobs->listHistory($showing)) as $run) {
                self::assertNotNull($run->reviewedAt);
                self::assertContains($run->status, TaskJobRepository::ERROR_STATUSES);
            }
            self::assertSucceeded($this->jobs->setReviewed($ids, false, ReviewSource::Manual));
        }
    }

    public function testAllAndCompletedListReviewedRuns(): void
    {
        self::assertSucceeded($this->jobs->setReviewed([1], true, ReviewSource::Manual));

        self::assertContains(1, self::ids(self::assertSucceeded($this->jobs->listHistory(new TaskHistoryFilter()))));
        self::assertSame(6, self::assertSucceeded($this->jobs->countHistory(new TaskHistoryFilter())));
        self::assertSame(2, self::assertSucceeded($this->jobs->countJobs('failed')), 'listJobs and countJobs keep every run, for the API');
    }

    public function testTheSummaryCountsUnreviewedErrorsBesideTheTotals(): void
    {
        self::assertSucceeded($this->jobs->setReviewed([1], true, ReviewSource::Manual));

        $summary = self::assertSucceeded($this->jobs->summarizeHistory(new TaskHistoryFilter(status: 'errors')));

        self::assertInstanceOf(TaskHistorySummary::class, $summary);
        self::assertSame(2, $summary->count('failed'));
        self::assertSame(1, $summary->unreviewedCount('failed'));
        self::assertSame(1, $summary->unreviewedCount('completed_with_errors'));
        self::assertSame(1, $summary->count('completed'));
        self::assertSame(1, $summary->reviewedMatching);
        self::assertSame(0, $summary->olderUnreviewed);
        self::assertSame(['canceled' => 1, 'completed' => 1, 'completed_with_errors' => 1, 'failed' => 2, 'running' => 1], self::sorted(self::assertSucceeded($this->jobs->summarizeByStatus())));
    }

    public function testTheSummaryCountsUnreviewedErrorsOlderThanTheRange(): void
    {
        $since = '2026-10-01 00:00:00';

        $failed = self::assertSucceeded($this->jobs->summarizeHistory(new TaskHistoryFilter(status: 'failed', historySince: $since)));
        $all = self::assertSucceeded($this->jobs->summarizeHistory(new TaskHistoryFilter(historySince: $since)));

        self::assertSame(1, $failed->olderUnreviewed);
        self::assertSame(0, $all->olderUnreviewed, 'only an error filter asks');
        self::assertSame(1, $failed->count('failed'), 'the older run is outside the range');

        self::assertSucceeded($this->jobs->setReviewed([5], true, ReviewSource::Manual));
        self::assertSame(0, self::assertSucceeded($this->jobs->summarizeHistory(new TaskHistoryFilter(status: 'failed', historySince: $since)))->olderUnreviewed);
    }

    public function testTheReviewedCountFollowsTheSearch(): void
    {
        self::assertSucceeded($this->jobs->setReviewed([1, 5], true, ReviewSource::Manual));

        $remux = self::assertSucceeded($this->jobs->summarizeHistory(new TaskHistoryFilter(status: 'failed', search: 'remux')));

        self::assertSame(1, $remux->reviewedMatching);
    }

    public function testTheModelReadsTheThreeColumns(): void
    {
        $this->db->exec("UPDATE jobs SET reviewed_at = '2026-10-14 08:00:00', review_source = 'health', retry_of_job_id = 2 WHERE id = 1");

        $job = self::assertSucceeded($this->jobs->getById(1));

        self::assertSame('2026-10-14 08:00:00', $job->reviewedAt);
        self::assertSame(ReviewSource::Health, $job->reviewSource);
        self::assertSame(2, $job->retryOfJobId);
        self::assertTrue($job->isReviewed());
        self::assertTrue($job->isReviewable());
        self::assertFalse(self::assertSucceeded($this->jobs->getById(3))->isReviewable());
    }

    public function testDeletingTheRetriedRunLeavesTheRetryWithNoOrigin(): void
    {
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec('UPDATE jobs SET retry_of_job_id = 1 WHERE id = 2');

        $this->db->exec('DELETE FROM jobs WHERE id = 1');

        self::assertNull($this->db->querySingle('SELECT retry_of_job_id FROM jobs WHERE id = 2'));
    }

    public function testRetriesAreListedNewestFirstByTheRunTheyRetry(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, retry_of_job_id) VALUES
            (10, 'remux', 'failed', 1), (11, 'remux', 'completed', 1), (12, 'scan', 'queued', 5), (13, 'remux', 'queued', NULL)");

        $retries = self::assertSucceeded($this->jobs->retryIdsFor([1, 5, 2, 0]));
        ksort($retries);

        self::assertSame([1 => [11, 10], 5 => [12]], $retries);
        self::assertSame([], self::assertSucceeded($this->jobs->retryIdsFor([])));
    }

    /** Of a run's retries, the ones Run Again started are named, so the run's row says it ran again as them. */
    public function testTheRetriesRunAgainStartedAreNamed(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, retry_of_job_id, options_json) VALUES
            (10, 'remux', 'failed', 1, '{\"run_again\":true}'), (11, 'remux', 'completed', 1, '{\"retry_failed\":true}'),
            (12, 'scan', 'queued', 5, '{\"run_again\":true}'), (13, 'remux', 'queued', NULL, '{\"run_again\":true}'),
            (14, 'remux', 'queued', 6, 'not json')");

        $ranAgain = self::assertSucceeded($this->jobs->ranAgainIdsFor([1, 5, 6, 2, 0]));
        sort($ranAgain);

        self::assertSame([10, 12], $ranAgain);
        self::assertSame([], self::assertSucceeded($this->jobs->ranAgainIdsFor([])));
    }

    /** The real runs of a dry run are listed newest first, which a stopped dry run's monitor opens. */
    public function testRealRunsAreListedNewestFirstForTheDryRunTheyCarryOut(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, real_run_of_job_id, retry_of_job_id) VALUES
            (10, 'rename', 'completed', 1, NULL), (11, 'rename', 'queued', 1, NULL),
            (12, 'rename', 'queued', 5, NULL), (13, 'rename', 'queued', NULL, 1)");

        self::assertSame([11, 10], self::assertSucceeded($this->jobs->realRunIdsOf(1)));
        self::assertSame([], self::assertSucceeded($this->jobs->realRunIdsOf(2)));
        self::assertSame([], self::assertSucceeded($this->jobs->realRunIdsOf(0)));
    }

    public function testALaterCleanRunOfTheSameTaskAndPathsIsFoundForEachUnreviewedError(): void
    {
        $this->db->exec('DELETE FROM jobs');
        StoredRuns::open($this->db);
        $this->db->exec(<<<'SQL'
            INSERT INTO stored_runs (id, task_key, status, target_paths_json, error_message, options_json, reviewed_at) VALUES
                (9,  'remux', 'completed',             '["/m/D"]',            NULL,      '{}',               NULL),
                (10, 'remux', 'failed',                '["/m/A/"]',           'boom',    '{}',               NULL),
                (11, 'remux', 'completed',             '["/m/A"]',            NULL,      '{"update_version_tag":false}', NULL),
                (12, 'remux', 'completed',             '["/m/A"]',            NULL,      '{}',               NULL),
                (20, 'remux', 'completed_with_errors', '["C:\\M\\B"]',        '1 failed', '{}',              NULL),
                (21, 'remux', 'completed',             '["C:/M/B"]',          'busy',    '{}',               NULL),
                (22, 'remux', 'completed',             '["C:/M/B"]',          NULL,      '{"dry_run":true}', NULL),
                (23, 'scan',  'completed',             '["C:/M/B"]',          NULL,      '{}',               NULL),
                (24, 'remux', 'completed',             '["C:/M/B","C:/M/C"]', NULL,      '{}',               NULL),
                (25, 'remux', 'failed',                '["C:/M/B"]',          'boom',    '{}',               NULL),
                (26, 'remux', 'completed',             '["C:/M/B/"]',         NULL,      '{"dry_run":false}', NULL),
                (30, 'scan',  'failed',                NULL,                  'boom',    '{}',               '2026-10-01 00:00:00'),
                (31, 'scan',  'completed',             NULL,                  NULL,      '{}',               NULL),
                (32, 'scan',  'failed',                NULL,                  'boom',    '{}',               NULL),
                (33, 'scan',  'completed',             NULL,                  NULL,      '{}',               NULL),
                (41, 'remux', 'failed',                '["/m/D"]',            'boom',    '{}',               NULL)
            SQL);

        $successes = self::assertSucceeded($this->jobs->laterSuccessesFor([10, 11, 20, 25, 30, 32, 41]));

        // 11 is the first clean run after 10. 26 is the only clean run after 20 with its
        // paths, the others carrying an error, a dry run, another task or other paths. 30 is
        // reviewed, 41 has only an earlier success, and 11 is not an error.
        self::assertSame([10 => 11, 20 => 26, 25 => 26, 32 => 33], $successes);
        self::assertSame([], self::assertSucceeded($this->jobs->laterSuccessesFor([])));
    }

    public function testTheLaterSuccessQueryWalksTheJobsOnceAndSpellsTheErrorStatuses(): void
    {
        $sql = (new \ReflectionClassConstant(TaskJobRepository::class, 'LATER_SUCCESS_SQL'))->getValue();
        self::assertIsString($sql);
        self::assertStringContainsString("IN ('" . implode("', '", TaskJobRepository::ERROR_STATUSES) . "')", $sql);

        $statement = $this->db->prepare('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($statement);
        $statement->bindValue(':ids', '[1, 2, 5]', SQLITE3_TEXT);
        $rows = $statement->execute();
        self::assertNotFalse($rows);
        $plan = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            self::assertIsString($row['detail']);
            $plan[] = $row['detail'];
        }
        $plan = implode("\n", $plan);

        self::assertStringContainsString('SEARCH j USING INTEGER PRIMARY KEY (rowid=?)', $plan);
        self::assertStringContainsString('SEARCH c USING INTEGER PRIMARY KEY (rowid>?)', $plan);
        self::assertStringContainsString('LIST SUBQUERY', $plan);
        self::assertStringNotContainsString('CORRELATED', $plan);
        self::assertStringNotContainsString('SCAN c', $plan);
    }

    /** @return list<int> */
    private function reviewedIds(): array
    {
        $ids = [];
        $result = $this->db->query('SELECT id FROM jobs WHERE reviewed_at IS NOT NULL ORDER BY id');
        while ($result !== false && ($row = $result->fetchArray(SQLITE3_NUM))) {
            self::assertIsInt($row[0]);
            $ids[] = $row[0];
        }

        return $ids;
    }

    /**
     * @param list<TaskJob> $jobs
     * @return list<int>
     */
    private static function ids(array $jobs): array
    {
        return array_map(static fn(TaskJob $job): int => $job->id, $jobs);
    }

    /**
     * @param array<string, int> $counts
     * @return array<string, int>
     */
    private static function sorted(array $counts): array
    {
        ksort($counts);

        return $counts;
    }
}
