<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskHistoryFilter;
use App\Tasks\Jobs\TaskHistorySearch;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\User\Manage\MoveFiles;
use App\Web\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\CreatesHistoryFilterResolver;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;
use Tests\Support\Tasks\ListsSeededJobFiles;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Tasks\TaskKeys;

/** History requests and bulk actions match the same runs through the real SQLite queries. */
final class TaskHistorySearchTest extends TestCase
{
    use ListsSeededJobFiles;
    use CreatesHistoryFilterResolver;
    use CreatesMigratedJobDatabase;

    private TaskJobRepository $repository;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->db->exec('DELETE FROM jobs');
        $key = TaskKeys::of(MoveFiles::class);
        $statement = $this->db->prepare("INSERT INTO schedules (id, schedule_name, task_key, next_due_at) VALUES (17, 'Nightly archive', :key, '2026-10-25 00:00:00')");
        self::assertNotFalse($statement);
        $statement->bindValue(':key', $key, SQLITE3_TEXT);
        $rows = $statement->execute();
        self::assertNotFalse($rows);
        $rows->finalize();
        $statement->close();
        StoredRuns::open($this->db);
        $statement = $this->db->prepare(<<<'SQL'
            INSERT INTO stored_runs (id, task_key, status, target_paths_json, trigger_source, origin, schedule_id,
                target_summary, failure_cause, deadline_reason, latest_log_line, error_message)
            VALUES (78345, :key, 'completed_with_errors', '["/srv/library/media/Series/Coven Academy (2026)"]',
                'sonarr', 'sonarr', 17, '100%_! literal target', 'internet', 'time cap', 'Episode S01E09 finished', 'Permission denied')
            SQL);
        self::assertNotFalse($statement);
        $statement->bindValue(':key', $key, SQLITE3_TEXT);
        $rows = $statement->execute();
        self::assertNotFalse($rows);
        $rows->finalize();
        $statement->close();
        $this->db->exec("INSERT INTO jobs (id, task_key, status, target_summary, trigger_source, origin) VALUES (78346, 'unrelated', 'completed', '100AX decoy', 'manual', 'manual')");
        $this->repository = new TaskJobRepository(new SystemMonotonicClock(), $this->library, new SqliteRunnerFactory(), $this->logger, new ResultHandler($this->logger), new TaskRegistry());
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function searches(): iterable
    {
        yield 'client path' => ['Z:\\Series\\Coven Academy (2026)', [78345]];
        // A backslash with no drive before it separates folders on Windows alone.
        yield 'backslash path' => ['\\srv\\library\\media\\Series\\Coven Academy', DIRECTORY_SEPARATOR === '\\' ? [78345] : []];
        yield 'server path' => ['/srv/library/media/Series/Coven Academy', [78345]];
        yield 'words across three fields' => ['Academy import Move', [78345]];
        yield 'words in another order' => ['Move import Academy', [78345]];
        yield 'label word and nonadjacent path words' => ['Files Academy S01E09', [78345]];
        yield 'quoted phrase' => ['"Coven Academy" Sonarr', [78345]];
        yield 'quoted client path' => ['"Z:\\Series\\Coven Academy (2026)"', [78345]];
        yield 'client path after another word' => ['Sonarr Z:\\Series\\Coven Academy', [78345]];
        yield 'phrase stays adjacent' => ['"Academy Coven"', []];
        yield 'hash id' => ['#78345', [78345]];
        yield 'bare id' => ['78345', [78345]];
        yield 'source word' => ['Sonarr', [78345]];
        yield 'source label' => ['import', [78345]];
        yield 'schedule name' => ['"Nightly archive"', [78345]];
        yield 'failure cause' => ['internet', [78345]];
        yield 'deadline reason' => ['"time cap"', [78345]];
        yield 'target summary' => ['literal target', [78345]];
        yield 'percent underscore escape' => ['100%_!', [78345]];
        yield 'percent literal' => ['%', [78345]];
        yield 'underscore literal' => ['_', [78345]];
        yield 'escape literal' => ['!', [78345]];
        yield 'no match' => ['wo285-no-such-result', []];
        yield 'all words required' => ['Academy missingword', []];
        yield 'empty quotes' => ['""', [78346, 78345]];
    }

    /** @param list<int> $expected */
    #[DataProvider('searches')]
    public function testRequestMatchesTheListCountAndBulkScope(string $search, array $expected): void
    {
        $filter = $this->historyFilterResolver(new TaskRegistry())->resolve(new Request('GET', '/partials/task-dashboard', [
            'search' => $search,
            'date_range' => 'all',
            'show_reviewed' => '1',
        ]));
        $ids = $this->repository->historyJobIds($filter);
        $count = $this->repository->countHistory($filter);
        $page = $this->repository->listHistory($filter);
        $summary = $this->repository->summarizeHistory($filter->withStatus('errors'));
        self::assertTrue($ids->isSuccess(), $ids->getMessage());
        self::assertTrue($count->isSuccess(), $count->getMessage());
        self::assertTrue($page->isSuccess(), $page->getMessage());
        self::assertTrue($summary->isSuccess(), $summary->getMessage());
        self::assertSame($expected, $ids->getValue());
        self::assertSame(count($expected), $count->getValue());
        self::assertSame($expected, array_map(static fn(TaskJob $job): int => $job->id, $page->getValue()));
        self::assertSame($filter->search, $filter->withStatus('failed')->search);
    }

    public function testQuotesAndDuplicateWordsKeepOneLiteralTerm(): void
    {
        self::assertSame(['Coven Academy', 'Sonarr'], TaskHistorySearch::words('"Coven Academy" Sonarr Sonarr'));
    }

    public function testMalformedUtf8RemainsARestrictiveSearchTerm(): void
    {
        self::assertSame(["bad\xFFterm"], TaskHistorySearch::words("bad\xFFterm"));
    }

    /** @return iterable<string, array{string, string}> */
    public static function triggerLabels(): iterable
    {
        yield 'command line' => ['cli', '"Command line"'];
        yield 'file changes' => ['watch', '"files changed"'];
        yield 'manual label' => ['manual', 'manually Academy'];
        yield 'automatic label' => ['auto-missing', 'automatically'];
        yield 'scan libraries' => ['scan-all', '"Scan Libraries"'];
        yield 'on schedule' => ['schedule-catchup', '"on schedule"'];
        yield 'history badge' => ['schedule-catchup', 'Catch-up'];
    }

    #[DataProvider('triggerLabels')]
    public function testTriggerLabelsUseTheWordsThePageShows(string $source, string $search): void
    {
        $statement = $this->db->prepare('UPDATE jobs SET trigger_source = :source, origin = :source WHERE id = 78345');
        self::assertNotFalse($statement);
        $statement->bindValue(':source', $source, SQLITE3_TEXT);
        $rows = $statement->execute();
        self::assertNotFalse($rows);
        $rows->finalize();
        $statement->close();
        $result = $this->repository->historyJobIds(new TaskHistoryFilter(search: $search, showReviewed: true));
        self::assertTrue($result->isSuccess());
        self::assertSame([78345], $result->getValue());
    }

    /** The words the page shows come from the origin, so an API call's label never matches them. */
    public function testAnApiCallLabeledManualMatchesTheApiNotAPerson(): void
    {
        $this->db->exec("UPDATE jobs SET trigger_source = 'manual', origin = 'external' WHERE id = 78345");
        $this->db->exec("UPDATE jobs SET origin = 'cli', trigger_source = 'cli' WHERE id = 78346");
        foreach (['manually', '"Command line"'] as $search) {
            $result = $this->repository->historyJobIds(new TaskHistoryFilter(search: $search, showReviewed: true));
            self::assertTrue($result->isSuccess());
            self::assertSame([78346], $result->getValue(), $search);
        }
        $result = $this->repository->historyJobIds(new TaskHistoryFilter(search: 'API', showReviewed: true));
        self::assertTrue($result->isSuccess());
        self::assertSame([78345], $result->getValue());
    }

    public function testStatusDatesAndRecordedBadgesMatch(): void
    {
        $this->db->exec("UPDATE jobs SET options_json = '{\"dry_run\":true}', reviewed_at = '2026-01-05 00:00:00', review_source = 'manual', started_at = '2025-02-03 01:00:00' WHERE id = 78345");
        foreach (['"Dry run"', 'Reviewed', '"with errors"', '2025-02-03'] as $search) {
            $result = $this->repository->historyJobIds(new TaskHistoryFilter(search: $search, showReviewed: true));
            self::assertTrue($result->isSuccess());
            self::assertSame([78345], $result->getValue(), $search);
        }
    }

    public function testAQuotedPhraseDoesNotCrossStoredFields(): void
    {
        $this->db->exec("UPDATE jobs SET target_summary = 'unique ending', error_message = 'unique beginning' WHERE id = 78345");
        $result = $this->repository->historyJobIds(new TaskHistoryFilter(search: '"ending unique"', showReviewed: true));
        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    public function testEveryWordCanMatchADifferentFailedFile(): void
    {
        $this->db->exec("INSERT INTO runtime.job_files (job_id, media_file_id, status, raw_output) VALUES
            (78345, 0, 'failed', 'decoder problem'), (78345, 0, 'failed', 'container problem')");
        $this->listSeededJobFiles($this->db);
        $result = $this->repository->historyJobIds(new TaskHistoryFilter(search: 'decoder container', showReviewed: true));
        self::assertTrue($result->isSuccess());
        self::assertSame([78345], $result->getValue());
    }
}
