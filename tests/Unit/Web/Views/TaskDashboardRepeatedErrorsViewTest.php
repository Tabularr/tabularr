<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\DateFormatter;
use App\Tasks\Jobs\TaskHistorySummary;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use App\Web\Models\TaskFailureReasons;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\CheckedViewRenderer;

/** Adjacent error runs that failed the same way share one history row on the Task dashboard. */
final class TaskDashboardRepeatedErrorsViewTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    public function testAdjacentIdenticalFailuresCollapseIntoOneRowWithACountAndTheOthersListed(): void
    {
        $html = $this->render([
            $this->failed(30, '2026-10-16 12:00:00'),
            $this->failed(29, '2026-10-16 11:00:00'),
            $this->failed(28, '2026-10-16 10:00:00'),
        ]);

        self::assertSame(1, substr_count($html, 'class="td-row td-is-failed'));
        self::assertStringContainsString('id="td-history-job-30"', $html);
        self::assertStringNotContainsString('id="td-history-job-29"', $html);
        self::assertMatchesRegularExpression('/td-row-repeat[^>]*data-tooltip="3 runs in a row ended with this message"[^>]*>×3</', $html);
        self::assertStringContainsString('data-job-ids="30,29,28" aria-label="Select task #30 and 2 earlier runs"', $html);
        self::assertStringContainsString('<summary>2 earlier runs</summary>', $html);
        $list = $this->between($html, '<ul class="td-row-group-list">', '</ul>');
        self::assertStringContainsString('data-job-id="29"', $list);
        self::assertStringContainsString('data-job-id="28"', $list);
        self::assertStringNotContainsString('data-job-id="30"', $list);
        // The row's time is the newest run's.
        $time = $this->between($html, '<div class="td-row-time">', '</div>');
        self::assertStringContainsString('2026-10-16 12:00:00', $time);
    }

    public function testAGroupCheckboxNeedsNoUnfinishedMark(): void
    {
        $html = $this->render([$this->failed(2), $this->failed(1)]);

        $box = $this->between($html, 'class="td-row-checkbox"', '>');
        self::assertStringNotContainsString('data-unfinished', $box);
    }

    public function testTheGroupReviewButtonActsOnEveryRunOnTheErrorFilters(): void
    {
        $html = $this->render([$this->failed(2), $this->failed(1)], status: 'errors');

        self::assertMatchesRegularExpression(
            '/data-tooltip="Mark 2 runs reviewed"\s+aria-pressed="false"\s+data-action="dashboard.review"\s+data-job-id="2" data-job-ids="2,1"\s+data-reviewed="1"/',
            $html,
        );
    }

    public function testTheAllFilterShowsNoReviewButtonOnAGroup(): void
    {
        $html = $this->render([$this->failed(2), $this->failed(1)]);

        self::assertStringNotContainsString('data-action="dashboard.review"', $html);
        self::assertStringContainsString('class="td-row-checkbox" data-job-id="2" data-job-ids="2,1"', $html);
    }

    public function testAGroupIsDimmedOnlyWhenEveryRunIsReviewed(): void
    {
        $mixed = $this->render([$this->failed(2, reviewed: true), $this->failed(1)], status: 'errors');
        $reviewed = $this->render([$this->failed(2, reviewed: true), $this->failed(1, reviewed: true)], status: 'errors');

        self::assertStringNotContainsString('is-reviewed', $mixed);
        self::assertStringContainsString('data-tooltip="Mark 2 runs reviewed"', $mixed);
        self::assertStringContainsString('class="td-row td-is-failed is-reviewed"', $reviewed);
        self::assertStringContainsString('data-tooltip="Mark 2 runs unreviewed"', $reviewed);
    }

    public function testTheFailureReasonIsTheMessageTheGroupingCompares(): void
    {
        $reasons = new TaskFailureReasons([
            3 => ['reason' => 'Command timed out after 10s', 'others' => 0],
            2 => ['reason' => 'Command timed out after 10s', 'others' => 0],
            1 => ['reason' => 'Permission denied', 'others' => 0],
        ]);

        $html = $this->render([
            $this->failed(3, message: '1 file failed (0 checked of 1).'),
            $this->failed(2, message: '2 files failed (0 checked of 2).'),
            $this->failed(1, message: '1 file failed (0 checked of 1).'),
        ], failureReasons: $reasons);

        self::assertStringContainsString('data-job-ids="3,2"', $html);
        self::assertStringContainsString('id="td-history-job-1"', $html);
        self::assertStringNotContainsString('data-job-ids="3,2,1"', $html);
    }

    public function testRunsThatDifferStayOnTheirOwn(): void
    {
        $html = $this->render([
            $this->failed(3),
            $this->failed(2, message: 'Disk gone'),
            $this->failed(1),
        ]);

        self::assertStringNotContainsString('data-job-ids', $html);
        self::assertStringNotContainsString('td-row-repeat', $html);
        self::assertSame(3, substr_count($html, 'class="td-row td-is-failed'));
    }

    /**
     * @param list<TaskJob> $jobs
     */
    private function render(array $jobs, string $status = '', ?TaskFailureReasons $failureReasons = null): string
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        return $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => $jobs,
            'activeJobs' => [],
            'summary' => new TaskHistorySummary(['failed' => count($jobs)]),
            'page' => 1,
            'pageSize' => 25,
            'totalCount' => count($jobs),
            'totalPages' => 1,
            'status' => $status,
            'dateFormatter' => new DateFormatter('iso', 'UTC'),
            'failureReasons' => $failureReasons,
        ]);
    }

    private function failed(int $id, string $updatedAt = '2026-10-16 10:00:00', string $message = 'Command timed out', bool $reviewed = false): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow([
            'id' => $id,
            'task_key' => TaskKeys::of(RemoveNonEnglishSubtitles::class),
            'status' => 'failed',
            'error_message' => $message,
            'updated_at' => $updatedAt,
            'reviewed_at' => $reviewed ? '2026-10-16 12:30:00' : null,
            'review_source' => $reviewed ? 'manual' : null,
        ]));
    }

    private function between(string $html, string $start, string $end): string
    {
        $from = strpos($html, $start);
        self::assertNotFalse($from, $start);
        $to = strpos($html, $end, $from + strlen($start));
        self::assertNotFalse($to, $end);

        return substr($html, $from, $to - $from);
    }
}
