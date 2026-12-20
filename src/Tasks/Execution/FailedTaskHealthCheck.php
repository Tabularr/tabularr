<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\Config;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Models\FailureCause;
use App\Core\Notices\NoticeKind;
use App\Core\Notices\NoticeRepository;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Tasks\Jobs\TaskJobRepository;

/**
 * One aggregated warning for jobs that failed or completed with errors, and one for jobs that
 * failed only because a server on the internet did not answer.
 *
 * A run whose only problem was a connection the connection monitor held unavailable is in neither,
 * because that connection has a row of its own, which goes away once the connection answers.
 *
 * The two are separate items with separate cursors, so a download that fails offline is not
 * read as a fault of this machine and dismissing one leaves the other.
 *
 * These are occurrences rather than a live condition, because the job row is the system of
 * record and the Task Dashboard is the ledger. The check raises the health badge only for
 * unreviewed runs newer than the last acknowledgment. The fingerprint is `(string) max(id)` of
 * the currently alertable jobs, and the check counts only jobs whose `id` is above that cursor,
 * so a dismissal never re-counts what was already seen. A run reviewed on the Task Dashboard
 * leaves the count at once.
 *
 * With `tasks.alert_on_failure` off it returns [] before touching the database or the
 * registry. A query failure means it cannot tell, so it logs and returns [], as
 * {@see HealthCheck} requires.
 */
final class FailedTaskHealthCheck implements HealthCheck
{
    public const string KEY = 'task.failures';

    public const string INTERNET_KEY = 'task.internet_failures';

    /**
     * The two items, each with the failure cause its runs carry. Null is a run that failed here.
     *
     * @var array<string, FailureCause|null>
     */
    public const array CAUSES = [self::KEY => null, self::INTERNET_KEY => FailureCause::Internet];

    /** The Task Dashboard filtered to the error runs nobody has reviewed. */
    public const string DASHBOARD_PATH = '/tasks?status=errors';

    private const int SNIPPET_MAX = 160;

    public function __construct(
        private readonly TaskJobRepository $jobs,
        private readonly NoticeRepository  $notices,
        private readonly TaskRegistry      $taskRegistry,
        private readonly Config            $config,
        private readonly ResultHandler             $resultHandler,
    ) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        if (!$this->config->settingBool('tasks.alert_on_failure')) {
            return [];
        }

        $noticesResult = $this->notices->all(NoticeKind::Health)->log($this->resultHandler, __METHOD__);
        if ($noticesResult->isFailure()) {
            return [self::notChecked(self::KEY)];
        }

        $dismissals = $noticesResult->getValue();
        $issues = [];
        // Both items read the same runs, so a read that fails for either gives one row.
        $notChecked = null;
        foreach (self::CAUSES as $key => $cause) {
            $dismissal = $dismissals[$key] ?? null;
            $issue = $this->issue($key, $cause, $dismissal === null ? 0 : (int) $dismissal->fingerprint);
            if ($issue === null) {
                continue;
            }
            if ($issue->severity === HealthSeverity::NotChecked) {
                $notChecked = $issue;
                continue;
            }
            $issues[] = $issue;
        }

        return $notChecked === null ? $issues : [...$issues, $notChecked];
    }

    /** The row that says the failed runs could not be read. */
    private static function notChecked(string $key): HealthIssue
    {
        return HealthIssue::notChecked($key, 'Could not check for failed tasks', 'the record of the task runs', 'a task failed');
    }

    /**
     * The item for the runs newer than `$sinceId` that failed for `$cause`, or here when it is null,
     * and the row of {@see self::notChecked()} when the runs could not be read.
     */
    private function issue(string $key, ?FailureCause $cause, int $sinceId): ?HealthIssue
    {
        $snapshotResult = $this->jobs->alertableFailureSnapshot($sinceId, $cause)
            ->log($this->resultHandler, __METHOD__);
        if ($snapshotResult->isFailure()) {
            return self::notChecked(self::KEY);
        }

        $snapshot = $snapshotResult->getValue();
        if ($snapshot['count'] < 1 || $snapshot['latest'] === null) {
            return null;
        }

        $latest = $snapshot['latest'];
        $definition = $this->taskRegistry->get($latest['task_key']);
        $label = $definition !== null ? $definition->getLabel() : $latest['task_key'];
        $message = $this->message($label, $latest, $snapshot['count']);

        return new HealthIssue(
            key         : $key,
            severity    : HealthSeverity::Warning,
            title       : $cause === FailureCause::Internet
                ? ($snapshot['count'] === 1 ? 'A task could not reach the internet' : CountFormatter::format($snapshot['count']) . ' tasks could not reach the internet')
                : $this->title($snapshot['failed'], $snapshot['completed_with_errors']),
            message     : $cause === FailureCause::Internet
                ? (preg_match('/[.!?]$/', $message) === 1 ? $message : $message . '.')
                    . ' Check that this machine can reach the internet, then run the task again.'
                : $message,
            actionUrl   : self::DASHBOARD_PATH,
            actionLabel : 'Show Errors',
            dismissable : true,
            fingerprint : (string) $snapshot['max_id'],
            newestNumber: true,
        );
    }

    private function title(int $failed, int $withErrors): string
    {
        if ($failed > 0 && $withErrors === 0) {
            return $failed === 1 ? 'A task failed' : CountFormatter::format($failed) . ' tasks failed';
        }
        if ($failed === 0 && $withErrors > 0) {
            return $withErrors === 1
                ? 'A task completed with errors'
                : CountFormatter::format($withErrors) . ' tasks completed with errors';
        }

        return CountFormatter::format(($failed + $withErrors)) . ' tasks failed or completed with errors';
    }

    /**
     * The latest failure's task and first sentence, and a count of the others. The count
     * replaces the sentence's closing mark, so it reads "Scan & Update: Nothing to scan, and 16 more".
     *
     * @param array{id: int, task_key: string, status: string, error_message: ?string, result_failed: int, result_total: int} $latest
     */
    private function message(string $label, array $latest, int $total): string
    {
        $snippet = $this->snippet($latest['error_message'], $latest['result_failed'], $latest['result_total']);
        $lead = $label;
        if ($snippet !== '') {
            $lead = $label === '' ? $snippet : $label . ': ' . $snippet;
        }
        if ($total > 1 && $lead !== '') {
            $lead = (string) preg_replace('/(?<![.!?])[.!?]$/u', '', $lead) . ', and ' . CountFormatter::format(($total - 1)) . ' more';
        }

        return $lead;
    }

    private function snippet(?string $errorMessage, int $resultFailed, int $resultTotal): string
    {
        $text = trim($errorMessage ?? '');
        if ($text !== '') {
            $newline = strpos($text, "\n");
            if ($newline !== false) {
                $text = substr($text, 0, $newline);
            }
            $text = trim($text);
            if (preg_match('/^(.+?[.!?])(\s|$)/u', $text, $matches) === 1) {
                $text = $matches[1];
            }
            if (strlen($text) > self::SNIPPET_MAX) {
                $text = rtrim(substr($text, 0, self::SNIPPET_MAX - 3)) . '...';
            }

            return $text;
        }

        if ($resultFailed === 0 && $resultTotal === 0) {
            return '';
        }

        return $resultFailed . ' of ' . $resultTotal . ' files failed';
    }
}
