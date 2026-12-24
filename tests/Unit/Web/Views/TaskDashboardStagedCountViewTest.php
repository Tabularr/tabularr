<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Tasks\Jobs\TaskJob;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * A finished run with files still waiting in Staged files says how many in its summary, and
 * the count opens Staged files filtered to that run.
 */
final class TaskDashboardStagedCountViewTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    public function testARunWithStagedFilesLinksItsCountToThePage(): void
    {
        $html = $this->render([27102 => 9]);

        self::assertMatchesRegularExpression('~<a class="td-summary-line td-staged-link" href="/staged\?job=27102"[^>]*>9 staged</a>~', $html);
    }

    public function testARunWithNothingWaitingNamesNoCount(): void
    {
        self::assertStringNotContainsString('td-staged-link', $this->render([]));
    }

    /** A run that skipped files whose new version waited says whose version it was, and any other says nothing of it. */
    public function testARunThatSkippedFilesWithAWaitingOutputSaysWhose(): void
    {
        self::assertStringContainsString('Skipped 3 files, because outputs of Convert to MKV were waiting in Staged Files', strip_tags($this->render([], [27102 => ['Convert to MKV' => 3]])));
        self::assertStringNotContainsString('waiting in', strip_tags($this->render([], [5 => ['Convert to MKV' => 3]])));
    }

    /**
     * @param array<int, int> $stagedCounts
     * @param array<int, array<string, int>> $waitingCounts
     */
    private function render(array $stagedCounts, array $waitingCounts = []): string
    {
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 27102, 'task_key' => TaskKeys::of(SplitMultiEpisodeFile::class), 'status' => 'completed', 'percent' => 100,
            'result_total' => 12, 'result_evaluated' => 12, 'queued_at' => '2026-09-24 09:00:00',
            'started_at' => '2026-09-24 09:00:00', 'finished_at' => '2026-09-24 09:10:00',
            'created_at' => '2026-09-24 09:00:00', 'updated_at' => '2026-09-24 09:10:00',
        ]));

        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/task-dashboard-content.php', [
            'jobs'         => [$job],
            'activeJobs'   => [],
            'summary'      => ['completed' => 1],
            'page'         => 1,
            'pageSize'     => 50,
            'totalCount'   => 1,
            'totalPages'   => 1,
            'status'       => '',
            'source'       => '',
            'search'       => '',
            'dateRange'    => 'month',
            'stagedCounts' => $stagedCounts,
            'waitingCounts' => $waitingCounts,
        ]);
    }
}
