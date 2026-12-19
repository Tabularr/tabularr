<?php
declare(strict_types=1);

use App\Core\Utils\DateFormatter;
use App\Tasks\Jobs\TaskJob;
use App\Web\Help\HelpTopic;
use App\Web\Presenters\LearnMore;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\TaskMonitorSidePanel;
use App\Web\Presenters\ViewEscape;

/**
 * The side panel's Run card: when the run was queued, started and finished, what it ran over
 * who started it, the sources that joined a queued scan, the runs it retries or that retried it, and the task's help page once one
 * claims it. Every file list pull sends it out of band, so the start and finish times appear
 * without reopening the monitor.
 *
 * @param TaskJob $job
 * @param DateFormatter|null $dateFormatter The per-request template global.
 * @param bool $oob
 * @param list<int> $retryIds The retries of this run, newest first.
 * @param list<int> $ranAgainIds The retries of this run that Run Again started.
 * @param string $scanSources The sources of a scan that later launches joined, or ''.
 */
/** @var TaskJob $job */
/** @var DateFormatter|null $dateFormatter */
$dateFormatter = ($dateFormatter ?? null) instanceof DateFormatter ? $dateFormatter : null;
$oobAttribute = (bool) ($oob ?? false) ? ' hx-swap-oob="true"' : '';
$scanSources = is_string($scanSources ?? null) ? $scanSources : '';
/** @var list<int> $retryIds */
$retryIds = is_array($retryIds ?? null) ? array_values(array_filter($retryIds, 'is_int')) : [];
$ranAgainIds = is_array($ranAgainIds ?? null) ? array_values(array_filter($ranAgainIds, 'is_int')) : [];
// A run that Run Again started from says it ran again as the new run, and one that Retry Failed or
// Retry Blocked started from says it was retried as it. A run with both lists each under its own
// term, the term of the newest run first, each newest first.
$retryTerms = [];
foreach ($retryIds as $retryId) {
    $retryTerms[in_array($retryId, $ranAgainIds, true) ? 'Ran again as' : 'Retried as'][] = $retryId;
}
$time = static function (?string $value) use ($dateFormatter): string {
    if ($value === null || $value === '') {
        return '—';
    }
    return $dateFormatter !== null ? $dateFormatter->eventHtml($value) : ViewEscape::escape($value);
};
$taskPage = LearnMore::html(HelpTopic::task($job->taskKey), $helpTopics ?? null);
?>
<section class="card card--sm tm-side-section" id="tm-side-run"<?= $oobAttribute ?>>
    <h3 class="tm-side-heading">Run</h3>
    <dl class="tm-side-facts">
        <dt>Queued</dt>
        <dd><?= $time($job->queuedAt) ?></dd>
        <?php $targetDescription = TaskMonitorSidePanel::targetDescription($job, $dateFormatter); ?>
        <?php if ($targetDescription !== ''): ?>
            <dt>Target</dt>
            <dd><?= OptionName::marked($targetDescription) ?></dd>
        <?php endif; ?>
        <dt>Started</dt>
        <dd><?= $time($job->startedAt) ?></dd>
        <?php if ($job->finishedAt !== null && $job->finishedAt !== ''): ?>
            <dt>Finished</dt>
            <dd><?= $time($job->finishedAt) ?></dd>
        <?php endif; ?>
        <dt>Origin</dt>
        <dd><?= ViewEscape::escape(TaskMonitorSidePanel::startedLabel($job)) ?></dd>
        <?php if ($scanSources !== ''): ?>
            <dt>Sources</dt>
            <dd><?= ViewEscape::escape($scanSources) ?></dd>
        <?php endif; ?>
        <?php if ($job->retryOfJobId !== null): ?>
            <dt><?= $job->ranAgain() ? 'Run again from' : 'Retry of' ?></dt>
            <dd><button class="btn btn--link" type="button" data-tooltip="Open run #<?= (int) $job->retryOfJobId ?>"
                        data-action="task-monitor.open-task" data-job-id="<?= (int) $job->retryOfJobId ?>">#<?= (int) $job->retryOfJobId ?></button></dd>
        <?php endif; ?>
        <?php if ($job->realRunOfJobId !== null): ?>
            <dt>Real run of</dt>
            <dd><button class="btn btn--link" type="button" data-tooltip="Open run #<?= (int) $job->realRunOfJobId ?>"
                        data-action="task-monitor.open-task" data-job-id="<?= (int) $job->realRunOfJobId ?>">#<?= (int) $job->realRunOfJobId ?></button></dd>
        <?php endif; ?>
        <?php foreach ($retryTerms as $retryTerm => $termRetryIds): ?>
            <dt><?= ViewEscape::escape($retryTerm) ?></dt>
            <dd class="tm-side-run-links"><?php foreach ($termRetryIds as $retryId): ?><button class="btn btn--link" type="button" data-tooltip="Open run #<?= (int) $retryId ?>"
                        data-action="task-monitor.open-task" data-job-id="<?= (int) $retryId ?>">#<?= (int) $retryId ?></button><?php endforeach; ?></dd>
        <?php endforeach; ?>
        <?php if ($taskPage !== ''): ?>
            <dt>Task page</dt>
            <dd><?= $taskPage ?></dd>
        <?php endif; ?>
    </dl>
</section>
