<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\DateFormatter;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Jobs\TaskHistorySummary;
use App\Tasks\Jobs\TaskJob;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * What a history row on the Task Dashboard draws for a canceled run and for a run that put off
 * files another program had open.
 */
final class TaskDashboardRowLinesViewTest extends TestCase
{
    use AssertsResults;

    /**
     * Retry Deferred Files is drawn with the retry icon the Task Monitor's Retry Deferred uses,
     * because the pause icon it had read as Pause.
     */
    public function testRetryDeferredFilesIsDrawnWithTheRetryIcon(): void
    {
        $html = $this->render(self::assertSucceeded(TaskJob::fromRow(['id' => 31, 'task_key' => 'remux', 'status' => 'completed', 'result_total' => 5, 'result_evaluated' => 3, 'result_skipped' => 2, 'result_deferred' => 2, 'updated_at' => '2026-12-08 10:00:00'])));

        self::assertSame(1, preg_match('~<button[^>]*data-row-action="retry-deferred".*?</button>~s', $html, $button));
        self::assertStringContainsString('<i class="fa-solid fa-rotate-right"></i>', $button[0] ?? '');
        self::assertStringNotContainsString('fa-circle-pause', $html);
    }

    /** A canceled run says under the task's name what it did before it stopped. */
    public function testACanceledRunSaysWhatItDidUnderTheTasksName(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 32, 'task_key' => 'remux', 'status' => 'canceled', 'result_evaluated' => 40, 'result_changed' => 3, 'latest_log_line' => 'Canceled', 'updated_at' => '2026-12-08 10:00:00']));

        $html = $this->render($job, TaskResultProfile::Mutation);

        self::assertMatchesRegularExpression('~<div class="td-row-log"[^>]*>Canceled after going through 40 files, and 3 files were modified\.</div>~', $html);
    }

    private function render(TaskJob $job, TaskResultProfile $profile = TaskResultProfile::Mutation): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/task-dashboard-content.php', [
            'selfRetryingTasks' => [],
            'jobs'            => [$job],
            'activeJobs'      => [],
            'summary'         => new TaskHistorySummary([$job->status => 1]),
            'showReviewed'    => false,
            'page'            => 1,
            'pageSize'        => 25,
            'totalCount'      => 1,
            'totalPages'      => 1,
            'status'          => '',
            'source'          => '',
            'search'          => '',
            'resultSnapshots' => [$job->taskKey => TaskResultSnapshot::forProfile($profile)],
            'dateFormatter'   => new DateFormatter('iso', 'UTC'),
            'runLinks'        => null,
            'failureReasons'  => null,
        ]);
    }
}
