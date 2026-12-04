<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\DateFormatter;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Jobs\TaskHistorySummary;
use App\Tasks\Jobs\TaskJob;
use App\Web\Models\TaskFailureReasons;
use App\Web\Models\TaskRunLinks;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Web\CheckedViewRenderer;

/** Pins the dashboard's complete HTML for fixed runs and access policies. */
final class TaskDashboardGoldenViewTest extends TestCase
{
    use AssertsResults;

    /** The closing line of a targeted scan the Bulk Delete Guard stopped. */
    private const string GUARDED_SCAN_LINE = 'Completed, but the Bulk Delete Guard stopped this scan before it marked 27 files missing.';

    /**
     * A targeted scan's row says how the scan ended before it lists its folders, so a scan the
     * Bulk Delete Guard stopped does not read as a plain "Completed" until its log is opened.
     */
    #[RunInSeparateProcess]
    public function testAFinishedTargetedScanShowsItsClosingLineBeforeItsFolders(): void
    {
        $html = self::renderScenario(false, false);
        $start = strpos($html, 'id="td-history-job-205"');
        self::assertNotFalse($start);
        $end = strpos($html, 'id="td-history-job-', $start + 1);
        $row = substr($html, $start, $end === false ? null : $end - $start);

        $line = strpos($row, '>' . self::GUARDED_SCAN_LINE . '<');
        $folders = strpos($row, 'class="td-path-stack"');
        self::assertNotFalse($line, 'The row shows the closing line.');
        self::assertNotFalse($folders, 'The row still shows the folders.');
        self::assertLessThan($folders, $line, 'The closing line comes before the folders.');
    }

    #[DataProvider('scenarios')]
    #[RunInSeparateProcess]
    public function testRenderedHtmlMatchesMaster(string $scenario, bool $readOnly, bool $empty): void
    {
        self::assertSame(
            file_get_contents(__DIR__ . '/data/task-dashboard/' . $scenario . '.html'),
            self::renderScenario($readOnly, $empty),
        );
    }

    /** @return iterable<string, array{string, bool, bool}> */
    public static function scenarios(): iterable
    {
        yield 'populated' => ['populated', false, false];
        yield 'read-only' => ['read-only', true, false];
        yield 'empty' => ['empty', false, true];
    }

    /** Renders every lifecycle with fixed timestamps and explicit presentation inputs. */
    public static function renderScenario(bool $readOnly, bool $empty): string
    {
        require_once dirname(__DIR__, 3) . '/Support/Web/Views/task-dashboard-clock.php';
        $jobs = [];
        foreach (JobLifecycle::cases() as $index => $lifecycle) {
            $jobs[] = self::job(100 + $index, $lifecycle->value, [
                'started_at' => $lifecycle->isUnfinished() ? null : '2026-10-20 10:00:00',
                'finished_at' => $lifecycle->isUnfinished() ? null : '2026-10-20 10:04:12',
                'cancel_requested_at' => in_array($lifecycle, [JobLifecycle::CancelRequested, JobLifecycle::Canceled], true) ? '2026-10-20 10:00:30' : null,
                'canceled_at' => $lifecycle === JobLifecycle::Canceled ? '2026-10-20 10:01:00' : null,
                'error_message' => in_array($lifecycle, [JobLifecycle::Failed, JobLifecycle::CompletedWithErrors], true) ? '[ERROR] [Worker] Permission <denied> & retry' : null,
                'result_failed' => in_array($lifecycle, [JobLifecycle::Failed, JobLifecycle::CompletedWithErrors], true) ? 2 : 0,
                'options_json' => $lifecycle === JobLifecycle::Running ? '{"dry_run":true}' : '{}',
                'trigger_source' => $lifecycle === JobLifecycle::Running ? 'schedule-catchup' : 'manual',
                'reviewed_at' => $lifecycle === JobLifecycle::CompletedWithErrors ? '2026-10-20 11:00:00' : null,
                'review_source' => $lifecycle === JobLifecycle::CompletedWithErrors ? 'retry' : null,
            ]);
        }
        $jobs[] = self::job(200, 'completed', ['task_key' => 'system-fixture', 'result_total' => 600000]);
        $jobs[] = self::job(201, 'failed', ['task_key' => 'read-fixture', 'error_message' => 'Read failed']);
        $jobs[] = self::job(202, 'running', ['cancel_requested_at' => '2026-10-20 10:00:30', 'started_at' => null, 'finished_at' => null]);
        $jobs[] = self::job(203, 'failed', ['error_message' => 'Finished with 2 error(s).']);
        $jobs[] = self::job(204, 'failed', ['error_message' => 'Finished with 2 error(s).']);
        $jobs[] = self::job(205, 'completed', [
            'task_key' => 'system-fixture',
            'target_paths_json' => '["/library/Show A","/library/Show B"]',
            'latest_log_line' => '[INFO] [LibraryScanSystemTask] ' . self::GUARDED_SCAN_LINE,
        ]);
        if ($empty) {
            $jobs = [];
        }
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer->setGlobal('libraryReadOnly', $readOnly);

        return $renderer->render('partials/task-dashboard-content.php', [
            'jobs' => $jobs,
            'activeJobs' => array_values(array_filter($jobs, static fn(TaskJob $job): bool => JobLifecycle::isUnfinishedStatus($job->status))),
            'summary' => new TaskHistorySummary($empty ? [] : ['queued' => 1, 'starting' => 1, 'running' => 2, 'cancel_requested' => 1, 'completed' => 2, 'completed_with_errors' => 1, 'failed' => 4, 'canceled' => 1]),
            'page' => 1, 'pageSize' => 25, 'totalCount' => count($jobs), 'totalPages' => 1,
            'dateRange' => 'all', 'dateFormatter' => new DateFormatter('iso', 'UTC'),
            'taskLabels' => ['write-fixture' => 'Write <files>', 'system-fixture' => 'System task', 'read-fixture' => 'Read files'],
            'systemTasks' => ['system-fixture' => true],
            'writingTasks' => ['write-fixture' => true, 'read-fixture' => false, 'system-fixture' => false],
            'resultSnapshots' => ['system-fixture' => TaskResultSnapshot::forProfile(TaskResultProfile::System)],
            'runLinks' => new TaskRunLinks([105 => [120]], [106 => 121]),
            'failureReasons' => new TaskFailureReasons([203 => ['reason' => 'Disk full', 'others' => 1], 204 => ['reason' => 'Disk full', 'others' => 1]]),
            'stagedCounts' => [104 => 3],
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private static function job(int $id, string $status, array $overrides = []): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow($overrides + [
            'id' => $id, 'task_key' => 'write-fixture', 'status' => $status,
            'percent' => 40, 'target_paths_json' => '["/library/A & B.mkv","/library/C.mkv","/library/D.mkv","/library/E.mkv"]',
            'latest_log_line' => '[INFO] [Worker] Checking <file>', 'trigger_source' => 'manual',
            'result_total' => 10, 'result_evaluated' => 4, 'result_changed' => 2,
            'result_skipped' => 1, 'result_would_change' => 1,
            'queued_at' => '2026-10-20 09:59:00', 'started_at' => '2026-10-20 10:00:00',
            'finished_at' => '2026-10-20 10:04:12', 'created_at' => '2026-10-20 09:59:00', 'updated_at' => '2026-10-20 10:04:12',
        ]));
    }
}
