<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\NameMark;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Jobs\ReviewSource;
use App\Tasks\Jobs\TaskDashboardKind;
use App\Tasks\Jobs\TaskHistorySummary;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\System\FinishMediaServerReadsSystemTask;
use App\Tasks\System\UpdateLibraryStatisticsSystemTask;
use App\Tasks\User\Convert\ConvertToMp4;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use App\Web\Models\TaskDashboardDateRange;
use App\Web\Models\TaskFailureReasons;
use App\Web\Models\TaskJobActions;
use App\Web\Models\TaskRunLinks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\CheckedViewRenderer;

final class TaskDashboardContentViewTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    public function testFollowUpTargetsShowTheSummaryAndStartOnTheCardAndHistoryRow(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 5150,
            'task_key' => TaskKeys::of(FinishMediaServerReadsSystemTask::class),
            'status' => 'queued',
            'target_paths_json' => '["/library/Scrubs"]',
            'target_summary' => 'Jellyfin & Emby: 12 files in 1 title (Scrubs). Read 2 of 6.',
            'not_before' => '2026-10-16 22:04:00',
        ]));
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $html = $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [$job], 'activeJobs' => [$job], 'summary' => new TaskHistorySummary(['queued' => 1]),
            'dateFormatter' => new \App\Core\Utils\DateFormatter('iso', 'America/Los_Angeles'),
        ]);
        self::assertSame(2, substr_count($html, 'Jellyfin &amp; Emby: 12 files in 1 title (Scrubs). Read 2 of 6. Starts 2026-10-16 at 15:04'));
        self::assertStringNotContainsString('Jellyfin & Emby:', $html);
    }

    /**
     * Active Now shows every run that has not finished, each with a card of its own. A queued
     * watch scan the running scan takes in keeps its card, which names the scan it joins, and
     * the running scan's card still says how many folders it takes in. The count of active
     * runs counts both.
     */
    public function testAWatchScanTheRunningScanTakesInHasACardThatNamesTheScanItJoins(): void
    {
        $running = $this->createJob(5150, TaskKeys::scan('scan'), 'running', 40);
        $watch = $this->createJob(5151, TaskKeys::scan('scan'), 'queued', 0);
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $html = $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [],
            'activeJobs' => [$running, $watch],
            'scanIntake' => new \App\Tasks\Jobs\RunningScanIntake([5151 => [5150, 3]]),
            'summary' => new TaskHistorySummary(['running' => 1, 'queued' => 1]),
            'taskLabels' => [TaskKeys::scan('scan') => 'Library Scan'],
        ]);

        self::assertStringContainsString('id="td-active-job-5150"', $html);
        self::assertStringContainsString('id="td-active-job-5151"', $html);
        self::assertStringContainsString('2 active', $html);
        self::assertMatchesRegularExpression('/<span class="td-detail-label">Changes<\/span>\s*<span class="td-detail-value is-sentence">3 folders changed during the running scan<\/span>/', $html);
        $watchCard = substr($html, (int) strpos($html, 'id="td-active-job-5151"'));
        self::assertMatchesRegularExpression('/<span class="td-progress-elapsed">Joins Library Scan #5150<\/span>/', $watchCard);
        $runningCard = substr($html, (int) strpos($html, 'id="td-active-job-5150"'), (int) strpos($html, 'id="td-active-job-5151"') - (int) strpos($html, 'id="td-active-job-5150"'));
        self::assertStringNotContainsString('Joins', $runningCard);
    }

    /**
     * A running card's count under its results bar names the word it counts in, and its bar names
     * the count its first part shows, so the page moves "2,550 of 3,181 checked" and "20 of 40
     * processed" and the bar's parts with each push of the run. A run that reports by season or
     * title counts other things than the push's files, so its card keeps what the server drew.
     */
    public function testARunningCardNamesTheWordOfItsCountAndItsBarForThePage(): void
    {
        $scan = $this->createJob(5150, TaskKeys::scan('scan'), 'running', 12, 3181, 2550);
        $move = $this->createJob(5151, TaskKeys::of(MoveFiles::class), 'running', 50, 40, 20);
        $queued = $this->createJob(5152, TaskKeys::of(MoveFiles::class), 'queued', 0);
        $seasons = $this->createJob(5153, TaskKeys::of(MoveFiles::class), 'running', 50, 40, 20, reportUnit: ReportUnit::Season);
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $html = $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [],
            'activeJobs' => [$scan, $move, $queued, $seasons],
            'summary' => new TaskHistorySummary(['running' => 4]),
            'resultSnapshots' => [TaskKeys::scan('scan') => TaskResultSnapshot::forProfile(TaskResultProfile::System)],
        ]);

        $card = static function (int $id) use ($html): string {
            $start = (int) strpos($html, 'id="td-active-job-' . $id . '"');
            $end = strpos($html, 'id="td-active-job-' . ($id + 1) . '"');

            return substr($html, $start, $end === false ? null : $end - $start);
        };
        self::assertMatchesRegularExpression('/<span class="td-tally-summary" data-live-tally="checked"[^>]*><span class="td-summary-line">2,550 of 3,181 checked<\/span>/', $card(5150));
        self::assertStringContainsString('<div class="progress progress--sm" data-live-bar="none">', $card(5150));
        self::assertMatchesRegularExpression('/<span class="td-tally-summary" data-live-tally="processed"[^>]*><span class="td-summary-line">20 of 40 processed<\/span>/', $card(5151));
        self::assertStringContainsString('<div class="progress progress--sm" data-live-bar="changed">', $card(5151));
        // A run that has not counted yet has an empty bar, hidden until its first count arrives.
        self::assertStringContainsString('<div class="progress progress--sm" data-live-bar="changed" hidden><div class="progress__segment td-breakdown-ok" style="width: 0%"></div>', $card(5152));
        self::assertStringNotContainsString('data-live-tally', $card(5153));
        self::assertStringNotContainsString('data-live-bar', $card(5153));
    }

    /**
     * Each status filter but All leads with a status dot in its runs' color, as the history rows
     * under it do. The dot is the data tone, which has no ring, so a pressed filter does not
     * read as a radio button, and `chip--wash` gives every pressed filter, All too, the wash of a
     * button that is on, because no status color stands out on the accent fill. No filter draws its color
     * as an edge any more.
     */
    public function testEachStatusFilterButAllLeadsWithAStatusDot(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $html = $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [], 'activeJobs' => [], 'summary' => new TaskHistorySummary(['completed' => 2, 'failed' => 1]),
        ]);

        self::assertSame(1, preg_match_all('~<label class="chip chip--wash td-status-filter" for="td-status-all">\s*All~', $html));
        foreach (['running' => 'active', 'completed' => 'completed', 'completed_with_errors' => 'completed_with_errors', 'failed' => 'failed', 'canceled' => 'canceled'] as $tone => $filter) {
            self::assertMatchesRegularExpression(
                '~<label class="chip chip--wash td-status-filter td-is-' . $tone . '" for="td-status-' . $filter . '">\s*<span class="state-dot state-dot--data" aria-hidden="true"></span>~',
                $html,
            );
        }
        self::assertStringNotContainsString('chip--toned', $html);
    }

    /** @return iterable<string, array{int}> */
    public static function offeredPageSizes(): iterable
    {
        yield 'ten' => [10];
        yield 'twenty-five' => [25];
        yield 'two hundred fifty' => [250];
        yield 'five hundred' => [500];
    }

    /** The pager names the page size the history was listed at, for every size it offers. */
    #[DataProvider('offeredPageSizes')]
    public function testThePagerShowsThePageSizeTheHistoryWasListedAt(int $pageSize): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $html = $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [$this->createJob(5150, TaskKeys::scan('scan'), 'completed', 100)],
            'activeJobs' => [],
            'summary' => new TaskHistorySummary(['completed' => 1200]),
            'page' => 1,
            'pageSize' => $pageSize,
            'totalCount' => 1200,
            'totalPages' => (int) ceil(1200 / $pageSize),
        ]);

        self::assertMatchesRegularExpression('~1–' . $pageSize . ' of 1,200 tasks~', $html);
        self::assertStringContainsString('&quot;value&quot;:&quot;' . $pageSize . '&quot;', $html);
    }

    public function testHistoryPutsMonitorBeforeLogs(): void
    {
        $html = $this->renderHistory($this->createJob(5150, TaskKeys::scan('scan'), 'completed', 100));

        $monitor = strpos($html, 'hx-get="/partials/task-monitor/5150"');
        $logs = strpos($html, 'data-tooltip="No log output captured for this task"');
        self::assertNotFalse($monitor);
        self::assertNotFalse($logs);
        self::assertLessThan($logs, $monitor);
    }

    public function testTaskLabelAppearsOnActiveCardAndHistoryRow(): void
    {
        $job = $this->createJob(5150, TaskKeys::of(MoveFiles::class), 'running', 50);
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $html = $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [$job],
            'activeJobs' => [$job],
            'summary' => new TaskHistorySummary(['running' => 1]),
            'page' => 1,
            'pageSize' => 25,
            'totalCount' => 1,
            'totalPages' => 1,
            'status' => '',
            'source' => '',
            'search' => '',
            'taskLabels' => [TaskKeys::of(MoveFiles::class) => 'Move Files'],
        ]);

        self::assertStringContainsString('<h3 class="td-run-title">Move Files</h3>', $html);
        self::assertMatchesRegularExpression('/<div class="td-row-title">\s*Move Files/', $html);
    }

    public function testSearchAndFiltersOnlyReplaceHistoryResults(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        $html = $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [],
            'activeJobs' => [],
            'summary' => new TaskHistorySummary(),
            'page' => 1,
            'pageSize' => 25,
            'totalCount' => 0,
            'totalPages' => 1,
            'status' => '',
            'source' => '',
            'search' => '',
            'dateRange' => 'week',
            'resultSnapshots' => [],
        ]);

        self::assertStringContainsString('<div id="task-activity-content">', $html);
        self::assertStringNotContainsString('<form id="task-activity-content"', $html);
        self::assertStringContainsString('id="td-active-results"', $html);
        self::assertStringContainsString('id="td-history-results"', $html);
        self::assertSame(2, substr_count($html, 'hx-disinherit="*"'));
        self::assertStringContainsString('id="td-history-search"', $html);
        self::assertStringContainsString('aria-label="History range"', $html);
        self::assertStringContainsString('name="date_range"', $html);
        self::assertMatchesRegularExpression('/name="date_range"\s+value="week"\s+checked/', $html);
        self::assertStringContainsString('hx-target="#task-activity-content"', $html);
        self::assertStringContainsString('hx-target="#td-history-results"', $html);
        self::assertStringContainsString('hx-select="#td-history-results"', $html);
        self::assertStringNotContainsString('hx-select-oob="#td-history-results:outerHTML"', $html);
    }

    public function testDashboardPageUsesOnlyTheLayoutModalAnchors(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        $html = $renderer->render('pages/tasks/dashboard.php', [
            'taskDefinitions' => [],
            'csrfToken' => 'test-csrf',
            'mercureUrl' => '',
        ]);

        self::assertStringNotContainsString('id="task-log-modal-anchor"', $html);
        self::assertStringNotContainsString('id="ctx-dialog-anchor"', $html);
    }

    public function testDashboardPagePassesItsErrorFilterToTheLazyLoadedPanel(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        $html = $renderer->render('pages/tasks/dashboard.php', [
            'taskDefinitions' => [],
            'csrfToken' => 'test-csrf',
            'mercureUrl' => '',
            'dashboardStatus' => 'errors',
        ]);

        self::assertStringContainsString('hx-get="/partials/task-dashboard?status=errors&amp;date_range=all&amp;kind=all"', $html);
    }

    /** A plain visit opens with the choices this browser remembers, and names none itself. */
    public function testAPlainVisitOpensWithTheRememberedChoices(): void
    {
        self::assertMatchesRegularExpression(
            '~<div id="task-activity-content" data-live-morph\s+data-task-dashboard-remembered\s+hx-get="/partials/task-dashboard"~',
            $this->renderPage([]),
        );
    }

    /**
     * A link that names runs lists every range and kind, so no remembered choice hides one.
     *
     * @param array<string, int|string> $link
     */
    #[DataProvider('linksThatNameRuns')]
    public function testALinkThatNamesRunsIsNotNarrowedByTheRememberedChoices(array $link, string $query): void
    {
        $html = $this->renderPage($link);

        self::assertStringContainsString('hx-get="/partials/task-dashboard?' . $query . '"', $html);
        self::assertStringNotContainsString('data-task-dashboard-remembered', $html);
    }

    /** @return iterable<string, array{array<string, int|string>, string}> */
    public static function linksThatNameRuns(): iterable
    {
        yield 'the health alert' => [['dashboardStatus' => 'errors'], 'status=errors&amp;date_range=all&amp;kind=all'];
        yield 'the run a notification names' => [['dashboardJobId' => 41], 'date_range=all&amp;kind=all'];
        yield 'a status and a run' => [
            ['dashboardStatus' => 'failed', 'dashboardJobId' => 41],
            'status=failed&amp;date_range=all&amp;kind=all',
        ];
    }

    /** A link that names a range or a kind shows that one, and every one where it names none. */
    public function testALinkThatNamesARangeOrAKindIsNotNarrowedByTheRememberedChoices(): void
    {
        foreach ([
            'date_range=all&amp;kind=all' => ['dashboardRange' => TaskDashboardDateRange::All, 'dashboardKind' => TaskDashboardKind::All],
            'date_range=day&amp;kind=all' => ['dashboardRange' => TaskDashboardDateRange::Day],
            'date_range=all&amp;kind=system' => ['dashboardKind' => TaskDashboardKind::System],
            'status=errors&amp;date_range=all&amp;kind=user' => ['dashboardStatus' => 'errors', 'dashboardKind' => TaskDashboardKind::User],
        ] as $query => $link) {
            $html = $this->renderPage($link);
            self::assertStringContainsString('hx-get="/partials/task-dashboard?' . $query . '"', $html);
            self::assertStringNotContainsString('data-task-dashboard-remembered', $html);
        }
    }

    /** The five ranges and the kind remember a pick, and no other control does, Show All included. */
    public function testOnlyTheRangeAndTheKindAreRemembered(): void
    {
        $html = $this->renderHistory(
            $this->createJob(7012, 'remux', 'failed', 0),
            status: 'failed',
            summary: new TaskHistorySummary(['failed' => 1], ['failed' => 1], olderUnreviewed: 3),
        );

        $remember = 'data-action-change="task-dashboard.remember"';
        self::assertStringContainsString('>Show All</button>', $html);
        self::assertSame(8, substr_count($html, $remember));
        self::assertSame(5, preg_match_all('/<input [^>]*name="date_range"[^>]*' . preg_quote($remember, '/') . '/', $html));
        self::assertSame(3, preg_match_all('/<input [^>]*name="kind"[^>]*' . preg_quote($remember, '/') . '/', $html));
    }

    /** @param array<string, int|string|\BackedEnum> $link */
    private function renderPage(array $link): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('pages/tasks/dashboard.php', [
            'taskDefinitions' => [],
            'csrfToken' => 'test-csrf',
            'mercureUrl' => '',
        ] + $link);
    }

    /** The status row offers six named filters without the health alert's combined filter. */
    public function testStatusChipsNameSixFiltersInOrder(): void
    {
        $html = $this->renderHistory($this->createJob(7000, 'remux', 'completed', 100));
        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        $chips = $xpath->query('//*[@id="td-filter-chips"]/label');
        self::assertNotFalse($chips);
        $labels = [];
        foreach ($chips as $chip) {
            self::assertInstanceOf(\DOMElement::class, $chip);
            $labels[] = trim(preg_replace('/\s+\d[\d,]*\s*$/', '', $chip->textContent) ?? '');
        }
        self::assertSame(['All', 'Active', 'Completed', 'With errors', 'Failed', 'Canceled'], $labels);
        self::assertSame(0.0, $xpath->evaluate('count(//*[@id="td-filter-chips"]//*[@value="errors"])'));
    }

    /** The combined list highlights both error statuses and preserves its filter through refreshes. */
    public function testCombinedErrorFilterIncludesBothChipsWithoutCheckingARadio(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        $html = $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [],
            'activeJobs' => [],
            'summary' => new TaskHistorySummary(['failed' => 2, 'completed_with_errors' => 3], ['failed' => 2, 'completed_with_errors' => 3]),
            'page' => 1,
            'pageSize' => 25,
            'totalCount' => 5,
            'totalPages' => 1,
            'status' => 'errors',
            'source' => '',
            'search' => '',
            'resultSnapshots' => [],
        ]);

        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        self::assertSame(0.0, $xpath->evaluate('count(//*[@id="td-filter-chips"]//input[@checked])'));
        foreach (['completed_with_errors', 'failed'] as $status) {
            self::assertSame(1.0, $xpath->evaluate('count(//*[@id="td-filter-chips"]/input[@value="' . $status . '"]/following-sibling::*[1][self::label][contains(concat(" ", @class, " "), " is-active ")])'));
        }
        self::assertSame(2.0, $xpath->evaluate('count(//*[@id="td-filter-chips"]/label[contains(concat(" ", @class, " "), " is-active ")])'));
        self::assertStringContainsString('<input type="hidden" name="status" value="errors">', $html);
        self::assertStringContainsString('hx-select-oob="#td-filter-chips,#td-review-controls"', $html);
        self::assertStringContainsString('&quot;status&quot;:&quot;failed&quot;', $html);
    }

    public function testStatusPillsFormatThousands(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        $html = $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [],
            'activeJobs' => [],
            'summary' => new TaskHistorySummary(['failed' => 1200, 'completed_with_errors' => 35], ['failed' => 1200, 'completed_with_errors' => 35]),
            'page' => 1,
            'pageSize' => 25,
            'totalCount' => 1235,
            'totalPages' => 50,
            'status' => '',
            'source' => '',
            'search' => '',
            'resultSnapshots' => [],
        ]);

        self::assertMatchesRegularExpression('/All\s*<span class="chip__count">1,235<\/span>/', $html);
        self::assertMatchesRegularExpression('/Failed\s*<span class="chip__count">1,200<\/span>/', $html);
        self::assertMatchesRegularExpression('/With errors\s*<span class="chip__count">35<\/span>/', $html);
    }

    /**
     * Retry re-runs the job as it was launched, so it is refused where the launch would be.
     * The button keeps its place and carries the reason, and it loses its `hx-post`, so a
     * press is not a request the API answers with a refusal the reader never sees.
     *
     * The general setting alone decides it. A retry names no path here, and the launch is
     * what names the library when one path is the reason.
     */
    public function testRetryIsRefusedForAWritingJobWhileAccessIsReadOnly(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer->setGlobal('libraryReadOnly', true);

        $html = $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [$this->createJob(23080, 'remux', 'failed', 0)],
            'activeJobs' => [],
            'summary' => new TaskHistorySummary(),
            'page' => 1,
            'pageSize' => 25,
            'totalCount' => 1,
            'totalPages' => 1,
            'status' => '',
            'source' => '',
            'search' => '',
            'resultSnapshots' => [],
            'writingTasks' => ['remux' => true],
        ]);

        self::assertStringContainsString('data-tooltip="Library Access is read only"', $html);
        self::assertStringNotContainsString('hx-post="/ui/tasks/23080/retry"', $html);
    }

    /** A finder's failed run is retried exactly as it was, because it writes nothing. */
    public function testRetryStaysLiveForAJobThatWritesNothing(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer->setGlobal('libraryReadOnly', true);

        $html = $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [$this->createJob(23081, 'find', 'failed', 0)],
            'activeJobs' => [],
            'summary' => new TaskHistorySummary(),
            'page' => 1,
            'pageSize' => 25,
            'totalCount' => 1,
            'totalPages' => 1,
            'status' => '',
            'source' => '',
            'search' => '',
            'resultSnapshots' => [],
            'writingTasks' => ['find' => false],
        ]);

        self::assertStringContainsString('hx-post="/ui/tasks/23081/retry"', $html);
    }

    /**
     * A task this render has never heard of is treated as writing, which is the direction
     * that offers no button the launch would refuse and is what `TaskDefinition` itself
     * defaults to.
     */
    public function testAnUnknownTaskIsTreatedAsWriting(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer->setGlobal('libraryReadOnly', true);

        $html = $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [$this->createJob(23082, 'deleted-task', 'failed', 0)],
            'activeJobs' => [],
            'summary' => new TaskHistorySummary(),
            'page' => 1,
            'pageSize' => 25,
            'totalCount' => 1,
            'totalPages' => 1,
            'status' => '',
            'source' => '',
            'search' => '',
            'resultSnapshots' => [],
            'writingTasks' => [],
        ]);

        self::assertStringNotContainsString('hx-post="/ui/tasks/23082/retry"', $html);
    }

    /**
     * A run that completed with errors offers its failed files alone, on All and on the error
     * filters, with the body the task monitor's footer posts and the footer's answer toast.
     */
    public function testACompletedWithErrorsRowRetriesItsFailedFiles(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 23083, 'task_key' => 'remux', 'status' => 'completed_with_errors', 'result_failed' => 2, 'updated_at' => '2026-10-16 10:00:00']));

        foreach (['', 'errors'] as $status) {
            $button = $this->retryFailedFilesButton($this->renderHistory($job, status: $status));

            self::assertStringContainsString('data-tooltip="Retry failed files"', $button);
            self::assertStringContainsString('aria-label="Retry failed files"', $button);
            self::assertStringContainsString('hx-post="/ui/tasks/23083/retry"', $button);
            self::assertMatchesRegularExpression('/hx-vals=\'\{"failed":"1"\}\'/', $button);
            self::assertStringContainsString('hx-swap="none" hx-disabled-elt="this"', $button);
            self::assertStringContainsString('data-hx-after-request="task-monitor.retried"', $button);
        }
    }

    /** A failed run keeps its whole-task Retry, and a clean run offers neither. */
    public function testOnlyACompletedWithErrorsRowOffersRetryFailedFiles(): void
    {
        $failed = $this->renderHistory(self::assertSucceeded(TaskJob::fromRow(['id' => 23084, 'task_key' => 'remux', 'status' => 'failed', 'updated_at' => '2026-10-16 10:00:00'])));
        $completed = $this->renderHistory(self::assertSucceeded(TaskJob::fromRow(['id' => 23085, 'task_key' => 'remux', 'status' => 'completed', 'updated_at' => '2026-10-16 10:00:00'])));

        self::assertStringNotContainsString('Retry failed files', $failed);
        self::assertStringNotContainsString('"failed":"1"', $failed);
        self::assertStringContainsString('hx-post="/ui/tasks/23084/retry"', $failed);
        self::assertStringNotContainsString('/ui/tasks/23085/retry', $completed);
    }

    /**
     * A system task works on the library or on series, not on files, so its run that completed with
     * errors offers Run Again, the retry that fits it, and never Retry failed files, which found no
     * file to retry. Fetch Other Orders' next run asks only for the orders it still lacks.
     */
    public function testASystemTasksCompletedWithErrorsRowOffersRunAgainAndNoFailedFiles(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 23088, 'task_key' => '6e993606', 'status' => 'completed_with_errors', 'updated_at' => '2026-12-10 02:16:00']));

        $html = $this->renderHistory($job, systemTasks: ['6e993606' => true]);

        self::assertStringNotContainsString('Retry failed files', $html);
        self::assertStringNotContainsString('"failed":"1"', $html);
        if (preg_match('~<button\b[^>]*data-row-action="run-again"[^>]*>~', $html, $match) !== 1) {
            self::fail('No Run Again button rendered.');
        }
        self::assertStringContainsString('aria-label="Run Again"', $match[0]);
        self::assertStringContainsString('data-tooltip="Run Again"', $match[0]);
        self::assertStringContainsString('hx-post="/ui/tasks/23088/retry"', $match[0]);
        self::assertStringContainsString('data-hx-after-request="dashboard.retried"', $match[0]);
    }

    /** A Failed row's Retry answers with the dashboard's own toast, not the failed-files one. */
    public function testAFailedRowsRetryAnswersWithTheDashboardToast(): void
    {
        $html = $this->renderHistory(self::assertSucceeded(TaskJob::fromRow(['id' => 23087, 'task_key' => 'remux', 'status' => 'failed', 'updated_at' => '2026-10-16 10:00:00'])));

        if (preg_match('~<button\b[^>]*hx-post="/ui/tasks/23087/retry"[^>]*>~', $html, $match) !== 1) {
            self::fail('No Retry button rendered.');
        }
        self::assertStringContainsString('hx-swap="none" hx-disabled-elt="this"', $match[0]);
        self::assertStringContainsString('data-hx-after-request="dashboard.retried"', $match[0]);
        self::assertStringNotContainsString('task-monitor.retried', $match[0]);
    }

    /** Retry failed files is refused where the Failed row's Retry is, and keeps its place. */
    public function testRetryFailedFilesIsRefusedForAWritingJobWhileAccessIsReadOnly(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer->setGlobal('libraryReadOnly', true);
        $render = static fn(string $taskKey, bool $writes): string => $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [self::assertSucceeded(TaskJob::fromRow(['id' => 23086, 'task_key' => $taskKey, 'status' => 'completed_with_errors', 'updated_at' => '2026-10-16 10:00:00']))],
            'activeJobs' => [],
            'summary' => new TaskHistorySummary(['completed_with_errors' => 1]),
            'page' => 1,
            'pageSize' => 25,
            'totalCount' => 1,
            'totalPages' => 1,
            'status' => '',
            'source' => '',
            'search' => '',
            'resultSnapshots' => [],
            'writingTasks' => [$taskKey => $writes],
        ]);

        $refused = $this->retryFailedFilesButton($render('remux', true));
        self::assertStringContainsString('disabled', $refused);
        self::assertStringContainsString('is-inert', $refused);
        self::assertStringContainsString('data-tooltip="Library Access is read only"', $refused);
        self::assertStringNotContainsString('hx-post', $refused);

        self::assertStringContainsString('hx-post="/ui/tasks/23086/retry"', $this->retryFailedFilesButton($render('find', false)));
    }

    /** The opening tag of the row's Retry failed files button, which the test requires to exist. */
    private function retryFailedFilesButton(string $html): string
    {
        if (preg_match('/<button\b[^>]*aria-label="Retry failed files"[^>]*>/', $html, $match) !== 1) {
            self::fail('No Retry failed files button rendered.');
        }

        return $match[0];
    }

    /**
     * A completed run that reached no file because every one was busy reads Nothing done in
     * the warning tone and offers its deferred files. A run that also processed files keeps
     * Completed and still offers them.
     */
    public function testARunThatDeferredEveryFileSaysNothingDoneAndRetriesThem(): void
    {
        $html = $this->renderHistory(self::assertSucceeded(TaskJob::fromRow(['id' => 23088, 'task_key' => 'remux', 'status' => 'completed', 'result_total' => 3, 'result_skipped' => 3, 'result_deferred' => 3, 'updated_at' => '2026-10-16 10:00:00'])));

        self::assertMatchesRegularExpression('~class="td-row td-is-nothing-done td-is-completed"~', $html);
        self::assertStringContainsString('<span class="td-row-status-text">Nothing done</span>', $html);
        $button = $this->retryDeferredFilesButton($html);
        self::assertStringContainsString('hx-post="/ui/tasks/23088/retry"', $button);
        self::assertMatchesRegularExpression('/hx-vals=\'\{"deferred":"1"\}\'/', $button);
        self::assertStringContainsString('data-hx-after-request="task-monitor.retried"', $button);

        $partial = $this->renderHistory(self::assertSucceeded(TaskJob::fromRow(['id' => 23089, 'task_key' => 'remux', 'status' => 'completed', 'result_total' => 5, 'result_evaluated' => 3, 'result_skipped' => 2, 'result_deferred' => 2, 'updated_at' => '2026-10-16 10:00:00'])));
        self::assertStringNotContainsString('td-is-nothing-done', $partial);
        self::assertStringContainsString('<span class="td-row-status-text">Completed</span>', $partial);
        self::assertStringContainsString('hx-post="/ui/tasks/23089/retry"', $this->retryDeferredFilesButton($partial));

        $clean = $this->renderHistory(self::assertSucceeded(TaskJob::fromRow(['id' => 23090, 'task_key' => 'remux', 'status' => 'completed', 'result_total' => 5, 'result_evaluated' => 5, 'updated_at' => '2026-10-16 10:00:00'])));
        self::assertStringNotContainsString('Retry deferred files', $clean);
    }

    /**
     * A canceled run offers Run Again, the whole task on the same files and options, as a failed
     * run does, until a later task retries it, when the row links that task instead.
     */
    public function testACanceledRowOffersRunAgainUntilItIsRetried(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 9915, 'task_key' => 'remux', 'status' => 'canceled', 'updated_at' => '2026-12-18 10:00:00']));

        $html = $this->renderHistory($job);
        if (preg_match('~<button\b[^>]*data-row-action="run-again"[^>]*>~', $html, $match) !== 1) {
            self::fail('A canceled row offers no Run Again.');
        }
        self::assertStringContainsString('hx-post="/ui/tasks/9915/retry"', $match[0]);
        self::assertStringNotContainsString('hx-vals', $match[0]);
        self::assertStringContainsString('data-tooltip="Run Again"', $match[0]);
        self::assertStringContainsString('data-hx-after-request="dashboard.retried"', $match[0]);

        $retried = $this->renderHistory($job, runLinks: new TaskRunLinks([9915 => [9920]]));
        self::assertStringNotContainsString('data-row-action="run-again"', $retried);
        self::assertMatchesRegularExpression('/Retried as <button[^>]*data-job-id="9920">#9920<\/button>/', $retried);
    }

    /**
     * A run that Run Again started from says it ran again as the new run, and its Reviewed badge
     * says so too, while a run that Retry Failed or Retry Blocked started from says it was retried.
     * A run with both says the words of its newest one, which its row links.
     */
    public function testARowRunAgainStartedFromSaysItRanAgain(): void
    {
        $source = $this->reviewedJob(9930, ReviewSource::Retry);

        $ranAgain = $this->renderHistory($source, runLinks: new TaskRunLinks([9930 => [9933]], ranAgain: [9933]));
        self::assertMatchesRegularExpression('/<span class="td-row-link">Ran again as <button[^>]*data-job-id="9933">#9933<\/button><\/span>/', $ranAgain);
        self::assertStringNotContainsString('Retried as', $ranAgain);
        self::assertStringContainsString('data-tooltip="Reviewed when it was run again as #9933"', $ranAgain);

        $retriedLast = $this->renderHistory($source, runLinks: new TaskRunLinks([9930 => [9935, 9933]], ranAgain: [9933]));
        self::assertMatchesRegularExpression('/<span class="td-row-link">Retried as <button[^>]*data-job-id="9935">#9935<\/button><\/span>/', $retriedLast);
        self::assertStringNotContainsString('Ran again as', $retriedLast);
        self::assertStringContainsString('data-tooltip="Reviewed when it was run again as #9933"', $retriedLast);

        $ranAgainLast = $this->renderHistory($source, runLinks: new TaskRunLinks([9930 => [9935, 9933]], ranAgain: [9935]));
        self::assertMatchesRegularExpression('/<span class="td-row-link">Ran again as <button[^>]*data-job-id="9935">#9935<\/button><\/span>/', $ranAgainLast);
        self::assertStringContainsString('data-tooltip="Reviewed when it was retried as #9933"', $ranAgainLast);
    }

    /**
     * A run's sentence carries the names it writes in their mark, as a run that stopped at its
     * start stores them, so the row sets them as names and shows no mark of its own.
     */
    public function testARowsSentenceSetsTheNamesItWritesAsNames(): void
    {
        $sentence = "Tesseract's English model is not installed, and every file of this run needs it, so the run stopped before its first file. " . NameMark::fromStars('Press *Install* beside *Tesseract* on *Settings → Media Tools*.');
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 9918, 'task_key' => 'remux', 'status' => 'failed', 'error_message' => $sentence, 'updated_at' => '2026-12-18 10:00:00']));

        $html = $this->renderHistory($job);

        self::assertStringContainsString('<span class="option-name">Install</span>', $html);
        self::assertStringContainsString('<span class="option-name">Tesseract</span>', $html);
        self::assertStringNotContainsString(NameMark::OPEN, $html);
        self::assertStringNotContainsString(NameMark::CLOSE, $html);
    }

    /**
     * A canceled or finished run with blocked files offers to run the task again on them alone,
     * with their count, and a run that a later task retries, or that has none, does not.
     */
    public function testARowWithBlockedFilesOffersRetryBlocked(): void
    {
        foreach (['canceled', 'completed', 'completed_with_errors'] as $status) {
            $job = self::assertSucceeded(TaskJob::fromRow(['id' => 9916, 'task_key' => 'remux', 'status' => $status, 'updated_at' => '2026-12-18 10:00:00']));
            $html = $this->renderHistory($job, jobActions: new TaskJobActions([], [], blockedFiles: [9916 => 1328]));
            if (preg_match('~<button\b[^>]*data-row-action="retry-blocked"[^>]*>~', $html, $match) !== 1) {
                self::fail('A ' . $status . ' row with blocked files offers no Retry Blocked.');
            }
            self::assertStringContainsString('data-tooltip="Retry 1,328 blocked files"', $match[0]);
            self::assertStringContainsString('aria-label="Retry 1,328 blocked files"', $match[0]);
            self::assertStringContainsString('hx-post="/ui/tasks/9916/retry"', $match[0]);
            self::assertMatchesRegularExpression('/hx-vals=\'\{"blocked":"1"\}\'/', $match[0]);
            self::assertStringContainsString('data-hx-after-request="task-monitor.retried"', $match[0]);
        }

        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 9917, 'task_key' => 'remux', 'status' => 'completed', 'updated_at' => '2026-12-18 10:00:00']));
        self::assertStringNotContainsString('retry-blocked', $this->renderHistory($job));
        self::assertStringNotContainsString('retry-blocked', $this->renderHistory($job, runLinks: new TaskRunLinks([9917 => [9921]]), jobActions: new TaskJobActions([], [], blockedFiles: [9917 => 4])));
    }

    /**
     * A task that runs its deferred files again itself, in the run that waits for them, offers no
     * Retry Deferred Files button, because the button would only start another run that finds the
     * same wait.
     */
    public function testATaskThatRetriesItsDeferredFilesItselfOffersNoRetryDeferredFiles(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 23092, 'task_key' => 'remux', 'status' => 'completed', 'result_total' => 5, 'result_evaluated' => 3, 'result_skipped' => 2, 'result_deferred' => 2, 'updated_at' => '2026-10-16 10:00:00']));

        self::assertStringContainsString('hx-post="/ui/tasks/23092/retry"', $this->retryDeferredFilesButton($this->renderHistory($job)));
        self::assertStringNotContainsString('Retry deferred files', $this->renderHistory($job, selfRetryingTasks: ['remux']));
    }

    /**
     * A run that went back to the queue to wait has started before, and its row says what it
     * waits for and when it looks again above its folder, where a queued run that never started
     * shows no line.
     */
    public function testARunThatWaitsInTheQueueSaysWhatItWaitsFor(): void
    {
        $line = 'The Voice (2011) waits for S26E13, which is still being written. Tabularr asks Sonarr to rescan it once it is done. This run looks again at 6:18 PM.';
        $row = ['id' => 23094, 'task_key' => 'remux', 'status' => 'queued', 'not_before' => '2026-10-16 10:05:00', 'target_paths_json' => json_encode(['/tv/The Voice (2011)']), 'latest_log_line' => $line, 'updated_at' => '2026-10-16 10:00:00'];

        $waiting = $this->renderHistory(self::assertSucceeded(TaskJob::fromRow([...$row, 'started_at' => '2026-10-16 09:59:00'])));
        self::assertStringContainsString(htmlspecialchars($line, ENT_QUOTES), $waiting);
        self::assertStringContainsString('td-path-stack', $waiting, 'Its folder follows the line.');

        self::assertStringNotContainsString(htmlspecialchars($line, ENT_QUOTES), $this->renderHistory(self::assertSucceeded(TaskJob::fromRow($row))));
    }

    /** A task that looks at its busy files again by itself has not stopped short, so its run is never Nothing done. */
    public function testATaskThatRetriesItsDeferredFilesItselfIsNeverNothingDone(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 23093, 'task_key' => 'remux', 'status' => 'completed', 'result_total' => 3, 'result_skipped' => 3, 'result_deferred' => 3, 'updated_at' => '2026-10-16 10:00:00']));

        $html = $this->renderHistory($job, selfRetryingTasks: ['remux']);
        self::assertStringNotContainsString('td-is-nothing-done', $html);
        self::assertStringContainsString('<span class="td-row-status-text">Completed</span>', $html);
        self::assertStringContainsString('td-is-nothing-done', $this->renderHistory($job));
    }

    /**
     * A finished run whose deferred files wait for their Detailed MediaInfo offers Read Detailed
     * MediaInfo and Run Again in its row, which its menu lists, and a run whose deferred files
     * wait for something else does not.
     */
    public function testARunWhoseFilesWaitForDetailedMediaInfoOffersToReadItAndRunAgain(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 23091, 'task_key' => 'remux', 'status' => 'completed', 'result_total' => 3, 'result_skipped' => 3, 'result_deferred' => 3, 'updated_at' => '2026-10-16 10:00:00']));
        $html = $this->renderHistory($job, jobActions: new TaskJobActions([], [], detailedWaits: [23091 => 2]));

        if (preg_match('/<button\b[^>]*data-row-action="read-detailed-retry"[^>]*>/', $html, $match) !== 1) {
            self::fail('No Read Detailed MediaInfo and Run Again button rendered.');
        }
        self::assertStringContainsString('hx-post="/ui/tasks/23091/retry"', $match[0]);
        self::assertMatchesRegularExpression('/hx-vals=\'\{"detailed":"1"\}\'/', $match[0]);
        self::assertStringContainsString('aria-label="Read Detailed MediaInfo and Run Again"', $match[0]);
        self::assertStringContainsString('data-hx-after-request="task-monitor.retried"', $match[0]);
        self::assertStringNotContainsString('read-detailed-retry', $this->renderHistory($job));
    }

    /** The opening tag of the row's Retry deferred files button, which the test requires to exist. */
    private function retryDeferredFilesButton(string $html): string
    {
        if (preg_match('/<button\b[^>]*aria-label="Retry deferred files"[^>]*>/', $html, $match) !== 1) {
            self::fail('No Retry deferred files button rendered.');
        }

        return $match[0];
    }

    public function testRunningJobRendersStableLiveUpdateTargets(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $job = $this->createJob(20444, TaskKeys::scan('scan'), 'running', 37);

        $html = $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [$job],
            'activeJobs' => [$job],
            'summary' => new TaskHistorySummary(['running' => 1]),
            'page' => 1,
            'pageSize' => 25,
            'totalCount' => 1,
            'totalPages' => 1,
            'status' => '',
            'source' => '',
            'search' => '',
            'resultSnapshots' => [TaskKeys::scan('scan') => TaskResultSnapshot::forProfile(TaskResultProfile::System)],
        ]);

        self::assertStringContainsString('id="td-active-job-20444"', $html);
        self::assertStringContainsString('id="td-history-job-20444"', $html);
        self::assertStringContainsString('data-task-progress-fill', $html);
        self::assertStringContainsString('style="width: 37%"', $html);
        self::assertStringContainsString('>37% complete</span>', $html);
        self::assertStringContainsString(' elapsed</span>', $html);
        // The card carries how long the run has run, which the browser counts on from every second.
        self::assertSame(1, preg_match('/data-task-elapsed-seconds="(\d+)"/', $html, $seconds));
        self::assertEqualsWithDelta(time() - (int) strtotime('2026-07-15T13:27:37Z'), (int) ($seconds[1] ?? -1), 5);
        self::assertStringNotContainsString(' left</span>', $html);
        self::assertStringContainsString('id="task-dashboard-pagination"', $html);
        self::assertStringContainsString('1–1 of 1 task', $html);
        self::assertStringContainsString('Tasks Per Page', $html);
        self::assertStringContainsString('Page 1 of 1', $html);
    }

    /**
     * A System-profile task (no per-item accounting) that completed successfully
     * must render a full accent bar, not the neutral "empty" track that
     * item-accounting tasks get when they find nothing.
     */
    public function testCompletedSystemTaskShowsAccentBarNotEmptyTrack(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        $job = $this->createJob(20443, TaskKeys::of(UpdateLibraryStatisticsSystemTask::class), 'completed', 100);

        $html = $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [$job],
            'activeJobs' => [],
            'summary' => new TaskHistorySummary(),
            'page' => 1,
            'pageSize' => 25,
            'totalCount' => 1,
            'totalPages' => 1,
            'status' => '',
            'source' => '',
            'search' => '',
            'resultSnapshots' => [TaskKeys::of(UpdateLibraryStatisticsSystemTask::class) => TaskResultSnapshot::forProfile(TaskResultProfile::System)],
        ]);

        // Completed system run: full-width accent segment, never the gray empty track.
        self::assertStringContainsString('td-breakdown-ok', $html);
        self::assertStringNotContainsString('td-breakdown-none', $html);
        // Still labeled Completed (with duration, no per-item tally).
        self::assertStringContainsString('>Completed</span>', $html);
    }

    /**
     * Regression: a completed System-profile task that DID discover files (e.g.
     * Scan & Update walking 600k files) used to fall through to the
     * general breakdown path, where the System profile contributes 0 to the
     * "positive" segment. So every discovered item became "neutral" and the bar
     * rendered 100% gray despite the run being marked Completed. A system task's
     * success is not a per-item tally, so a completed run is a full accent bar
     * regardless of how many files it touched.
     */
    public function testCompletedSystemTaskWithDiscoveredFilesShowsAccentBarNotNeutral(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        $job = $this->createJob(23186, TaskKeys::scan('scan-and-update'), 'completed', 100, resultTotal: 684195, resultEvaluated: 684195);

        $html = $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [$job],
            'activeJobs' => [],
            'summary' => new TaskHistorySummary(),
            'page' => 1,
            'pageSize' => 25,
            'totalCount' => 1,
            'totalPages' => 1,
            'status' => '',
            'source' => '',
            'search' => '',
            'resultSnapshots' => [TaskKeys::scan('scan-and-update') => TaskResultSnapshot::forProfile(TaskResultProfile::System)],
        ]);

        // Full-width accent segment; no neutral segment swallowing the discovery count.
        self::assertStringContainsString('td-breakdown-ok', $html);
        self::assertStringNotContainsString('td-breakdown-neutral', $html);
        self::assertStringNotContainsString('td-breakdown-none', $html);
        self::assertStringContainsString('>Completed</span>', $html);
    }

    /**
     * A failed System-profile task that discovered files must NOT get the green
     * accent bar. Only completed/completed_with_errors counts as success. It
     * falls through to the per-item path, which for a System profile renders the
     * discovered items as a neutral bar (no positive segment). The general path
     * still emits a 0%-width td-breakdown-ok segment, so the meaningful check is
     * that the run is labeled Failed and the bar is neutral, not full-accent.
     */
    public function testFailedSystemTaskWithDiscoveredFilesDoesNotShowAccentBar(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        $job = $this->createJob(23074, TaskKeys::scan('scan-and-update'), 'failed', 0, resultTotal: 12, resultEvaluated: 12);

        $html = $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [$job],
            'activeJobs' => [],
            'summary' => new TaskHistorySummary(),
            'page' => 1,
            'pageSize' => 25,
            'totalCount' => 1,
            'totalPages' => 1,
            'status' => '',
            'source' => '',
            'search' => '',
            'resultSnapshots' => [TaskKeys::scan('scan-and-update') => TaskResultSnapshot::forProfile(TaskResultProfile::System)],
        ]);

        self::assertStringContainsString('>Failed</span>', $html);
        // No full-width accent segment. The success shortcut only fires for
        // completed/completed_with_errors, so a failed run keeps the neutral bar.
        self::assertStringNotContainsString('td-breakdown-ok" style="width: 100%', $html);
        self::assertStringContainsString('td-breakdown-neutral', $html);
    }

    /**
     * The copy button hands over the WHOLE error, not the row's 120 visible characters.
     *
     * It shipped `disabled` with a "(stub)" tooltip. A control that looks like an answer
     * to "what went wrong here?" and does nothing. The row truncates because it has one
     * line to work with; the clipboard has no such limit, and the tail it would drop is
     * where a long message says what actually failed.
     */
    public function testTheFailedRowCopiesTheWholeErrorMessage(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $error = 'Library scan failed: [LibraryScanner] Nothing to scan — none of these paths exist: '
            . '/srv/library/movies, /srv/library/tv, /srv/library/music, /srv/library/anime "quoted" & ampersand';

        $html = $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [$this->createJob(23075, TaskKeys::scan('scan-and-update'), 'failed', 0, errorMessage: $error)],
            'activeJobs' => [],
            'summary' => new TaskHistorySummary(),
            'page' => 1,
            'pageSize' => 25,
            'totalCount' => 1,
            'totalPages' => 1,
            'status' => '',
            'source' => '',
            'search' => '',
            'resultSnapshots' => [],
        ]);

        self::assertStringNotContainsString('Copy error (stub)', $html);
        self::assertStringNotContainsString('<button class="btn btn--icon btn--xs btn--quiet" type="button" disabled', $html);
        self::assertStringContainsString('data-action="clipboard.copy"', $html);
        // The visible line is truncated; the clipboard payload is not. Both the ampersand
        // and the quotes have to survive the attribute intact.
        //
        // The payload used to be JSON, because it sat inside a JavaScript string inside an
        // HTML attribute and had to survive being read as both. It is now the text itself in
        // a data attribute, so HTML escaping is the whole of it: neither character can end
        // the attribute it sits in, and the DOM hands the reader back what was written.
        self::assertStringContainsString('…', $html);
        self::assertStringContainsString('&quot;quoted&quot; &amp; ampersand">', $html);
    }

    /**
     * A catch-up run is a make-up for a schedule missed while the app was down, so it
     * starts at whatever hour the app came back. An hour nothing is scheduled for. It is
     * the one trigger a user cannot account for from the clock, so it is the one that
     * says what it is, on the card and in the history row.
     */
    public function testACatchUpRunIsBadgedOnBothTheCardAndTheHistoryRow(): void
    {
        $job = $this->createJob(30111, TaskKeys::scan('scan'), 'running', 12, triggerSource: 'schedule-catchup');

        $html = $this->renderDashboard($job);

        self::assertSame(
            2,
            substr_count($html, '>Catch-up</span>'),
            'The catch-up badge belongs on the active card AND the history row.',
        );
    }

    /**
     * The control. An ordinary scheduled run explains itself by landing on its own
     * cadence, so it must NOT wear the badge. Otherwise the badge says nothing.
     */
    public function testAnOrdinaryScheduledRunIsNotBadgedAsCatchUp(): void
    {
        $job = $this->createJob(30112, TaskKeys::scan('scan'), 'running', 12, triggerSource: 'schedule');

        self::assertStringNotContainsString('Catch-up', $this->renderDashboard($job));
    }

    /** A dry run says so beside its name, on the active card and in the history row. */
    public function testADryRunIsBadgedOnBothTheCardAndTheHistoryRow(): void
    {
        $job = $this->createJob(30113, TaskKeys::of(ConvertToMp4::class), 'running', 12, options: ['dry_run' => true]);

        self::assertSame(2, substr_count($this->renderDashboard($job), 'This run reported what it would do'));
    }

    public function testALiveRunCarriesNoDryRunBadge(): void
    {
        $job = $this->createJob(30114, TaskKeys::of(ConvertToMp4::class), 'running', 12, options: ['dry_run' => false]);

        self::assertStringNotContainsString('This run reported what it would do', $this->renderDashboard($job));
    }

    /**
     * The kind filter is a row of three grouped buttons of which one is on, drawn with the shared
     * segmented control, and each reloads the whole content, so the status pill counts follow it.
     */
    public function testTheKindFilterIsASegmentedControlThatReloadsTheWholeContent(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $render = static fn(TaskDashboardKind $kind): string => $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [],
            'activeJobs' => [],
            'summary' => new TaskHistorySummary(),
            'status' => '',
            'source' => '',
            'search' => '',
            'kind' => $kind,
        ]);

        $html = $render(TaskDashboardKind::System);
        self::assertStringNotContainsString('td-history-kind', $html, 'The search field carries no kind menu.');
        if (preg_match('/<div class="segmented-control segmented-control--sm td-kind-options" role="group" aria-label="Task Kind">(.*?)<\/div>/s', $html, $group) !== 1) {
            self::fail('The toolbar has no Task Kind buttons.');
        }
        self::assertSame(3, preg_match_all('/<input type="radio" class="segmented-control__input"[^>]*name="kind"/', $group[1]));
        foreach (TaskDashboardKind::cases() as $option) {
            if (preg_match('/<input type="radio" class="segmented-control__input" id="td-kind-' . $option->value . '"[^>]*>/', $group[1], $input) !== 1) {
                self::fail('There is no ' . $option->label() . ' button.');
            }
            self::assertStringContainsString('value="' . $option->value . '"', $input[0]);
            self::assertStringContainsString('hx-target="#task-activity-content"', $input[0]);
            self::assertSame($option === TaskDashboardKind::System, preg_match('/\schecked\s/', $input[0]) === 1, $option->label() . ' is on only when it is the kind shown.');
            self::assertStringContainsString('<label class="segmented-control__item" for="td-kind-' . $option->value . '">' . $option->label() . '</label>', $group[1]);
        }
    }

    /**
     * An Active Now card keeps its Log row before the run has written a line, so the first line a
     * live event brings has a place to go, and the rows below it do not move down when it arrives.
     */
    public function testAnActiveCardKeepsItsLogRowBeforeTheFirstLine(): void
    {
        $html = $this->renderDashboard($this->createJob(30115, 'library_scan', 'running', 4));

        if (preg_match('/<div id="td-active-job-30115".*?<span class="td-detail-label">Log<\/span>\s*<span class="td-detail-value is-log"\s*>(.*?)<\/span>/s', $html, $log) !== 1) {
            self::fail('The card has no Log row.');
        }
        self::assertSame('', $log[1]);
    }

    /** The bulk bar is the one Staged files pins, under the pager, and it can clear the selection. */
    public function testTheBulkBarIsTheSharedPinnedOneUnderThePager(): void
    {
        $html = $this->renderDashboard($this->createJob(30115, TaskKeys::of(ConvertToMp4::class), 'completed', 12));

        self::assertMatchesRegularExpression('/id="task-dashboard-pagination".*<div class="bulk-bar" id="td-bulk-bar" data-toast-host hidden\s/s', $html);
        self::assertStringContainsString('<button class="btn" type="button" data-action="dashboard.clear">Clear</button>', $html);
    }

    /**
     * The status overrides render hidden, and only an unfinished run's checkbox carries the
     * mark the bulk bar reads to show them.
     */
    #[DataProvider('overrideRows')]
    public function testOnlyAnUnfinishedRowOffersTheStatusOverrides(string $status, bool $unfinished): void
    {
        $html = $this->renderHistory($this->createJob(30116, TaskKeys::of(ConvertToMp4::class), $status, 12));

        self::assertSame($unfinished, preg_match('/class="td-row-checkbox" data-job-id="30116"[^>]*\sdata-unfinished="1"/', $html) === 1);
        foreach (['completed' => 'Mark Completed', 'failed' => 'Mark Failed', 'canceled' => 'Mark Canceled'] as $value => $label) {
            self::assertMatchesRegularExpression(
                '#data-action="dashboard\.bulk-status" data-status="' . $value . '" hidden>\s*<i class="[^"]+"></i> ' . $label . '\s*</button>#',
                $html,
            );
        }
    }

    /** @return array<string, array{string, bool}> */
    public static function overrideRows(): array
    {
        return [
            'queued' => ['queued', true],
            'starting' => ['starting', true],
            'running' => ['running', true],
            'completed' => ['completed', false],
            'completed with errors' => ['completed_with_errors', false],
            'failed' => ['failed', false],
            'canceled' => ['canceled', false],
        ];
    }

    /** Renders the dashboard with one job shown both as an active card and in history. */
    private function renderDashboard(TaskJob $job): string
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        return $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [$job],
            'activeJobs' => [$job],
            'summary' => new TaskHistorySummary(['running' => 1]),
            'page' => 1,
            'pageSize' => 25,
            'totalCount' => 1,
            'totalPages' => 1,
            'status' => '',
            'source' => '',
            'search' => '',
            'resultSnapshots' => [$job->taskKey => TaskResultSnapshot::forProfile(TaskResultProfile::System)],
        ]);
    }

    /**
     * A run that FINISHED and still needs attention has to say so on the row, not only
     * in a log modal someone has to open. The library scan is why: on TrueNAS, a library
     * root it could not enter produced a history row reading "Completed" beside a full
     * green bar.
     *
     * The signal is `error_message` on a non-failed job, which markFinished() writes only
     * for a run the worker closed at warning level.
     */
    public function testAFinishedRunThatNeedsAttentionShowsItsSentenceOnTheRow(): void
    {
        $sentence = 'Completed, but 1 directory could not be read (check ownership/permissions): /srv/library/media.';
        $html = $this->renderHistory($this->createJob(
            id: 5150,
            taskKey: TaskKeys::scan('scan'),
            status: 'completed',
            percent: 100,
            errorMessage: $sentence,
        ));

        self::assertStringContainsString('inline-status inline-status--sm inline-status--warning inline-status--two-lines td-row-notice', $html);
        self::assertStringNotContainsString('callout', $html);
        self::assertStringContainsString('1 directory could not be read', $html);
        // Warning, not danger: nothing failed, and the error styling would put the run
        // back in the bucket it deliberately is not in.
        self::assertStringNotContainsString('td-row-error', $html);
    }

    /**
     * A run's sentence shows in at most two lines on its row, whatever task wrote it and however
     * long it is, and the row keeps the whole sentence for its tooltip, as Run Info shows it. A
     * finished run's sentence is a notice, and a failed run's is the error line, and both carry a
     * class whose rule clamps it to two lines.
     */
    public function testEveryRunsSentenceShowsInAtMostTwoLinesWithTheWholeTextKept(): void
    {
        $sentence = trim(str_repeat('The title folder "A Title of an Ordinary Length (2019)" keeps its name. ', 60));
        $notice = $this->renderHistory($this->createJob(id: 5160, taskKey: TaskKeys::scan('scan'), status: 'completed_with_errors', percent: 100, errorMessage: $sentence));
        $error = $this->renderHistory($this->createJob(id: 5161, taskKey: TaskKeys::scan('scan'), status: 'failed', percent: 100, errorMessage: $sentence));

        self::assertStringContainsString('inline-status--two-lines td-row-notice" data-tooltip="' . htmlspecialchars($sentence, ENT_QUOTES) . '"', $notice);
        self::assertStringContainsString('<span class="td-row-error-text" title="' . htmlspecialchars($sentence, ENT_QUOTES) . '"', $error);
        self::assertStringContainsString('data-copy-text="' . htmlspecialchars($sentence, ENT_QUOTES) . '"', $error);

        $css = static fn(string $file): string => (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/' . $file);
        foreach (['inline-status.css' => '.inline-status--two-lines > .inline-status__text', 'task-dashboard.css' => '.td-row-error-text'] as $file => $selector) {
            self::assertMatchesRegularExpression('/' . preg_quote($selector, '/') . ' \{[^}]*-webkit-line-clamp: 2;[^}]*\bline-clamp: 2;/', $css($file), $selector);
        }
    }

    /** The ordinary completed run carries no message, and the row stays quiet. */
    public function testAnOrdinaryCompletedRunShowsNoNotice(): void
    {
        $html = $this->renderHistory($this->createJob(5151, TaskKeys::scan('scan'), 'completed', 100));

        self::assertStringNotContainsString('td-row-notice', $html);
    }

    /** A run in steps counts no files, so its result is the status again, which the row leaves out. */
    public function testAResultThatRepeatsTheStatusIsLeftOut(): void
    {
        self::assertStringNotContainsString('td-summary-line', $this->renderHistory($this->createJob(5153, TaskKeys::scan('scan'), 'completed', 100)));
        self::assertStringContainsString('td-summary-line">40% complete', $this->renderHistory($this->createJob(5154, TaskKeys::scan('scan'), 'running', 40)));
    }

    /** A canceled run's message only repeats the status pill, so it is not a notice. */
    public function testACanceledRunDoesNotRepeatItselfAsANotice(): void
    {
        $html = $this->renderHistory($this->createJob(
            id: 5152,
            taskKey: TaskKeys::scan('scan'),
            status: 'canceled',
            percent: 100,
            errorMessage: 'Canceled by user.',
        ));

        self::assertStringNotContainsString('td-row-notice', $html);
    }

    /**
     * @param list<string> $selfRetryingTasks
     * @param array<string, bool> $systemTasks
     */
    private function renderHistory(
        TaskJob $job,
        string $status = '',
        ?TaskHistorySummary $summary = null,
        bool $showReviewed = false,
        int $totalCount = 1,
        ?TaskRunLinks $runLinks = null,
        ?TaskFailureReasons $failureReasons = null,
        ?TaskJobActions $jobActions = null,
        array $selfRetryingTasks = [],
        array $systemTasks = [],
    ): string {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        return $renderer->render('partials/task-dashboard-content.php', [
            ...($jobActions !== null ? ['jobActions' => $jobActions] : []),
            'systemTasks' => $systemTasks,
            'selfRetryingTasks' => $selfRetryingTasks,
            'jobs'           => [$job],
            'activeJobs'     => [],
            'summary'        => $summary ?? new TaskHistorySummary([$job->status => 1]),
            'showReviewed'   => $showReviewed,
            'page'           => 1,
            'pageSize'       => 25,
            'totalCount'     => $totalCount,
            'totalPages'     => 1,
            'status'         => $status,
            'source'         => '',
            'search'         => '',
            'resultSnapshots' => [$job->taskKey => TaskResultSnapshot::forProfile(TaskResultProfile::System)],
            'dateFormatter'  => new \App\Core\Utils\DateFormatter('iso', 'UTC'),
            'runLinks'       => $runLinks,
            'failureReasons' => $failureReasons,
        ]);
    }

    /** A run with the reviewed mark, as a failed history row. */
    private function reviewedJob(int $id, ?ReviewSource $source = ReviewSource::Manual): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow([
            'id' => $id,
            'task_key' => 'remux',
            'status' => 'failed',
            'error_message' => 'ffmpeg exited with code 1',
            'updated_at' => '2026-10-16 10:00:00',
            'reviewed_at' => '2026-10-16 12:30:00',
            'review_source' => $source?->value,
        ]));
    }

    // Retries and later successes

    /** A retried row links its newest retry, and a retry links the run it retries, each to its monitor. */
    public function testRetryLinksOpenTheRelatedRunsMonitor(): void
    {
        $retry = self::assertSucceeded(TaskJob::fromRow(['id' => 7012, 'task_key' => 'remux', 'status' => 'queued', 'retry_of_job_id' => 7004, 'updated_at' => '2026-10-16 10:00:00']));
        $source = $this->reviewedJob(7004, ReviewSource::Retry);
        $links = new TaskRunLinks([7004 => [7012, 7011]]);

        $retryRow = $this->renderHistory($retry, runLinks: $links);
        $sourceRow = $this->renderHistory($source, runLinks: $links);

        self::assertStringContainsString('<span class="td-row-link">Retry of <button class="btn btn--link" type="button" data-tooltip="Open run #7004" data-action="task-monitor.open-task" data-job-id="7004">#7004</button></span>', $retryRow);
        self::assertStringNotContainsString('Retried as', $retryRow);
        self::assertMatchesRegularExpression('/Retried as <button[^>]*data-action="task-monitor.open-task" data-job-id="7012">#7012<\/button>/', $sourceRow);
        self::assertStringNotContainsString('data-job-id="7011">', $sourceRow);
        // The badge names the first retry, the one that reviewed the run.
        self::assertStringContainsString('data-tooltip="Reviewed when it was retried as #7011"', $sourceRow);
    }

    /** A run that Run Again started says it runs the task again from that run, where a file retry says it retries it. */
    public function testARunThatRunAgainStartedSaysItRunsAgainFromTheRun(): void
    {
        $again = self::assertSucceeded(TaskJob::fromRow(['id' => 7013, 'task_key' => 'remux', 'status' => 'queued', 'retry_of_job_id' => 7004, 'options_json' => '{"run_again":true}', 'updated_at' => '2026-10-16 10:00:00']));

        $row = $this->renderHistory($again);

        self::assertStringContainsString('<span class="td-row-link">Run again from <button class="btn btn--link" type="button" data-tooltip="Open run #7004" data-action="task-monitor.open-task" data-job-id="7004">#7004</button></span>', $row);
        self::assertStringNotContainsString('Retry of', $row);
    }

    /** A real run links the dry run it carries out to its monitor, as a retry links the run it retries. */
    public function testARealRunLinksTheDryRunItCarriesOut(): void
    {
        $realRun = self::assertSucceeded(TaskJob::fromRow(['id' => 7020, 'task_key' => 'remux', 'status' => 'queued', 'real_run_of_job_id' => 7019, 'updated_at' => '2026-10-16 10:00:00']));
        $plain = self::assertSucceeded(TaskJob::fromRow(['id' => 7019, 'task_key' => 'remux', 'status' => 'completed', 'updated_at' => '2026-10-16 10:00:00']));

        self::assertStringContainsString('<span class="td-row-link">Real run of <button class="btn btn--link" type="button" data-tooltip="Open run #7019" data-action="task-monitor.open-task" data-job-id="7019">#7019</button></span>', $this->renderHistory($realRun));
        self::assertStringNotContainsString('Real run of', $this->renderHistory($plain));
    }

    /** A real run that also retries a run links both, the retry first, each to its own run. */
    public function testARunThatIsBothARetryAndARealRunLinksBoth(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 7022, 'task_key' => 'remux', 'status' => 'queued', 'retry_of_job_id' => 7020, 'real_run_of_job_id' => 7019, 'updated_at' => '2026-10-16 10:00:00']));
        $html = $this->renderHistory($job);

        $retry = strpos($html, '<span class="td-row-link">Retry of <button class="btn btn--link" type="button" data-tooltip="Open run #7020" data-action="task-monitor.open-task" data-job-id="7020">#7020</button></span>');
        $realRun = strpos($html, '<span class="td-row-link">Real run of <button class="btn btn--link" type="button" data-tooltip="Open run #7019" data-action="task-monitor.open-task" data-job-id="7019">#7019</button></span>');
        self::assertIsInt($retry);
        self::assertIsInt($realRun);
        self::assertLessThan($realRun, $retry);
    }

    /** An unreviewed error row with a later clean run says so and links it. */
    public function testALaterSuccessIsShownOnTheErrorRow(): void
    {
        $failed = self::assertSucceeded(TaskJob::fromRow(['id' => 7020, 'task_key' => 'remux', 'status' => 'failed', 'error_message' => 'boom', 'updated_at' => '2026-10-16 10:00:00']));

        $html = $this->renderHistory($failed, runLinks: new TaskRunLinks(laterSuccesses: [7020 => 7031]));

        self::assertMatchesRegularExpression('/<div class="td-row-link">A later run succeeded, <button[^>]*data-job-id="7031">#7031<\/button><\/div>/', $html);
        self::assertStringNotContainsString('A later run succeeded', $this->renderHistory($failed));
    }

    // Why a run failed

    /** A Completed with errors row whose message is the count sentence shows its leading failure reason instead. */
    public function testACountSentenceRowShowsItsLeadingFailureReason(): void
    {
        $run = self::assertSucceeded(TaskJob::fromRow(['id' => 7040, 'task_key' => TaskKeys::of(RemoveNonEnglishSubtitles::class), 'status' => 'completed_with_errors',
            'error_message' => 'Finished with 1 error(s) (0 checked of 1).', 'updated_at' => '2026-10-16 10:00:00']));
        $reasons = new TaskFailureReasons([7040 => ['reason' => "Command timed out after 10s: mediainfo --Output=JSON '…'", 'others' => 2]]);

        $html = $this->renderHistory($run, failureReasons: $reasons);

        self::assertStringContainsString('td-row-notice', $html);
        self::assertStringContainsString('Command timed out after 10s: mediainfo --Output=JSON &#039;…&#039;, and 2 other reasons', $html);
        self::assertStringNotContainsString('error(s)', $html);
    }

    /** A Failed row whose message is the count sentence shows the reason in its error line and copies it. */
    public function testAFailedCountSentenceRowCopiesItsReason(): void
    {
        $run = self::assertSucceeded(TaskJob::fromRow(['id' => 7041, 'task_key' => 'remux', 'status' => 'failed',
            'error_message' => '3 files failed (0 checked of 3).', 'updated_at' => '2026-10-16 10:00:00']));

        $html = $this->renderHistory($run, failureReasons: new TaskFailureReasons([7041 => ['reason' => 'Permission denied', 'others' => 0]]));

        self::assertStringContainsString('<div class="td-row-error">', $html);
        self::assertStringContainsString('<span class="td-row-error-text" title="Permission denied" data-title-value>Permission denied</span>', $html);
        self::assertStringContainsString('data-copy-text="Permission denied"', $html);
        self::assertStringNotContainsString('3 files failed', $html);
    }

    /** A long reason is clipped in the notice and whole in its title. */
    public function testALongReasonIsClippedInTheNotice(): void
    {
        $reason = 'install: destination already exists: /media/Videos/Movies/' . str_repeat('Long Title ', 20) . '.mkv';
        $run = self::assertSucceeded(TaskJob::fromRow(['id' => 7043, 'task_key' => TaskKeys::of(RemoveNonEnglishSubtitles::class), 'status' => 'completed_with_errors',
            'error_message' => '1 file failed (0 checked of 1).', 'updated_at' => '2026-10-16 10:00:00']));

        $html = $this->renderHistory($run, failureReasons: new TaskFailureReasons([7043 => ['reason' => $reason, 'others' => 0]]));

        self::assertStringContainsString('data-tooltip="' . $reason . '"', $html);
        self::assertStringContainsString(mb_substr($reason, 0, 120) . '…', $html);
    }

    /** Without a reason for the run, the row keeps its stored sentence. */
    public function testACountSentenceRowWithoutAReasonKeepsItsSentence(): void
    {
        $run = self::assertSucceeded(TaskJob::fromRow(['id' => 7042, 'task_key' => 'remux', 'status' => 'completed_with_errors',
            'error_message' => 'Finished with 1 error(s) (0 checked of 1).', 'updated_at' => '2026-10-16 10:00:00']));

        self::assertStringContainsString('Finished with 1 error(s) (0 checked of 1).', $this->renderHistory($run));
    }

    // The review list and the reviewed mark

    /** On All an error row has the log button and no review button, and the page has no Review toggle. */
    public function testOnAllAnErrorRowHasTheLogButtonAndNoReviewButton(): void
    {
        $html = $this->renderHistory($this->createJob(7001, 'remux', 'failed', 0));

        self::assertStringNotContainsString('data-action="dashboard.review"', $html);
        self::assertStringContainsString('data-tooltip="No log output captured for this task"', $html);
        self::assertStringContainsString('hx-get="/partials/task-monitor/7001"', $html);
        self::assertStringNotContainsString('"review":', $html);
        self::assertStringContainsString('class="card card--flush td-history-list"', $html);
    }

    /** Each error filter is a review list, so an unreviewed error row offers Mark Reviewed with the outlined check. */
    public function testTheErrorFiltersOfferMarkReviewedOnAnUnreviewedErrorRow(): void
    {
        foreach (['errors', 'completed_with_errors', 'failed'] as $status) {
            $jobStatus = $status === 'failed' ? 'failed' : 'completed_with_errors';
            $html = $this->renderHistory($this->createJob(7002, 'remux', $jobStatus, 100), status: $status);

            self::assertMatchesRegularExpression('/data-tooltip="Mark Reviewed"\s+aria-pressed="false"\s+data-action="dashboard.review"\s+data-job-id="7002"\s+data-reviewed="1">\s*<i class="fa-regular fa-circle-check"/', $html);
            self::assertStringContainsString('class="card card--flush td-history-list is-review-list"', $html);
            self::assertStringContainsString('data-tooltip="No log output captured for this task"', $html);
        }
    }

    /** A completed run is not reviewable, so it gets the log button alone even on an error filter. */
    public function testACompletedRowHasNoReviewButton(): void
    {
        $html = $this->renderHistory($this->createJob(7003, 'remux', 'completed', 100), status: 'errors');

        self::assertStringNotContainsString('data-action="dashboard.review"', $html);
        self::assertStringContainsString('data-tooltip="No log output captured for this task"', $html);
    }

    /** A reviewed row is dimmed, badged with its source and time, and offers Mark unreviewed. */
    public function testAReviewedRowIsDimmedBadgedAndOffersMarkUnreviewed(): void
    {
        $html = $this->renderHistory($this->reviewedJob(7004), status: 'errors', showReviewed: true);

        self::assertStringContainsString('class="td-row td-is-failed is-reviewed"', $html);
        self::assertStringContainsString('data-tooltip="Marked reviewed on 2026-10-16 12:30:00"', $html);
        self::assertMatchesRegularExpression('/<i class="fa-solid fa-circle-check" aria-hidden="true"><\/i>\s*Reviewed/', $html);
        self::assertMatchesRegularExpression('/data-tooltip="Mark Unreviewed"\s+aria-pressed="true"\s+data-action="dashboard.review"\s+data-job-id="7004"\s+data-reviewed="0"/', $html);
    }

    /** Each source words the badge's title its own way. */
    public function testTheBadgeTitleNamesHowTheRunWasReviewed(): void
    {
        self::assertStringContainsString('data-tooltip="Reviewed when it was retried"', $this->renderHistory($this->reviewedJob(7005, ReviewSource::Retry)));
        self::assertStringContainsString('data-tooltip="Reviewed when the Health alert was dismissed"', $this->renderHistory($this->reviewedJob(7006, ReviewSource::Health)));
        self::assertSame('Reviewed when it was retried as #7010', ReviewSource::Retry->badgeTitle('2026-10-16 12:30:00', null, 7010));
    }

    /** The error chips count unreviewed runs, and All keeps counting every run. */
    public function testTheErrorChipsCountOnlyUnreviewedRuns(): void
    {
        $html = $this->renderHistory(
            $this->createJob(7007, 'remux', 'failed', 0),
            summary: new TaskHistorySummary(['completed' => 10, 'failed' => 4, 'completed_with_errors' => 6], ['failed' => 1, 'completed_with_errors' => 2]),
        );

        self::assertMatchesRegularExpression('/All\s*<span class="chip__count">20<\/span>/', $html);
        self::assertStringNotContainsString('value="errors"', $html);
        self::assertMatchesRegularExpression('/With errors\s*<span class="chip__count">2<\/span>/', $html);
        self::assertMatchesRegularExpression('/Failed\s*<span class="chip__count">1<\/span>/', $html);
    }

    /** An error filter that hid reviewed runs says how many, with the button that shows them. */
    public function testTheHiddenReviewedLineOffersShow(): void
    {
        $html = $this->renderHistory(
            $this->createJob(7008, 'remux', 'failed', 0),
            status: 'errors',
            summary: new TaskHistorySummary(['failed' => 13], ['failed' => 1], reviewedMatching: 12),
        );

        self::assertStringContainsString('<span>12 reviewed runs hidden</span>', $html);
        self::assertMatchesRegularExpression('/hx-vals=\'\{"page":"1","show_reviewed":"1"\}\'>Show<\/button>/', $html);
        self::assertStringContainsString('<input type="hidden" name="show_reviewed" value="0">', $html);
    }

    /** With reviewed runs shown, or on All, there is no hidden line. */
    public function testNoHiddenLineWhenReviewedRunsAreShown(): void
    {
        $summary = new TaskHistorySummary(['failed' => 13], ['failed' => 1], reviewedMatching: 12);

        self::assertStringNotContainsString('reviewed runs hidden', $this->renderHistory($this->createJob(7009, 'remux', 'failed', 0), status: 'errors', summary: $summary, showReviewed: true));
        self::assertStringNotContainsString('reviewed runs hidden', $this->renderHistory($this->createJob(7009, 'remux', 'failed', 0), summary: $summary));
    }

    /** Unreviewed runs before the range get a line with the button that selects All. */
    public function testTheOlderThanRangeLineOffersShowAll(): void
    {
        $html = $this->renderHistory(
            $this->createJob(7011, 'remux', 'failed', 0),
            status: 'failed',
            summary: new TaskHistorySummary(['failed' => 1], ['failed' => 1], olderUnreviewed: 3),
        );

        self::assertStringContainsString('<span>3 unreviewed runs are older than this range</span>', $html);
        self::assertMatchesRegularExpression('/hx-target="#task-activity-content"[^>]*hx-vals=\'\{"page":"1","date_range":"all"\}\'>Show All<\/button>/s', $html);
    }

    /** With every error reviewed the empty line says so rather than "No matching tasks". */
    public function testTheEmptyErrorFilterSaysEveryErrorIsReviewed(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $html = $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => [],
            'summary' => new TaskHistorySummary(['failed' => 4], ['failed' => 0], reviewedMatching: 4),
            'status' => 'errors',
            'totalCount' => 0,
        ]);

        self::assertStringContainsString('No unreviewed errors.', $html);
        self::assertStringNotContainsString('No matching tasks.', $html);
    }

    /** Review all appears on an error filter with the count it confirms, and not on All. */
    public function testReviewAllCarriesTheUnreviewedMatchingCount(): void
    {
        $summary = new TaskHistorySummary(['failed' => 50], ['failed' => 38], reviewedMatching: 12);

        $hiding = $this->renderHistory($this->createJob(7012, 'remux', 'failed', 0), status: 'failed', summary: $summary, totalCount: 38);
        $showing = $this->renderHistory($this->createJob(7012, 'remux', 'failed', 0), status: 'failed', summary: $summary, showReviewed: true, totalCount: 50);
        $onAll = $this->renderHistory($this->createJob(7012, 'remux', 'failed', 0), summary: $summary, totalCount: 38);

        self::assertStringContainsString('data-action="dashboard.review-all"' . "
" . '                                data-count="38"', $hiding);
        self::assertStringContainsString('data-count="38"', $showing);
        self::assertStringNotContainsString('dashboard.review-all', $onAll);
    }

    /** The bulk bar marks a selection reviewed or unreviewed on every filter. */
    public function testTheBulkBarOffersBothReviewActions(): void
    {
        $html = $this->renderHistory($this->createJob(7013, 'remux', 'failed', 0));

        self::assertStringContainsString('data-action="dashboard.bulk-review" data-reviewed="1"', $html);
        self::assertStringContainsString('data-action="dashboard.bulk-review" data-reviewed="0"', $html);
    }

    /** The bulk bar offers Select All with the count of every run the filter matches, hidden until the page is checked. */
    public function testTheBulkBarOffersSelectAllWithTheMatchingCount(): void
    {
        $html = $this->renderHistory($this->createJob(7014, 'remux', 'failed', 0), status: 'failed', totalCount: 30287);

        self::assertStringContainsString('data-matching-count="30287"', $html);
        self::assertMatchesRegularExpression('#data-action="dashboard\.select-matching" hidden>\s*Select All 30,287\s*</button>#', $html);
    }

    /**
     * After Select All the bar shows the status overrides only when the filter can hold an
     * unfinished run, from the summary's unfinished counts and the status filter.
     *
     * @param array<string, int> $counts
     */
    #[DataProvider('matchingUnfinishedFilters')]
    public function testTheBulkBarSaysWhetherTheMatchingRunsMayHoldAnUnfinishedOne(string $status, array $counts, string $expected): void
    {
        $html = $this->renderHistory($this->createJob(7015, 'remux', 'failed', 0), status: $status, summary: new TaskHistorySummary($counts));

        self::assertStringContainsString('data-matching-unfinished="' . $expected . '"', $html);
    }

    /** @return array<string, array{string, array<string, int>, string}> */
    public static function matchingUnfinishedFilters(): array
    {
        return [
            'All with a running run' => ['', ['running' => 1, 'failed' => 4], '1'],
            'All with only finished runs' => ['', ['completed' => 3, 'failed' => 4], '0'],
            'Active' => ['active', ['queued' => 2], '1'],
            'an unfinished status' => ['starting', ['starting' => 1], '1'],
            'an error filter beside a running run' => ['failed', ['running' => 1, 'failed' => 4], '0'],
            'Completed beside a queued run' => ['completed', ['queued' => 1, 'completed' => 9], '0'],
        ];
    }

    /** The page URL's status reaches the lazily loaded content, and a review flag is not passed on. */
    public function testDashboardPagePassesTheStatusToTheLazyLoadedPanel(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        $html = $renderer->render('pages/tasks/dashboard.php', [
            'taskDefinitions' => [],
            'csrfToken' => 'test-csrf',
            'mercureUrl' => '',
            'dashboardStatus' => 'errors',
        ]);

        self::assertStringContainsString('hx-get="/partials/task-dashboard?status=errors&amp;date_range=all&amp;kind=all"', $html);
    }

    /**
     * A run younger than Active Now's delay has its card drawn hidden, so the live updates keep it
     * current, and while no card shows, neither does the heading. The region says when its next
     * card shows, which is when the browser reads it again.
     */
    public function testARunYoungerThanTheDelayHasAHiddenCardAndNoHeading(): void
    {
        $now = 1_800_000_000;
        $young = self::assertSucceeded(TaskJob::fromRow([
            'id' => 7001, 'task_key' => TaskKeys::scan('scan'), 'status' => 'running',
            'created_at' => \App\Core\Utils\DbClock::fromTimestamp($now - 1),
        ]));
        $html = $this->renderActiveNow(['activeJobs' => [$young], 'now' => $now]);

        self::assertMatchesRegularExpression('~<div id="td-active-job-7001"[^>]*\shidden[\s>]~', $html);
        self::assertMatchesRegularExpression('~<div class="td-active-now" hidden>~', $html);
        self::assertStringContainsString('data-task-next-change-ms="' . ((\App\Web\Presenters\ActiveNowCards::SHOW_AFTER_SECONDS - 1) * 1000) . '"', $html);
    }

    /**
     * The rule: a run that waits for its start time, such as a schedule
     * queued for 12:55 AM, has no card in Active Now and is not counted, while a run that waits
     * behind another run shows its card and is counted. The waiting run's card is drawn hidden and
     * marked, so its events read the region again, and the region is read again at its start.
     * Its history row stays, with its start time, so a person can find it and stop it.
     */
    public function testARunThatWaitsForItsStartTimeHasNoCardAndIsNotCounted(): void
    {
        $now = 1_800_000_000;
        $midnight = self::assertSucceeded(TaskJob::fromRow([
            'id' => 7010, 'task_key' => TaskKeys::scan('scan'), 'status' => 'queued',
            'created_at' => \App\Core\Utils\DbClock::fromTimestamp($now - 3600),
            'not_before' => \App\Core\Utils\DbClock::fromTimestamp($now + 900),
        ]));
        $behind = self::assertSucceeded(TaskJob::fromRow([
            'id' => 7011, 'task_key' => TaskKeys::scan('scan-and-update'), 'status' => 'queued',
            'created_at' => \App\Core\Utils\DbClock::fromTimestamp($now - 60),
        ]));
        $html = $this->renderActiveNow(['activeJobs' => [$midnight, $behind], 'jobs' => [$midnight, $behind], 'now' => $now]);

        self::assertMatchesRegularExpression('~<div id="td-active-job-7010"[^>]*\shidden data-task-waits-for-start[\s>]~', $html);
        self::assertDoesNotMatchRegularExpression('~<div id="td-active-job-7011"[^>]*\shidden[\s>]~', $html);
        self::assertStringContainsString('>1 active</span>', $html);
        self::assertStringContainsString('data-task-next-change-ms="900000"', $html);
        self::assertStringContainsString('id="td-history-job-7010"', $html, 'The run keeps its history row.');

        $alone = $this->renderActiveNow(['activeJobs' => [$midnight], 'jobs' => [$midnight], 'now' => $now]);
        self::assertMatchesRegularExpression('~<div class="td-active-now" hidden>~', $alone, 'Active Now shows nothing for it alone.');
        self::assertStringNotContainsString(' active</span>', $alone);
    }

    /**
     * A run that showed a card keeps it for a while after it ends, with its last status and no
     * Cancel button, and the count beside the heading counts only the runs still active, so it
     * is left out while none is.
     */
    public function testAFinishedRunKeepsItsCardWithoutCancelForAWhile(): void
    {
        $now = 1_800_000_000;
        $ended = self::assertSucceeded(TaskJob::fromRow([
            'id' => 7002, 'task_key' => TaskKeys::scan('scan'), 'status' => 'completed', 'percent' => 100,
            'created_at' => \App\Core\Utils\DbClock::fromTimestamp($now - 40),
            'started_at' => \App\Core\Utils\DbClock::fromTimestamp($now - 40),
            'finished_at' => \App\Core\Utils\DbClock::fromTimestamp($now - 2),
        ]));
        $html = $this->renderActiveNow(['activeJobs' => [], 'endedJobs' => [$ended], 'now' => $now]);

        $card = substr($html, (int) strpos($html, 'id="td-active-job-7002"'));
        $card = substr($card, 0, (int) strpos($card, '<div class="td-history-section">'));
        self::assertStringContainsString('data-task-status="completed"', $card);
        self::assertStringContainsString('38s', $card);
        self::assertStringNotContainsString('data-row-action="cancel"', $card);
        self::assertStringNotContainsString(' active</span>', $html);
        self::assertMatchesRegularExpression('~<div class="td-active-now">~', $html);
    }

    /**
     * Turned off, Active Now draws no card and no heading, and the dashboard's own field carries
     * the choice into each later read of the region. The history and its Active filter still
     * count every run.
     */
    public function testTurnedOffActiveNowDrawsNoCardAndCarriesTheChoice(): void
    {
        $running = $this->createJob(7003, TaskKeys::scan('scan'), 'running', 40);
        $html = $this->renderActiveNow(['activeJobs' => [$running], 'jobs' => [$running], 'activeNowOn' => false]);

        self::assertStringNotContainsString('id="td-active-job-7003"', $html);
        self::assertStringNotContainsString('Active Now</h2>', $html);
        self::assertStringContainsString('data-active-now="off"', $html);
        self::assertMatchesRegularExpression('~<input type="hidden" name="active_now" value="off">~', $html);
        self::assertStringContainsString('id="td-history-job-7003"', $html);
    }

    /** @param array<string, mixed> $variables */
    private function renderActiveNow(array $variables): string
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        return $renderer->render('partials/task-dashboard-content.php', $variables + [
            'jobs' => [],
            'summary' => new TaskHistorySummary(['running' => 1]),
            'taskLabels' => [TaskKeys::scan('scan') => 'Library Scan'],
        ]);
    }

    /** @param array<string, mixed> $options */
    private function createJob(
        int $id,
        string $taskKey,
        string $status,
        int $percent,
        int $resultTotal = 0,
        int $resultEvaluated = 0,
        ?string $errorMessage = null,
        string $triggerSource = 'system',
        array $options = [],
        ReportUnit $reportUnit = ReportUnit::File,
    ): TaskJob {
        return new TaskJob(
            id: $id,
            taskKey: $taskKey,
            status: $status,
            percent: $percent,
            targetPaths: [],
            triggerSource: $triggerSource,
            latestLogLine: null,
            errorMessage: $errorMessage,
            resultTotal: $resultTotal,
            resultEvaluated: $resultEvaluated,
            resultFailed: 0,
            resultSkipped: 0,
            resultChanged: 0,
            options: $options,
            plan: [],
            workerPid: null,
            cancelRequestedAt: null,
            canceledAt: null,
            queuedAt: '2026-07-15T13:27:30Z',
            startedAt: '2026-07-15T13:27:37Z',
            finishedAt: '2026-07-15T13:33:57Z',
            createdAt: '2026-07-15T13:27:30Z',
            updatedAt: '2026-07-15T13:33:57Z',
            resultMatched: 0,
            resultWouldChange: 0,
            reportUnit: $reportUnit,
        );
    }
}
