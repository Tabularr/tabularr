<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\DurationFormatter;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Jobs\TaskJob;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\Progress;
use App\Web\Presenters\ViewEscape;

/**
 * The task monitor's progress band: the percent, how many files are done, the run's
 * status, and a bar segmented in the outcome colors the tabs below it use.
 *
 * The modal shell renders it once, and every pull of `/files` sends it again out of band,
 * so the segments are the server's. Between pulls the Mercure progress event updates the
 * percent, the count of a run that counts files, the status and the log line in place.
 *
 * @param int $jobId
 * @param \App\Tasks\Jobs\TaskJob|array{} $job
 * @param array{result_profile?: string} $definition
 * @param array<string, int> $tabCounts Keyed by TaskMonitorTab value.
 * @param string $startedAtIso Explicit-UTC start instant for the client estimate, or ''.
 * @param int $notReached How many files a canceled run never reached, or seasons or titles in a run that reports
 *     by them, which its Skipped tab lists.
 * @param int $canceledWhileWorking How many files, seasons, or titles a canceled run was working on when it was
 *     canceled, which its Skipped tab lists too.
 * @param bool $oob Whether this renders as an out-of-band swap.
 */
$jobId = Cast::toInt($jobId ?? 0);
/** @var \App\Tasks\Jobs\TaskJob|array{} $job */
$_job = $job ?? null;
$job = $_job instanceof TaskJob ? $_job : null;
$definition = is_array($definition ?? null) ? $definition : [];
/** @var array<string, int> $tabCounts */
$tabCounts = is_array($tabCounts ?? null) ? $tabCounts : [];
$startedAtIso = Cast::toString($startedAtIso ?? '');
$notReached = max(0, Cast::toInt($notReached ?? 0));
$canceledWhileWorking = max(0, Cast::toInt($canceledWhileWorking ?? 0));
$oob = (bool) ($oob ?? false);


$profile = TaskResultProfile::tryFrom(strtolower(Cast::toString($definition['result_profile'] ?? 'mutation')))
    ?? TaskResultProfile::Mutation;

// A run that reports by season or title counts its units, in the task's own noun for them.
$wording = TaskResultWording::fromDefinitionArray($definition)->forUnit($job !== null ? $job->reportUnit : ReportUnit::File);
$byUnit = $job !== null && $job->reportUnit->groupsFiles();
if ($job !== null && $byUnit) {
    $job = $job->inReportedUnits();
}

$status = $job !== null ? $job->status : 'queued';
if ($job !== null && $job->cancelRequestedAt !== null && $status === 'running') {
    $status = 'cancel_requested';
}
$isActive = JobLifecycle::isUnfinishedStatus($status);

// The tab counts keep the counters honest while the job's own columns lag a batch behind. Each of
// the two counts every finished file once, but they sort a file apart: Blocked lists the files a
// run checked with a reason that says the task could not do its work, which the job's columns count
// as evaluated, beside files it skipped. So the files done are the larger of the two whole counts,
// never a sum of the larger part of each, which counts such a file twice. A deferred file is settled
// for this run, so it counts as done with the skipped files, as the job's own skipped column counts
// it once the run finishes. A file a canceled run never reached, or was working on when it was
// canceled, is listed as skipped too, but the run did not finish it, so it is not done and is named
// on its own.
$tabCount = static fn(TaskMonitorTab ...$tabs): int => array_sum(array_map(
    static fn(TaskMonitorTab $countTab): int => max(0, $tabCounts[$countTab->value] ?? 0),
    $tabs,
));

$total = max($job !== null ? $job->resultTotal : 0, $tabCount(TaskMonitorTab::All));
$notReached = min($notReached, $tabCount(TaskMonitorTab::Skipped));
$canceledWhileWorking = min($canceledWhileWorking, $tabCount(TaskMonitorTab::Skipped) - $notReached);
$unfinished = $notReached + $canceledWhileWorking;
// A run's stored unit counts hold the units it did not finish among the skipped ones, so they come
// off before the skipped units count as done.
$doneByJob = $job !== null ? $job->resultEvaluated + $job->resultFailed + $job->resultSkipped - ($byUnit ? $unfinished : 0) : 0;
$doneByTabs = $tabCount(TaskMonitorTab::Changed, TaskMonitorTab::Related, TaskMonitorTab::Unchanged, TaskMonitorTab::Staged, TaskMonitorTab::Skipped, TaskMonitorTab::Deferred, TaskMonitorTab::Blocked, TaskMonitorTab::Failed) - $unfinished;
$done = min($total, max(0, $doneByJob, $doneByTabs));
$scopeFileCount = $job !== null && !$byUnit ? $job->scopeFileCount : 0;
if ($profile !== TaskResultProfile::System) {
    $scopeFileCount = max($scopeFileCount, $total);
}

// The server's percent is authoritative, because recomputing it from the counts makes the
// bar jump backward when a pull lands between processor updates. Only a completed run is
// forced to 100.
$percent = $job !== null ? max(0, min(100, $job->percent)) : 0;
if ($status === 'completed' || $status === 'completed_with_errors') {
    $percent = 100;
}

$etaText = '';
if ($isActive && $job !== null && $job->startedAt !== null && $job->startedAt !== '' && $percent > 0 && $percent < 100) {
    $startTs = DbClock::parse($job->startedAt);
    if ($startTs !== null) {
        $elapsed = max(1, time() - $startTs);
        $remaining = (int) round(($elapsed / $percent) * (100 - $percent));
        $etaText = DurationFormatter::remaining($remaining);
    }
}

$logLine = $job !== null ? ($job->latestLogLine ?? '') : '';

// A run still working that counts files has its count written again from each push of the run by
// app/task-monitor, hidden until it has counted something. A run that counts seasons or titles
// keeps the count each pull draws, because a push counts files.
$liveCounts = $isActive && $job !== null && !$byUnit;

// One segment per settled outcome, in the tabs' order and colors, each as a share of the
// eligible files. The unfilled track is what is still to come.
$segments = [];
$denominator = max(1, $total);
foreach ([TaskMonitorTab::Changed, TaskMonitorTab::Related, TaskMonitorTab::Unchanged, TaskMonitorTab::Staged, TaskMonitorTab::Skipped, TaskMonitorTab::Deferred, TaskMonitorTab::Blocked, TaskMonitorTab::Failed] as $segmentTab) {
    $count = ($tabCounts[$segmentTab->value] ?? 0) - ($segmentTab === TaskMonitorTab::Skipped ? $unfinished : 0);
    if ($count > 0) {
        $segments[] = ['class' => 'tm-outcome--' . $segmentTab->value, 'percent' => round($count / $denominator * 100, 3)];
    }
}

$notEligible = max(0, $scopeFileCount - $total);
$dryRunLabel = match ($status) {
    'queued' => 'Dry run queued.',
    'starting' => 'Dry run starting.',
    'failed' => 'Dry run failed.',
    'canceled' => 'Dry run canceled.',
    default => $isActive ? 'Dry run in progress.' : 'Dry run finished.',
};
?>
<div class="tm-progress"
     id="task-monitor-progress"<?= $oob ? ' hx-swap-oob="true"' : '' ?>
     data-job-id="<?= $jobId ?>"
     data-job-status="<?= ViewEscape::escape($status) ?>"
     data-server-percent="<?= $percent ?>"
     data-done="<?= $done ?>"
     data-started-at="<?= ViewEscape::escape($startedAtIso) ?>">
    <div class="tm-progress-line">
        <span class="tm-progress-pct" id="task-monitor-progress-pct"><?= $percent ?>%</span>
        <?php if ($liveCounts): ?>
            <span class="tm-progress-counts" data-live-counts data-noun-one="<?= ViewEscape::escape($wording->itemNoun(1)) ?>" data-noun-many="<?= ViewEscape::escape($wording->itemNoun(2)) ?>"<?= $total > 0 ? '' : ' hidden' ?>>
                <strong data-live-done><?= ViewEscape::escape(CountFormatter::format($done)) ?></strong> of <strong data-live-whole><?= ViewEscape::escape(CountFormatter::format($total)) ?></strong> <span data-live-noun><?= ViewEscape::escape($wording->itemNoun($total)) ?></span>
            </span>
        <?php elseif ($total > 0): ?>
            <span class="tm-progress-counts">
                <strong><?= ViewEscape::escape(CountFormatter::format($done)) ?></strong> of <strong><?= ViewEscape::escape(CountFormatter::format($total)) ?></strong> <?= ViewEscape::escape($wording->itemNoun($total)) ?>
            </span>
        <?php endif; ?>
        <?php if ($notReached > 0): ?>
            <span class="tm-progress-scope"><?= ViewEscape::escape($wording->items($notReached) . ($notReached === 1 ? ' was' : ' were')) ?> not reached before the run was canceled</span>
        <?php endif; ?>
        <?php if ($canceledWhileWorking > 0): ?>
            <span class="tm-progress-scope"><?= ViewEscape::escape($wording->items($canceledWhileWorking) . ($canceledWhileWorking === 1 ? ' was canceled while the run was working on it' : ' were canceled while the run was working on them')) ?></span>
        <?php endif; ?>
        <?php if ($notEligible > 0): ?>
            <span class="tm-progress-scope"><?= ViewEscape::escape(CountFormatter::format($scopeFileCount)) ?> found, <?= ViewEscape::escape(CountFormatter::format($notEligible)) ?> did not match the input rules</span>
        <?php endif; ?>
        <span class="tm-progress-state">
            <span id="task-monitor-progress-eta" class="tm-progress-eta"><?= ViewEscape::escape($etaText) ?></span>
        </span>
    </div>
    <?php $stagedCount = $tabCounts[TaskMonitorTab::Staged->value] ?? 0; ?>
    <?php if ((bool) ($dryRun ?? $job?->isDryRun() ?? false)): ?>
        <?= Callout::open(icon: Icon::RunDry, small: true, extra: 'tm-dry-run-notice') ?>
            <div><strong><?= ViewEscape::escape($dryRunLabel) ?></strong> <?= ViewEscape::escape(ucfirst($wording->itemNoun(2))) ?> stay unchanged.<?= ViewEscape::escape(!$isActive && $job !== null ? ' ' . $wording->items($job->resultWouldChange) . ' would change.' : '') ?></div>
        <?= Callout::close() ?>
    <?php endif; ?>
    <?php if ($stagedCount > 0 && in_array($status, ['completed', 'completed_with_errors'], true)): ?>
        <?= Callout::open(icon: Icon::StatusInfo, small: true, extra: 'tm-staged-complete') ?>
            <span><?= ViewEscape::escape($wording->items($stagedCount) . ($stagedCount === 1 ? ' is' : ' are')) ?> ready in <?= OptionName::html('Staged Files') ?>.</span>
        <?= Callout::close() ?>
    <?php endif; ?>
    <?= Progress::segments($segments, attributes: [
        'role' => 'img',
        'aria-label' => CountFormatter::format($done) . ' of ' . $wording->items($total) . ' done',
    ], extra: 'tm-bar') ?>
    <div class="tm-progress-log-row">
        <span id="task-monitor-progress-log"
              class="task-monitor-progress-log"<?= ($isActive && $logLine !== '') ? '' : ' style="display:none"' ?>
              data-tooltip="<?= ViewEscape::escape($logLine) ?>">
            <i class="<?= Icon::BusySpinner->classes() ?> fa-spin task-monitor-progress-log-icon"></i> <?= ViewEscape::escape($logLine) ?>
        </span>
    </div>
</div>
