<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Tasks\Execution\History\BlockedFileCounts;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Jobs\RunningScanIntake;
use App\Tasks\Jobs\TaskDashboardKind;
use App\Tasks\Jobs\TaskHistorySummary;
use App\Tasks\Jobs\TaskJobRepository;
use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Models\TaskFailureReasons;
use App\Web\Models\TaskJobActions;
use App\Web\Models\TaskRunLinks;
use App\Web\Presenters\ActiveNowCards;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\LibraryAccessLink;
use App\Web\Presenters\LockUndoButton;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\Progress;
use App\Web\Presenters\QueuedRunWaits;
use App\Web\Presenters\RenameUndoButton;
use App\Web\Presenters\RowMenu;
use App\Web\Presenters\ScriptTaskBadge;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\StagedCopyNames;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\TaskDashboardRowPresenter;
use App\Web\Presenters\TaskLogLink;
use App\Web\Presenters\TaskMonitorSidePanel;
use App\Web\Presenters\TaskResultPresenter;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The Task Dashboard content.
 *
 * Returned by `GET /partials/task-dashboard` (HTMX). Renders the activity UI:
 * Active Now cards, summary pills, a toolbar, and a history list.
 *
 * Variables injected by the controller:
 *
 * @param array<int, \App\Tasks\Jobs\TaskJob> $jobs Paginated job rows (history list).
 * @param array<int, \App\Tasks\Jobs\TaskJob> $activeJobs Every active (running, queued or
 *        starting) job, unpaginated and independent of $jobs, so the "Active Now" section's
 *        count does not depend on where an active job lands in the paginated history query.
 * @param array<int, \App\Tasks\Jobs\TaskJob> $endedJobs The runs that ended in the last
 *        {@see ActiveNowCards::LEAVE_AFTER_SECONDS}, whose cards stay that long after they end.
 * @param int $now The time the cards' waits are measured from, as a Unix timestamp, the clock's when absent.
 * @param bool $activeNowOn Whether Active Now shows its cards, which this browser remembers.
 * @param \App\Tasks\Jobs\RunningScanIntake $scanIntake The queued scans a running scan takes
 *        in. Each keeps its card, which names the scan it joins, and the running scan's card
 *        says how many folders it takes in.
 * @param array<int, string> $scanSources The sources of each scan that later launches joined, and of
 *        the queued scans a running scan takes in, by job id.
 * @param \App\Tasks\Jobs\TaskHistorySummary $summary Counts per status, unreviewed error counts and the review lines.
 * @param bool $showReviewed Whether the error filters list reviewed runs too.
 * @param int $page Current page (>=1).
 * @param int $pageSize Rows per page, within the registry's Task Dashboard bounds.
 * @param int $totalCount Total matching jobs.
 * @param int $totalPages Total pages.
 * @param string $status Active status filter ("" = all).
 * @param string $source Active source filter ("" = all).
 * @param string $dateRange Rolling terminal-history range.
 * @param \App\Tasks\Jobs\TaskDashboardKind $kind Whether the history lists user tasks, system tasks or both.
 * @param array<int, BlockedFileCounts> $blockedCounts The files each listed run could not do its work on, by job id.
 * @param array<int, array<string, int>> $waitingCounts The files each listed run skipped because an output waited for them in Staged Files, by job id and the task that made it.
 * @param array<int, int> $stagedCounts Files each listed run still has waiting in Staged Files, by job id.
 * @param \App\Web\Models\TaskRunLinks $runLinks Each listed run's retries and an error run's later clean run.
 * @param \App\Web\Models\TaskFailureReasons $failureReasons Why each error run whose message only repeats its counts failed.
 * @param \App\Web\Presenters\StagedCopyNames $stagedCopyNames The video of each copy a listed run takes that waits in
 *        Staged Files, which a path line names in the copy's place.
 * @param list<string> $selfRetryingTasks The tasks that queue their deferred files again by
 *        themselves, whose rows offer no Retry Deferred Files, because Tabularr already does it.
 */

/** @var array<int, \App\Tasks\Jobs\TaskJob> $jobs */
$jobs = is_array($jobs ?? null) ? $jobs : [];
/** @var array<int, \App\Tasks\Jobs\TaskJob> $activeJobs */
$activeJobs = is_array($activeJobs ?? null) ? $activeJobs : [];
/** @var array<int, \App\Tasks\Jobs\TaskJob> $endedJobs */
$endedJobs = is_array($endedJobs ?? null) ? $endedJobs : [];
$activeNow = ActiveNowCards::of(array_values($activeJobs), array_values($endedJobs), is_int($now ?? null) ? $now : time(), ($activeNowOn ?? true) !== false);
$scanIntake = ($scanIntake ?? null) instanceof RunningScanIntake ? $scanIntake : new RunningScanIntake();
/** @var QueuedRunWaits $queuedWaits What holds back each queued run, which its card names. */
$queuedWaits = ($queuedWaits ?? null) instanceof QueuedRunWaits ? $queuedWaits : QueuedRunWaits::none();
/** @var array<int, string> $activeTaskKeys The task of each active run, by job id, so a joining scan's card names the running scan's task. */
$activeTaskKeys = [];
foreach ($activeJobs as $activeJob) {
    $activeTaskKeys[$activeJob->id] = $activeJob->taskKey;
}
/** @var array<int, string> $scanSources */
$scanSources = is_array($scanSources ?? null) ? $scanSources : [];
$summary = ($summary ?? null) instanceof TaskHistorySummary ? $summary : new TaskHistorySummary();
$showReviewed = (bool) ($showReviewed ?? false);
$page = max(1, Cast::toInt($page ?? 1));
$pageSize = max(SettingsRegistry::TASK_DASHBOARD_PAGE_SIZE_MIN, min(SettingsRegistry::TASK_DASHBOARD_PAGE_SIZE_MAX, Cast::toInt($pageSize ?? SettingsRegistry::defaultFor('task_dashboard.page_size'))));
$totalCount = Cast::toInt($totalCount ?? 0);
$totalPages = max(1, Cast::toInt($totalPages ?? 1));
$status = Cast::toString($status ?? '');
$source = Cast::toString($source ?? '');
$search = Cast::toString($search ?? '');
/** @var array<string, string> $taskLabels */
$taskLabels = is_array($taskLabels ?? null) ? $taskLabels : [];
/** @var array<string, bool> $systemTasks The system tasks, by key. */
$systemTasks = is_array($systemTasks ?? null) ? $systemTasks : [];
/** @var array<string, bool> $scriptTasks The script tasks, by key, whatever their state. */
$scriptTasks = is_array($scriptTasks ?? null) ? $scriptTasks : [];
$dateRange = Cast::toString($dateRange ?? 'month');
$dateRanges = [
    ['day', 'Day', 'Last 24 hours'],
    ['week', 'Week', 'Last 7 days'],
    ['month', 'Month', 'Last 30 days'],
    ['year', 'Year', 'Last 365 days'],
    ['all', 'All', 'All task history'],
];
if (!in_array($dateRange, array_column($dateRanges, 0), true)) {
    $dateRange = 'month';
}
$kind = ($kind ?? null) instanceof TaskDashboardKind ? $kind : TaskDashboardKind::All;

$dateFormatter = $dateFormatter ?? null;
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */

/**
 * Which per-job actions lead somewhere, and which body the monitor opens.
 *
 * The log button is rendered disabled and dimmed when a run captured no output rather
 * than removed. Its absence would be a layout jump, and its presence tells the reader
 * the action exists but has nothing to show for this run.
 *
 * The monitor is never dimmed. See {@see \App\Web\Models\TaskJobActions::monitorMode()}.
 *
 * @var \App\Web\Models\TaskJobActions $jobActions
 */
/** @var array<int, int> $stagedCounts */
$stagedCounts = is_array($stagedCounts ?? null) ? $stagedCounts : [];
/** @var array<int, BlockedFileCounts> $blockedCounts */
$blockedCounts = is_array($blockedCounts ?? null) ? $blockedCounts : [];
/** @var array<int, array<string, int>> $waitingCounts */
$waitingCounts = is_array($waitingCounts ?? null) ? $waitingCounts : [];
$jobActions = ($jobActions ?? null) instanceof TaskJobActions
    ? $jobActions
    : TaskJobActions::none();
$runLinks = ($runLinks ?? null) instanceof TaskRunLinks ? $runLinks : TaskRunLinks::none();
$stagedCopyNames = ($stagedCopyNames ?? null) instanceof StagedCopyNames ? $stagedCopyNames : StagedCopyNames::none();
$failureReasons = ($failureReasons ?? null) instanceof TaskFailureReasons ? $failureReasons : TaskFailureReasons::none();

/** @var array<string, TaskResultSnapshot> $resultSnapshots */
$resultSnapshots = is_array($resultSnapshots ?? null) ? $resultSnapshots : [];

/** @var array<string, bool> $writingTasks */
$writingTasks = is_array($writingTasks ?? null) ? $writingTasks : [];
/** @var list<string> $selfRetryingTasks */
$selfRetryingTasks = is_array($selfRetryingTasks ?? null) ? array_values($selfRetryingTasks) : [];
$readOnlyNow = (bool) ($libraryReadOnly ?? false);
/** @var TaskResultPresenter $resultPresenter */
$resultPresenter = ($resultPresenter ?? null) instanceof TaskResultPresenter
    ? $resultPresenter
    : new TaskResultPresenter();
/** @var TaskDashboardRowPresenter $rowPresenter */
$rowPresenter = $rowPresenter ?? new TaskDashboardRowPresenter();

// The target-path partial inherits the path display helpers through this scope.
require __DIR__ . '/_path-display.php';
/** @var callable(string): string $showPath */

$historyRows = $rowPresenter->historyRows($jobs, $failureReasons);
// Read Only turns off Retry and Undo on the runs of a task that changes files, and the list
// says so once, above the rows, with the link to the switch.
$historyAccessRefused = false;
foreach ($historyRows as $historyRow) {
    $historyAccessRefused = $historyAccessRefused || $rowPresenter->retryRefused($historyRow->head()->taskKey, $readOnlyNow, $writingTasks);
}
$activeTotal = 0;
foreach (JobLifecycle::cases() as $lifecycle) {
    if ($lifecycle->isUnfinished()) {
        $activeTotal += $rowPresenter->summaryCount($lifecycle->value, $summary);
    }
}
// Grand total is always derived from the unfiltered status summary, so the
// "All" pill count stays stable regardless of the active status filter.
// completed_with_errors is a distinct terminal state, a run that finished but had
// item failures. It has its own pill and is tallied here too, or the "All" count
// would undercount those jobs.
$grandTotal = $activeTotal + $rowPresenter->summaryCount('completed', $summary) + $rowPresenter->summaryCount('completed_with_errors', $summary)
        + $rowPresenter->summaryCount('failed', $summary) + $rowPresenter->summaryCount('canceled', $summary);

// Pill definitions: [css-status (drives color through .td-is-*), label,
// summary-key-or-null, query-status (sent as the ?status= filter)]. The "Active" pill
// filters on the pseudo-status "active", which includes queued and active runs through
// TaskJobRepository, rather than the literal "running" status, so clicking it shows
// queued and starting jobs in the history list too.
$pills = [
        ['', 'All', null, ''],
        ['running', 'Active', null, 'active'],
        ['completed', 'Completed', 'completed', 'completed'],
        ['completed_with_errors', 'With errors', 'completed_with_errors', 'completed_with_errors'],
        ['failed', 'Failed', 'failed', 'failed'],
        ['canceled', 'Canceled', 'canceled', 'canceled'],
];

// The error chips count the runs nobody has reviewed yet, and All keeps counting every run.
$errorFilter = in_array($status, [...TaskJobRepository::ERROR_STATUSES, TaskJobRepository::ERROR_PSEUDO_STATUS], true);
$hiddenReviewed = $errorFilter && !$showReviewed ? $summary->reviewedMatching : 0;
// Review All marks the unreviewed runs the filter matches, which is the whole list unless
// reviewed runs are shown too.
$unreviewedMatching = $errorFilter ? max(0, $totalCount - ($showReviewed ? $summary->reviewedMatching : 0)) : 0;
$olderUnreviewed = $errorFilter ? $summary->olderUnreviewed : 0;
// Whether the runs the filter matches may hold an unfinished one, which the status overrides
// after Select All need. The summary counts unfinished runs without the search, so a search
// can show the overrides for a set that holds none, and the toast then says so.
$matchingUnfinished = $activeTotal > 0 && ($status === '' || $status === 'active'
    || JobLifecycle::tryFrom($status)?->isUnfinished() === true);
?>
<div id="task-activity-content">
    <input type="hidden" name="trigger_source" value="<?= ViewEscape::escape($source) ?>">
    <?php /* The page head's Active Now switch writes this field, so every later read of the region keeps the choice. */ ?>
    <input type="hidden" name="active_now" value="<?= $activeNow->on ? 'on' : 'off' ?>">

    <?php
    /*
     * Active Now cards. Shown whenever a card shows, regardless of the history status filter,
     * so filtering the history list never makes the active section, and so the page header,
     * jump around. ActiveNowCards decides which runs have a card, which of those show, and their
     * order, oldest first, so a new card is added at the end and the cards after one that leaves
     * move left. The region says when a card shows or leaves next, which is when
     * task-activity-refresh.js reads it again. A card not shown yet is drawn hidden, so the live
     * updates keep it current. The card of a run that waits for its start time is drawn hidden
     * until that time, and marked, so any event of that run, such as its start or a change that
     * brings it forward, reads the region again at once.
     */
    ?>
    <div id="td-active-results"
         hx-disinherit="*"
         hx-get="/partials/task-dashboard"
         hx-trigger="refresh"
         hx-target="this"
         hx-select="#td-active-results"
         hx-swap="outerHTML"
         hx-include="#task-activity-content"
         hx-sync="this:replace"
         data-active-now="<?= $activeNow->on ? 'on' : 'off' ?>"
         data-task-next-change-ms="<?= (int) $activeNow->nextChangeMs ?>"
         data-live-morph>
        <?php if ($activeNow->cards !== []): ?>
        <div class="td-active-now"<?= $activeNow->anyShown() ? '' : ' hidden' ?>>
        <div class="td-region-head">
            <h2 class="td-region-title">Active Now</h2>
            <?php if ($activeNow->shownUnfinished() > 0): ?>
                <?= Badge::html($activeNow->shownUnfinished() . ' active') ?>
            <?php endif; ?>
        </div>
        <div class="td-active-grid">
            <?php foreach ($activeNow->cards as ['job' => $job, 'shown' => $cardShown, 'waitsForStart' => $cardWaitsForStart]):
                [$jobStatus, $jobLabel] = $rowPresenter->normalizeStatus($job->status, $job->cancelRequestedAt);
                $cardEnded = !JobLifecycle::isUnfinishedStatus($job->status);
                $scope = isset($systemTasks[$job->taskKey]) ? 'system' : 'user';
                $percent = max(0, min(100, $job->percent));
                $joiningTaskKey = $activeTaskKeys[$scanIntake->runningJobOf($job->id)] ?? '';
                $joinsLine = $scanIntake->joinsLine($job->id, $taskLabels[$joiningTaskKey] ?? $joiningTaskKey);
                $elapsedSeconds = $jobLabel === 'Queued' || $cardEnded ? null : $rowPresenter->seconds($job->startedAt, null);
                $elapsedText = match (true) {
                    $cardEnded => $rowPresenter->seconds($job->startedAt, $job->finishedAt) !== null ? 'Took ' . $rowPresenter->duration($job->startedAt, $job->finishedAt) : '',
                    $jobLabel === 'Queued' => $joinsLine !== '' ? $joinsLine : 'Waiting…',
                    default => $elapsedSeconds !== null ? $rowPresenter->duration($job->startedAt, null) . ' elapsed' : '',
                };
                $logText = $rowPresenter->cleanLog($queuedWaits->lineFor($job, $job->latestLogLine ?? ''));
                $intakeLine = $scanIntake->lineForRunningJob($job->id);
                $sourcesLine = $scanSources[$job->id] ?? '';
                $pathPreview = array_slice($job->listedTargetPaths(), 0, 3);
                // A run that reports by season or title draws its bar from its units, as its text counts them.
                $barJob = $job->inReportedUnits();
                $bars = $rowPresenter->breakdown(
                    $barJob->resultTotal,
                    $barJob->resultEvaluated,
                    $barJob->resultChanged,
                    $barJob->resultMatched,
                    $barJob->resultWouldChange,
                    $barJob->resultFailed,
                    $barJob->resultSkipped,
                    $jobStatus,
                    $rowPresenter->profileForJob($job, $resultSnapshots),
                    $job->reportUnit->groupsFiles() ? new BlockedFileCounts(unchanged: $job->unitCounts->of(TaskMonitorTab::Blocked)) : new BlockedFileCounts(),
                );
                ?>
                <div id="td-active-job-<?= (int) $job->id ?>"
                     class="card card--flush card--stripe td-run td-is-<?= ViewEscape::escape($jobStatus) ?> is-<?= ViewEscape::escape($jobStatus) ?> is-<?= ViewEscape::escape($scope) ?>"
                     data-task-active-card<?= $cardShown ? '' : ' hidden' ?><?= $cardWaitsForStart ? ' data-task-waits-for-start' : '' ?>
                     <?= RowMenu::row('task-run', ($taskLabels[$job->taskKey] ?? $job->taskKey) . ' #' . (int) $job->id) ?>
                     <?= $job->listedTargetPaths() !== [] ? RowMenu::pathsUrl('/ui/tasks/' . (int) $job->id . '/paths') : '' ?>
                     <?php
                     /**
                      * When the server last heard from this job, in epoch milliseconds.
                      *
                      * Rendered so a freshly-loaded page is already correct. Without it a
                      * card frozen for an hour would look new until the first live event
                      * arrived, and on a wedged job that event never comes, which is the
                      * case the marker exists for. `updated_at` is stored UTC (DbClock),
                      * so it is parsed as UTC.
                      *
                      * The elapsed seconds beside it say how long a started run has run, and
                      * task-activity-refresh.js counts on from them every second.
                      */
                     $updatedAtMs = strtotime($job->updatedAt . ' UTC');
                     ?>
                     <?= $updatedAtMs !== false ? 'data-task-last-event-at="' . ((int) $updatedAtMs * 1000) . '"' : '' ?><?= $elapsedSeconds !== null ? ' data-task-elapsed-seconds="' . ((int) $elapsedSeconds) . '"' : '' ?>
                     data-task-status="<?= ViewEscape::escape($jobStatus) ?>">
                    <div class="td-run-head">
                        <div class="td-run-title-wrap">
                            <span class="td-run-id">Task #<?= (int) $job->id ?></span>
                            <h3 class="td-run-title"><?= ViewEscape::escape($taskLabels[$job->taskKey] ?? $job->taskKey) ?></h3>
                        </div>
                        <?= isset($scriptTasks[$job->taskKey]) ? ScriptTaskBadge::html() : '' ?><?= $rowPresenter->dryRunBadge($job) ?>
                        <?= $rowPresenter->catchUpBadge($job) ?>
                        <?= Badge::html($jobLabel, BadgeTone::Data, extra: 'td-run-status') ?>
                    </div>

                    <div class="td-run-progress">
                        <div class="td-progress-row">
                            <span class="td-progress-pct"><?= $percent ?>%</span>
                            <span class="td-progress-elapsed"><?= ViewEscape::escape($elapsedText) ?></span>
                        </div>
                        <?= Progress::html((float) $percent, busy: in_array($jobStatus, ['queued', 'starting'], true)) ?>
                    </div>

                    <div class="td-run-results">
                        <div class="td-tally">
                            <span class="td-tally-summary"<?php if ($rowPresenter->liveTallyWord($job, $resultSnapshots) !== null): ?> data-live-tally="<?= ViewEscape::escape((string) $rowPresenter->liveTallyWord($job, $resultSnapshots)) ?>"<?php endif; ?><?= ValueTitle::attribute($rowPresenter->resultSummary($job, $resultSnapshots, $resultPresenter)) ?>><?php foreach ($rowPresenter->resultSummaryLines($job, $resultSnapshots, $resultPresenter) as $summaryLine): ?><span class="td-summary-line"><?= OptionName::marked($summaryLine) ?></span><?php endforeach; ?></span>
                        </div>
                        <?php
                        // A card whose bar the page draws again from each push has its bar from the
                        // start, hidden until the run has counted something, so its first count has
                        // a bar to fill. Its parts are the ones breakdown() gives a counting run.
                        $liveBar = $rowPresenter->liveBar($job, $resultSnapshots);
                        if ($liveBar !== null && $bars === []) {
                            $bars = array_map(static fn(string $class): array => ['class' => $class, 'percent' => 0.0], ['td-breakdown-ok', 'td-breakdown-neutral', 'td-breakdown-fail', 'td-breakdown-skip']);
                        }
                        ?>
                        <?php if ($bars !== []): ?>
                            <?= Progress::segments($bars, small: true, attributes: $liveBar !== null ? ['data-live-bar' => $liveBar, ...($barJob->resultTotal > 0 ? [] : ['hidden' => true])] : []) ?>
                        <?php endif; ?>
                    </div>

                    <div class="td-run-detail">
                        <?php $targetDescription = TaskMonitorSidePanel::targetDescription($job, $dateFormatter); ?>
                        <?php if ($targetDescription !== ''): ?>
                            <div class="td-detail-row"><span class="td-detail-label">Target</span><span class="td-detail-value td-target-summary"><?= OptionName::marked($targetDescription) ?></span></div>
                        <?php endif; ?>
                        <?php if ($pathPreview !== []): ?>
                            <div class="td-detail-row">
                                <span class="td-detail-label">Path</span>
                                <div class="td-path-stack">
                                    <?php foreach ($pathPreview as $p): $copyLabel = $stagedCopyNames->label($job->id, $p); ?>
                                        <span class="td-path-line<?= $copyLabel !== null ? ' is-staged-copy' : '' ?>"<?= ValueTitle::attribute($copyLabel !== null ? NameMark::plain($copyLabel) : $showPath($p)) ?>><?= $copyLabel !== null ? OptionName::marked($copyLabel) : ViewEscape::shownPath($showPath($p)) ?></span>
                                    <?php endforeach; ?>
                                    <?php
                                    // Collapsed state of the disclosure, rendered by the same
                                    // partial the toggle endpoint returns, so one authority
                                    // serves both halves of the show/hide pair.
                                    $pathsJobId = $job->id;
                                    $pathsExpanded = false;
                                    $paths = array_slice($job->targetPaths, 3);
                                    include __DIR__ . '/task-paths-more.php';
                                    ?>
                                </div>
                            </div>
                        <?php endif; ?>
                        <?php if ($sourcesLine !== '' && $intakeLine === ''): ?>
                            <div class="td-detail-row" data-tooltip="Each launch added its folders to this scan rather than queuing another.">
                                <span class="td-detail-label">Sources</span>
                                <span class="td-detail-value is-sentence"><?= ViewEscape::escape($sourcesLine) ?></span>
                            </div>
                        <?php endif; ?>
                        <?php if ($intakeLine !== ''): ?>
                            <div class="td-detail-row" data-tooltip="This scan walks these folders before it finishes.">
                                <span class="td-detail-label">Changes</span>
                                <span class="td-detail-value is-sentence"><?= ViewEscape::escape($intakeLine . ($sourcesLine !== '' ? '. ' . $sourcesLine : '')) ?></span>
                            </div>
                        <?php endif; ?>
                        <?php
                        // The row is drawn before the run writes its first line too, so that line
                        // has a place when a live event brings it. It is always four lines tall, so
                        // the cards in a row line up, and its title shows a longer line whole.
                        ?>
                        <div class="td-detail-row">
                            <span class="td-detail-label">Log</span>
                            <span class="td-detail-value is-log"
                                 <?= ValueTitle::attribute($logText) ?>><?= ViewEscape::escape($logText) ?></span>
                        </div>
                        <?php
                        /**
                         * Filled in by task-activity-refresh.js when this card's line has stood
                         * still or its worker may be stuck. Its own row rather than appended to
                         * the log line, because that text is the server's last word while this
                         * is the browser saying how long ago it was said and what the worker's
                         * pulse says. It is a sentence, so it wraps.
                         */
                        ?>
                        <div class="td-detail-row" data-task-stale-marker hidden>
                            <span class="td-detail-label">Note</span>
                            <span class="td-detail-value is-sentence td-log-stale" data-task-stale-text></span>
                        </div>
                    </div>

                    <div class="td-run-actions">
                        <?php
                        // Always live. The mode decides which body opens and so the
                        // tooltip, because a task with no per-file activity gets the stage
                        // checklist and promising "per-file progress" would describe the
                        // wrong panel, but it never decides whether there is a button.
                        // A job's data is written by its emits, so "has not reported yet"
                        // and "has nothing to report" are indistinguishable from here, and
                        // a scan spends its first minutes in the first of those.
                        $monitorMode = $jobActions->monitorMode($job->id);
                        ?>
                        <button class="btn btn--sm" type="button" data-row-action="monitor"
                                data-tooltip="<?= ViewEscape::escape($monitorMode->buttonTitle()) ?>"
                                hx-get="/partials/task-monitor/<?= (int) $job->id ?>"
                                hx-target="#task-log-modal-anchor"
                                hx-sync="#task-log-modal-anchor:queue last"
                                hx-swap="innerHTML">
                            <?= Icon::TaskMonitor->html(); ?> Monitor
                        </button>
                        <button class="btn btn--sm btn--icon" type="button" data-tooltip="View Log" aria-label="View Log" data-row-action="log"
                                <?= TaskLogLink::attributes((int) $job->id) ?>>
                            <?= Icon::ViewLog->html(); ?>
                        </button>
                        <?php if (!$cardEnded): ?>
                        <button class="btn btn--sm" type="button" data-row-action="cancel"
                                hx-post="/ui/tasks/<?= (int) $job->id ?>/cancel"
                                hx-swap="none"
                                hx-confirm="Task #<?= (int) $job->id ?> stops. Files it already changed stay changed, and a file in progress is not finished."
                                data-confirm-title="Cancel Task"
                                data-confirm-variant="warning"
                                data-confirm-ok="Cancel Task"
                                data-confirm-cancel="Keep Running">
                            <i class="fa-solid fa-stop"></i> Cancel
                        </button>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        </div>
        <?php endif; ?>
    </div>

    <?php
    /*
     * History: header, pills, search, then the list. Always rendered so
     * switching a pill never collapses or expands the header.
     */
    ?>
    <div class="td-history-section">
        <div class="list-toolbar">
            <div class="td-history-head">
                <div class="td-range" role="group" aria-label="History range">
                    <span class="td-range-label">History</span>
                    <div class="segmented-control segmented-control--sm td-range-options">
                        <?php foreach ($dateRanges as [$rangeValue, $rangeLabel, $rangeTitle]): ?>
                            <input type="radio" class="segmented-control__input" id="td-range-<?= ViewEscape::escape($rangeValue) ?>" name="date_range"
                                   value="<?= ViewEscape::escape($rangeValue) ?>"
                                   <?= $dateRange === $rangeValue ? 'checked' : '' ?>
                                   data-action-change="task-dashboard.remember"
                                   hx-get="/partials/task-dashboard"
                                   hx-target="#task-activity-content"
                                   hx-swap="outerHTML"
                                   hx-include="#task-activity-content"
                                   hx-sync="#task-activity-content:replace"
                                   hx-trigger="change"
                                   hx-vals='{"page":"1"}'>
                            <label class="segmented-control__item td-range-option" for="td-range-<?= ViewEscape::escape($rangeValue) ?>" data-tooltip="<?= ViewEscape::escape($rangeTitle) ?>">
                                <?= ViewEscape::escape($rangeLabel) ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php
                /*
                 * The task kind, as grouped buttons of which one is on. A kind change reloads the
                 * whole content, because the status pill counts are scoped to it too.
                 */
                ?>
                <div class="segmented-control segmented-control--sm td-kind-options" role="group" aria-label="Task Kind">
                    <?php foreach (TaskDashboardKind::cases() as $kindOption): ?>
                        <input type="radio" class="segmented-control__input" id="td-kind-<?= ViewEscape::escape($kindOption->value) ?>" name="kind"
                               value="<?= ViewEscape::escape($kindOption->value) ?>"
                               <?= $kind === $kindOption ? 'checked' : '' ?>
                               data-action-change="task-dashboard.remember"
                               hx-get="/partials/task-dashboard"
                               hx-target="#task-activity-content"
                               hx-swap="outerHTML"
                               hx-include="#task-activity-content"
                               hx-sync="#task-activity-content:replace"
                               hx-trigger="change"
                               hx-vals='{"page":"1"}'>
                        <label class="segmented-control__item" for="td-kind-<?= ViewEscape::escape($kindOption->value) ?>"><?= ViewEscape::escape($kindOption->label()) ?></label>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="td-filters">
                <div class="td-filter-chips" id="td-filter-chips">
                    <?php foreach ($pills as [$pillStatus, $pillLabel, $pillKey, $pillQueryStatus]):
                        $isActive = $status === $pillQueryStatus;
                        $isIncluded = $status === TaskJobRepository::ERROR_PSEUDO_STATUS
                            && in_array($pillQueryStatus, TaskJobRepository::ERROR_STATUSES, true);
                        if ($pillQueryStatus === 'active') {
                            $count = $activeTotal;
                        } elseif (in_array($pillQueryStatus, TaskJobRepository::ERROR_STATUSES, true)) {
                            $count = $summary->unreviewedCount($pillQueryStatus);
                        } elseif ($pillKey !== null) {
                            $count = $rowPresenter->summaryCount($pillKey, $summary);
                        } else {
                            $count = $grandTotal;
                        }
                        ?>
                        <?php $pillId = 'td-status-' . ($pillQueryStatus !== '' ? $pillQueryStatus : 'all'); ?>
                        <input type="radio" class="chip__input" name="status"
                               id="<?= ViewEscape::escape($pillId) ?>"
                               value="<?= ViewEscape::escape($pillQueryStatus) ?>"
                               <?= $isActive ? 'checked' : '' ?>
                               hx-get="/partials/task-dashboard"
                               hx-target="#td-history-results"
                               hx-select="#td-history-results"
                               hx-select-oob="#td-filter-chips,#td-review-controls"
                               hx-swap="outerHTML"
                               hx-include="#task-activity-content"
                               hx-sync="#td-history-results:replace"
                               hx-trigger="change"
                               hx-vals="<?= ViewEscape::jsonAttribute(['page' => '1', 'show_reviewed' => '0', 'status' => $pillQueryStatus]) ?>">
                        <label class="chip chip--wash td-status-filter<?= $pillStatus !== '' ? ' td-is-' . ViewEscape::escape($pillStatus) : '' ?><?= $isIncluded ? ' is-active' : '' ?>" for="<?= ViewEscape::escape($pillId) ?>">
                            <?= $pillStatus !== '' ? StateDot::html(StateDotTone::Data) : '' ?>
                            <?= ViewEscape::escape($pillLabel) ?>
                            <span class="chip__count"><?= ViewEscape::escape(CountFormatter::format($count)) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>

                <div class="list-toolbar__end">
                <?= SearchField::open(small: true) ?>
                    <input class="search-field-input" type="search" name="search"
                           id="td-history-search"
                           value="<?= ViewEscape::escape($search) ?>"
                           placeholder="Search task, #id, path, error…"
                           autocomplete="off"
                           hx-get="/partials/task-dashboard"
                           hx-target="#td-history-results"
                           hx-select="#td-history-results"
                           hx-select-oob="#td-review-controls"
                           hx-swap="outerHTML"
                           hx-include="#task-activity-content"
                           hx-sync="#td-history-results:replace"
                           hx-trigger="input changed delay:400ms, search"
                           hx-vals='{"page":"1"}'>
                <?= SearchField::close() ?>
                <?php
                /*
                 * Review All, on the error filters. It follows the status and the search, so every
                 * history reload carries it out of band. It marks every unreviewed run the filter
                 * matches, on every page.
                 */
                ?>
                <div class="td-review-controls" id="td-review-controls">
                    <?php
                    // The health alert's combined filter checks no radio, so this field carries its
                    // status through a search or a page change. A chip click overrides it.
                    if ($status === TaskJobRepository::ERROR_PSEUDO_STATUS): ?>
                        <input type="hidden" name="status" value="<?= ViewEscape::escape($status) ?>">
                    <?php endif; ?>
                    <?php if ($errorFilter && $unreviewedMatching > 0): ?>
                        <button class="btn btn--sm" type="button"
                                data-action="dashboard.review-all"
                                data-count="<?= $unreviewedMatching ?>"
                                data-tooltip="Mark every unreviewed run this filter matches reviewed">
                            <?= Icon::Reviewed->html() ?> Review All
                        </button>
                    <?php endif; ?>
                </div>
                </div>
            </div>
        </div>

        <?php
        /*
         * Bulk-action bar and history list, as compact rows.
         */
        ?>

        <div id="td-history-results"
             hx-disinherit="*"
             hx-get="/partials/task-dashboard"
             hx-trigger="refresh"
             hx-target="this"
             hx-select="#td-history-results"
             hx-select-oob="#td-filter-chips,#td-review-controls"
             hx-swap="outerHTML"
             hx-include="#task-activity-content"
             hx-sync="this:replace"
             data-live-morph>
            <input type="hidden" name="page" id="task-activity-page" value="<?= $page ?>">
            <input type="hidden" name="show_reviewed" value="<?= $showReviewed ? '1' : '0' ?>">
            <?= $historyAccessRefused ? LibraryAccessLink::callout('Retry and Undo are off for tasks that change files', extra: 'td-access-notice') : '' ?><div class="card card--flush td-history-list<?= $errorFilter ? ' is-review-list' : '' ?>">
            <?php if ($historyRows === []): ?>
                <?= EmptyState::line($hiddenReviewed > 0 ? 'No unreviewed errors.' : 'No matching tasks.') ?>
            <?php else: ?>
                <div class="list-head td-row-header">
                    <div class="td-row-check">
                        <label class="checkbox-hit-area"><input type="checkbox" id="td-select-all" data-tooltip="Select all visible" aria-label="Select all visible tasks"
                               data-action-change="dashboard.select-all"><span class="checkbox-hit-area__ring"></span></label>
                    </div>
                    <span></span>
                    <span class="td-row-header-label">Task</span>
                    <span class="td-row-header-label">Results</span>
                    <span class="td-row-header-label" style="text-align: right">When</span>
                    <span class="td-row-header-label" style="text-align: right">Actions</span>
                </div>
                <?php foreach ($historyRows as $row):
                    $job = $row->head();
                    $rowJobIds = implode(',', $row->jobIds());
                    [$jobStatus, $jobLabel] = $rowPresenter->normalizeStatus($job->status, $job->cancelRequestedAt);
                    // A task that looks at its busy files again by itself has not stopped short, so
                    // its run is never Nothing done, which asks a person to act.
                    $nothingDone = $job->accomplishedNothingBecauseFilesWereBusy() && !in_array($job->taskKey, $selfRetryingTasks, true);
                    if ($nothingDone) {
                        $jobLabel = 'Nothing done';
                    }
                    // A run that reports by season or title draws its bar from its units, as its text counts them.
                    $barJob = $job->inReportedUnits();
                    $bars = $rowPresenter->breakdown(
                        $barJob->resultTotal,
                        $barJob->resultEvaluated,
                        $barJob->resultChanged,
                        $barJob->resultMatched,
                        $barJob->resultWouldChange,
                        $barJob->resultFailed,
                        $barJob->resultSkipped,
                        $jobStatus,
                        $rowPresenter->profileForJob($job, $resultSnapshots),
                        $job->reportUnit->groupsFiles() ? new BlockedFileCounts(unchanged: $job->unitCounts->of(TaskMonitorTab::Blocked)) : ($blockedCounts[$job->id] ?? new BlockedFileCounts()),
                    );
                    $isActiveJob = JobLifecycle::isUnfinishedStatus($jobStatus);
                    $jobStaged = $stagedCounts[$job->id] ?? 0;
                    $stagedLine = CountFormatter::format($jobStaged) . ' staged';
                    // A result that only repeats the status beside it says nothing.
                    $summaryLines = $isActiveJob
                        ? [max(0, min(100, $job->percent)) . '% complete']
                        : array_values(array_diff($rowPresenter->resultSummaryLines($job, $resultSnapshots, $resultPresenter, $jobStaged, $blockedCounts[$job->id] ?? null), [$jobLabel]));
                    // A finished job with no finished_at falls back to updated_at, its
                    // last progress write, within a second of the real end. Without the
                    // fallback $duration counts to now, so a three-minute job reads "37h"
                    // the day after it ran. Only historical rows can hit this, and they
                    // are undeletable, because JobsPruner only removes rows that have a
                    // finished_at, so the fallback is permanent.
                    $endedAt = $job->finishedAt ?? ($isActiveJob ? null : $job->updatedAt);
                    $dur = $rowPresenter->duration($job->startedAt, $endedAt);
                    $summaryText = $rowPresenter->resultSummary($job, $resultSnapshots, $resultPresenter, $jobStaged, $blockedCounts[$job->id] ?? null);
                    $rel = $dateFormatter !== null ? $dateFormatter->eventHtml($job->updatedAt) : ViewEscape::escape($job->updatedAt);
                    $pathPreview = array_slice($job->listedTargetPaths(), 0, 3);
                    ['error' => $errText, 'notice' => $noticeText] = $rowPresenter->rowMessages($job, $failureReasons, $resultPresenter, $resultSnapshots);
                    // A failure reason can carry a whole path, so the notice clips it as the
                    // error line does. A stored notice is shown whole.
                    $noticeShown = $failureReasons->describe($job->id) !== null && mb_strlen($noticeText) > 120
                        ? mb_substr($noticeText, 0, 120) . '…'
                        : $noticeText;
                    // A system task has no target paths, so the row's subtitle slot would
                    // otherwise be blank while its closing sentence, the only place it says
                    // what it did, such as "13,800 titles, 138,000 files", sat unread in
                    // the log modal. Counts-bearing tasks keep their path stack.
                    $logLine = $rowPresenter->lastLine($job, $jobLabel, $noticeText, $resultPresenter, $resultSnapshots);
                    $closingLine = $rowPresenter->closingLineBeforeFolders($job, $jobLabel, isset($systemTasks[$job->taskKey]), $noticeText, $resultPresenter, $resultSnapshots);
                    // A canceled run says under its name what it did before it stopped, in place of
                    // its last log line, which only says Canceled again.
                    $canceledLine = $rowPresenter->canceledLine($job, $resultSnapshots, $resultPresenter);
                    if ($canceledLine !== '') {
                        $logLine = $canceledLine;
                        $closingLine = $canceledLine;
                    }
                    $rowProgress = max(0, min(100, $job->percent));
                    ?>
                    <div id="td-history-job-<?= (int) $job->id ?>"
                         class="td-row<?= $nothingDone ? ' td-is-nothing-done' : '' ?> td-is-<?= ViewEscape::escape($jobStatus) ?><?= $row->allReviewed() ? ' is-reviewed' : '' ?>"
                         data-task-status="<?= ViewEscape::escape($jobStatus) ?>"
                         <?= RowMenu::row('task-run', ($taskLabels[$job->taskKey] ?? $job->taskKey) . ' #' . (int) $job->id) ?>
                         <?= $job->listedTargetPaths() !== [] ? RowMenu::pathsUrl('/ui/tasks/' . (int) $job->id . '/paths') : '' ?>>
                        <?php
                        // A group's checkbox selects every run in it. Groups hold finished
                        // error runs only, so a group is never unfinished.
                        $checkLabel = $row->isGroup()
                            ? 'Select task #' . (int) $job->id . ' and ' . CountFormatter::withNoun($row->count() - 1, 'earlier run', 'earlier runs')
                            : 'Select task #' . (int) $job->id;
                        ?>
                        <div class="td-row-check">
                            <label class="checkbox-hit-area"><input type="checkbox" class="td-row-checkbox" data-job-id="<?= (int) $job->id ?>"<?= $row->isGroup() ? ' data-job-ids="' . ViewEscape::escape($rowJobIds) . '"' : '' ?> aria-label="<?= ViewEscape::escape($checkLabel) ?>"
                                   <?= $isActiveJob ? 'data-unfinished="1" ' : '' ?>data-action-change="dashboard.row-toggle"><span class="checkbox-hit-area__ring"></span></label>
                        </div>
                        <div class="td-row-status">
                            <span class="td-row-status-dot"><?= StateDot::html(StateDotTone::Data) ?></span>
                            <span class="td-row-status-text"><?= ViewEscape::escape($jobLabel) ?></span>
                        </div>
                        <div class="td-row-main">
                            <div class="td-row-title">
                                <?= ViewEscape::escape($taskLabels[$job->taskKey] ?? $job->taskKey) ?>
                                <span class="td-row-id">#<?= (int) $job->id ?></span>
                                <?= isset($scriptTasks[$job->taskKey]) ? ScriptTaskBadge::html() : '' ?><?php if ($row->isGroup()): ?>
                                    <?= Badge::html('×' . CountFormatter::format($row->count()), BadgeTone::Data, extra: 'td-row-repeat', attributes: ['data-tooltip' => CountFormatter::withNoun($row->count(), 'run', 'runs') . ' in a row ended with this message']) ?>
                                <?php endif; ?>
                                <?= $rowPresenter->dryRunBadge($job) ?>
                                <?= $rowPresenter->catchUpBadge($job) ?>
                                <?= $rowPresenter->reviewedBadge($job, $dateFormatter, $runLinks) ?>
                                <?php if ($job->retryOfJobId !== null): ?>
                                    <span class="td-row-link"><?= $job->ranAgain() ? 'Run again from' : 'Retry of' ?> <?= $rowPresenter->runLink($job->retryOfJobId) ?></span>
                                <?php endif; ?>
                                <?php if ($job->realRunOfJobId !== null): ?>
                                    <span class="td-row-link">Real run of <?= $rowPresenter->runLink($job->realRunOfJobId) ?></span>
                                <?php endif; ?>
                                <?php $newestRetry = $runLinks->newestRetryOf($job->id); ?>
                                <?php if ($newestRetry !== null): ?>
                                    <span class="td-row-link"><?= $runLinks->ranAgain($newestRetry) ? 'Ran again as' : 'Retried as' ?> <?= $rowPresenter->runLink($newestRetry) ?></span>
                                <?php endif; ?>
                            </div>
                            <?php $laterSuccess = $runLinks->laterSuccessOf($job->id); ?>
                            <?php if ($laterSuccess !== null): ?>
                                <div class="td-row-link">A later run succeeded, <?= $rowPresenter->runLink($laterSuccess) ?></div>
                            <?php endif; ?>
                            <?php $targetDescription = TaskMonitorSidePanel::targetDescription($job, $dateFormatter); ?>
                            <?php if ($targetDescription !== ''): ?>
                                <div class="td-row-log td-target-summary"><?= OptionName::marked($targetDescription) ?></div>
                            <?php endif; ?>
                            <?php if ($noticeText !== ''): ?>
                                <?= InlineStatus::html($noticeShown, StatusTone::Warning, small: true, attributes: ['data-tooltip' => $noticeText], extra: 'td-row-notice', twoLines: true) ?>
                            <?php endif; ?>
                            <?php $waitingLine = $rowPresenter->waitingInStagedFilesLine($waitingCounts[$job->id] ?? []); ?>
                            <?php if ($waitingLine !== ''): ?>
                                <?= InlineStatus::html($waitingLine, small: true, extra: 'td-row-notice', twoLines: true) ?>
                            <?php endif; ?>
                            <?php if ($errText !== ''): ?>
                                <div class="td-row-error">
                                    <span class="td-row-error-text"<?= ValueTitle::attribute($errText) ?>><?= OptionName::marked($rowPresenter->errorLine($errText)) ?></span>
                                    <?php /* The copy holds the whole error, even past the row's limit, because
                                             the tail an ellipsis drops is where a stack-shaped message says what
                                             failed. */ ?>
                                    <button class="btn btn--icon btn--xs btn--quiet" type="button" data-tooltip="Copy error"
                                            data-action="clipboard.copy"
                                            data-copy-text="<?= ViewEscape::escape($errText) ?>">
                                        <i class="<?= Icon::CopyOutline->classes() ?>"></i>
                                    </button>
                                </div>
                            <?php elseif ($pathPreview !== []): ?>
                                <?php if ($closingLine !== ''): ?>
                                    <div class="td-row-log"<?= ValueTitle::attribute($closingLine) ?>><?= ViewEscape::escape($closingLine) ?></div>
                                <?php endif; ?>
                                <div class="td-path-stack">
                                    <?php foreach ($pathPreview as $p): $copyLabel = $stagedCopyNames->label($job->id, $p); ?>
                                        <span class="td-path-line<?= $copyLabel !== null ? ' is-staged-copy' : '' ?>"<?= ValueTitle::attribute($copyLabel !== null ? NameMark::plain($copyLabel) : $showPath($p)) ?>><?= $copyLabel !== null ? OptionName::marked($copyLabel) : ViewEscape::shownPath($showPath($p)) ?></span>
                                    <?php endforeach; ?>
                                    <?php
                                    $pathsJobId = $job->id;
                                    $pathsExpanded = false;
                                    $paths = array_slice($job->targetPaths, 3);
                                    include __DIR__ . '/task-paths-more.php';
                                    ?>
                                </div>
                            <?php elseif ($logLine !== ''): ?>
                                <div class="td-row-log"<?= ValueTitle::attribute($logLine) ?>><?= ViewEscape::escape($logLine) ?></div>
                            <?php endif; ?>
                            <?php if ($row->isGroup()): ?>
                                <?php /* The other runs of the group, newest first. The row's time and actions are the newest run's. */ ?>
                                <div class="td-row-group">
                                    <details class="reference-disclosure" data-job-ids="<?= ViewEscape::escape($rowJobIds) ?>">
                                        <summary><?= ViewEscape::escape(CountFormatter::withNoun($row->count() - 1, 'earlier run', 'earlier runs')) ?></summary>
                                        <ul class="td-row-group-list">
                                            <?php foreach ($row->others() as $other): ?>
                                                <li class="td-row-group-run">
                                                    <?= $rowPresenter->runLink($other->id) ?>
                                                    <span class="td-row-rel"><?= $dateFormatter !== null ? $dateFormatter->eventHtml($other->updatedAt) : ViewEscape::escape($other->updatedAt) ?></span>
                                                    <?= $rowPresenter->reviewedBadge($other, $dateFormatter, $runLinks) ?>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    </details>
                                </div>
                            <?php endif; ?>
                        </div>
                        <div class="td-row-breakdown">
                            <?= $isActiveJob
                                ? Progress::html((float) $rowProgress, small: true, fillAttributes: ['data-task-progress-fill' => true])
                                : Progress::segments($bars, small: true) ?>
                            <?php
                            /**
                             * One clause per line. An active job has one thing to say
                             * ("42% complete"), so only the terminal sentence is ever more
                             * than a single line, and it is the one that would ellipsize
                             * away its own conclusion in this narrow column. `title` keeps
                             * the joined sentence for a hover. It sits on the clauses alone,
                             * because the staged link beside them carries its own tooltip.
                             */
                            ?>
                            <span class="td-row-breakdown-num"><span data-task-progress-label
                                 <?= ValueTitle::attribute($isActiveJob ? $summaryLines[0] : $summaryText) ?>><?php
                                foreach ($summaryLines as $summaryLine):
                                    if ($jobStaged > 0 && $summaryLine === $stagedLine) {
                                        continue;
                                    }
                                    ?><span class="td-summary-line"><?= OptionName::marked($summaryLine) ?></span><?php endforeach; ?></span><?php
                                if ($jobStaged > 0): ?><a class="td-summary-line td-staged-link" href="<?= ViewEscape::escape(AppLink::url(AppDestination::Staged, query: ['job' => $job->id])) ?>" data-row-action="staged" data-tooltip="Accept or reject this run's staged files"><?= ViewEscape::escape($stagedLine) ?></a><?php endif; ?></span>
                        </div>
                        <div class="td-row-time">
                            <span class="td-row-rel"><?= $rel ?></span>
                            <span class="td-row-dur"><?= ViewEscape::escape($dur) ?></span>
                        </div>
                        <div class="td-row-actions">
                            <?php if ($jobStatus === 'failed' || ($jobStatus === 'canceled' && $runLinks->newestRetryOf($job->id) === null) || ($jobStatus === 'completed_with_errors' && isset($systemTasks[$job->taskKey]))): ?>
                                <?php
                                // A failed run retries the whole task, and its answer is the
                                // dashboard's own toast. So does a canceled run, until a later
                                // task retries it and the row links that task, and a system task's
                                // run that completed with errors, because a system task works on the
                                // library or on series rather than on files, so it has no failed
                                // files to retry, and its next run takes what is still left.
                                $noRetry = $rowPresenter->retryRefused($job->taskKey, $readOnlyNow, $writingTasks);
                                ?>
                                <button class="btn btn--icon<?= $noRetry ? ' is-inert' : '' ?>" type="button" data-row-action="run-again"
                                        <?= $noRetry ? 'disabled' : '' ?>
                                        data-tooltip="<?= $noRetry ? 'Library Access is read only' : 'Run Again' ?>"
                                        aria-label="Run Again"
                                        <?php if (!$noRetry): ?>
                                        hx-post="/ui/tasks/<?= (int) $job->id ?>/retry"
                                        hx-swap="none" hx-disabled-elt="this"
                                        data-hx-after-request="dashboard.retried"
                                        <?php endif; ?>>
                                    <i class="fa-solid fa-rotate-right"></i>
                                </button>
                            <?php elseif ($jobStatus === 'completed_with_errors'): ?>
                                <?php
                                // A run that completed with errors retries its failed files alone,
                                // the request the task monitor's footer sends, and its answer is
                                // the footer's toast.
                                $noRetry = $rowPresenter->retryRefused($job->taskKey, $readOnlyNow, $writingTasks);
                                ?>
                                <button class="btn btn--icon<?= $noRetry ? ' is-inert' : '' ?>" type="button" data-row-action="retry-failed"
                                        <?= $noRetry ? 'disabled' : '' ?>
                                        data-tooltip="<?= $noRetry ? 'Library Access is read only' : 'Retry failed files' ?>"
                                        aria-label="Retry failed files"
                                        <?php if (!$noRetry): ?>
                                        hx-post="/ui/tasks/<?= (int) $job->id ?>/retry"
                                        hx-vals='{"failed":"1"}'
                                        hx-swap="none" hx-disabled-elt="this"
                                        data-hx-after-request="task-monitor.retried"
                                        <?php endif; ?>>
                                    <i class="fa-solid fa-rotate-right"></i>
                                </button>
                            <?php endif; ?>
                            <?php
                            // A canceled or finished run with blocked files runs the task on them
                            // alone, once the cause is mended, until a later task retries the run.
                            $blockedFiles = $runLinks->newestRetryOf($job->id) === null ? $jobActions->blockedFiles($job->id) : 0;
                            if ($blockedFiles > 0):
                                $noRetry = $rowPresenter->retryRefused($job->taskKey, $readOnlyNow, $writingTasks);
                                $blockedLabel = 'Retry ' . CountFormatter::format($blockedFiles) . ' blocked ' . CountFormatter::noun($blockedFiles, 'file', 'files');
                                ?>
                                <button class="btn btn--icon<?= $noRetry ? ' is-inert' : '' ?>" type="button" data-row-action="retry-blocked"
                                        <?= $noRetry ? 'disabled' : '' ?>
                                        data-tooltip="<?= ViewEscape::escape($noRetry ? 'Library Access is read only' : $blockedLabel) ?>"
                                        aria-label="<?= ViewEscape::escape($blockedLabel) ?>"
                                        <?php if (!$noRetry): ?>
                                        hx-post="/ui/tasks/<?= (int) $job->id ?>/retry"
                                        hx-vals='{"blocked":"1"}'
                                        hx-swap="none" hx-disabled-elt="this"
                                        data-hx-after-request="task-monitor.retried"
                                        <?php endif; ?>>
                                    <i class="fa-solid fa-rotate-right"></i>
                                </button>
                            <?php endif; ?>
                            <?php if (in_array($jobStatus, ['completed', 'completed_with_errors'], true) && $job->resultDeferred > 0 && !in_array($job->taskKey, $selfRetryingTasks, true)): ?>
                                <?php $noRetry = $rowPresenter->retryRefused($job->taskKey, $readOnlyNow, $writingTasks); ?>
                                <button class="btn btn--icon<?= $noRetry ? ' is-inert' : '' ?>" type="button" data-row-action="retry-deferred"
                                        <?= $noRetry ? 'disabled' : '' ?>
                                        data-tooltip="<?= $noRetry ? 'Library Access is read only' : 'Retry deferred files' ?>"
                                        aria-label="Retry deferred files"
                                        <?php if (!$noRetry): ?>
                                        hx-post="/ui/tasks/<?= (int) $job->id ?>/retry"
                                        hx-vals='{"deferred":"1"}'
                                        hx-swap="none" hx-disabled-elt="this"
                                        data-hx-after-request="task-monitor.retried"
                                        <?php endif; ?>>
                                    <i class="fa-solid fa-rotate-right"></i>
                                </button>
                            <?php endif; ?>
                            <?php
                            // A finished run that left files out because they wait for their
                            // Detailed MediaInfo offers to read it and run the task on them again.
                            // The block stays inside PHP until it shows, so a row without the
                            // button renders as it did before.
                            if ($jobActions->detailedMediaInfoWaits($job->id) > 0):
                                $noRetry = $rowPresenter->retryRefused($job->taskKey, $readOnlyNow, $writingTasks);
                                ?>
                                <button class="btn btn--icon<?= $noRetry ? ' is-inert' : '' ?>" type="button" data-row-action="read-detailed-retry"
                                        <?= $noRetry ? 'disabled' : '' ?>
                                        data-tooltip="<?= $noRetry ? 'Library Access is read only' : 'Read Detailed MediaInfo and Run Again' ?>"
                                        aria-label="Read Detailed MediaInfo and Run Again"
                                        <?php if (!$noRetry): ?>
                                        hx-post="/ui/tasks/<?= (int) $job->id ?>/retry"
                                        hx-vals='{"detailed":"1"}'
                                        hx-swap="none" hx-disabled-elt="this"
                                        data-hx-after-request="task-monitor.retried"
                                        <?php endif; ?>>
                                    <?= Icon::ReadDetailedAndRetry->html(); ?>
                                </button>
                            <?php endif;
                            // A rename that changed names offers Undo while its move list
                            // lasts, and says why when the history prune took the list.
                            $undoCount = $jobActions->undoRenameCount($job->id);
                            $undoPruned = $undoCount === 0 && $jobActions->undoRenamePruned($job->id);
                            ?>
                            <?php if ($undoCount > 0 || $undoPruned): ?>
                                <?php $undoRefused = $undoCount > 0 && $rowPresenter->retryRefused($job->taskKey, $readOnlyNow, $writingTasks); ?>
                                <?php $undoLabel = RenameUndoButton::label($jobActions->undoMoves($job->id)); ?>
                                <button class="btn btn--icon<?= $undoCount > 0 && !$undoRefused ? '' : ' is-inert' ?>" type="button" data-row-action="undo-rename" data-row-label="<?= ViewEscape::escape($undoLabel) ?>"
                                        <?= $undoCount > 0 && !$undoRefused ? '' : 'disabled' ?>
                                        data-tooltip="<?= ViewEscape::escape($undoPruned ? RenameUndoButton::PRUNED_HINT : ($undoRefused ? 'Library Access is read only' : $undoLabel)) ?>"
                                        aria-label="<?= ViewEscape::escape($undoLabel) ?>"
                                        <?php if ($undoCount > 0 && !$undoRefused): ?>
                                        hx-post="/ui/tasks/<?= (int) $job->id ?>/undo-rename"
                                        hx-swap="none" hx-disabled-elt="this"
                                        hx-confirm="<?= ViewEscape::escape(RenameUndoButton::question($undoCount, $jobActions->undoMoves($job->id))) ?>"
                                        data-confirm-title="<?= ViewEscape::escape($undoLabel) ?>" data-confirm-ok="<?= ViewEscape::escape($jobActions->undoMoves($job->id) ? 'Undo Move' : 'Undo Rename') ?>" data-confirm-cancel="Cancel"
                                        <?php if ($jobActions->undoRenameDetail($job->id) !== ''): ?>data-confirm-detail="<?= ViewEscape::escape($jobActions->undoRenameDetail($job->id)) ?>"<?php endif; ?>
                                        data-hx-after-request="task-monitor.undo-renamed"
                                        <?php endif; ?>>
                                    <?= Icon::UndoRename->html(); ?>
                                </button>
                            <?php endif; ?>
                            <?php $undoLocks = $jobActions->undoLocks($job->id); ?>
                            <?php if ($undoLocks !== null): ?>
                                <button class="btn btn--icon" type="button" data-row-action="undo-lock"
                                        data-tooltip="<?= ViewEscape::escape(LockUndoButton::LABEL) ?>"
                                        aria-label="<?= ViewEscape::escape(LockUndoButton::LABEL) ?>"
                                        hx-post="/ui/tasks/<?= (int) $job->id ?>/undo-lock"
                                        hx-swap="none" hx-disabled-elt="this"
                                        hx-confirm="<?= ViewEscape::escape(LockUndoButton::question($undoLocks)) ?>"
                                        data-confirm-title="Undo Lock" data-confirm-ok="Undo Lock" data-confirm-cancel="Cancel"
                                        data-confirm-detail="<?= ViewEscape::escape(LockUndoButton::detail($undoLocks)) ?>"
                                        data-hx-after-request="task-monitor.undo-locked">
                                    <?= Icon::UndoLock->html(); ?>
                                </button>
                            <?php endif; ?>
                            <?php
                            // The error filters are the review list, so their rows carry the
                            // review button. Elsewhere the bulk bar marks runs reviewed.
                            ?>
                            <?php if ($errorFilter && $job->isReviewable()): ?>
                                <?php
                                // A group's button marks every run in it, and it reads as
                                // reviewed only when every run is.
                                $isReviewed = $row->allReviewed();
                                $reviewTitle = $isReviewed ? 'Mark Unreviewed' : 'Mark Reviewed';
                                if ($row->isGroup()) {
                                    $reviewTitle = 'Mark ' . CountFormatter::withNoun($row->count(), 'run', 'runs') . ($isReviewed ? ' unreviewed' : ' reviewed');
                                }
                                ?>
                                <button class="btn btn--icon" type="button" data-row-action="review"
                                        data-tooltip="<?= ViewEscape::escape($reviewTitle) ?>"
                                        aria-pressed="<?= $isReviewed ? 'true' : 'false' ?>"
                                        data-action="dashboard.review"
                                        data-job-id="<?= (int) $job->id ?>"<?= $row->isGroup() ? ' data-job-ids="' . ViewEscape::escape($rowJobIds) . '"' : '' ?>
                                        data-reviewed="<?= $isReviewed ? '0' : '1' ?>">
                                    <?= $isReviewed ? Icon::Reviewed->html() : Icon::ReviewMark->html() ?>
                                </button>
                            <?php endif; ?>
                            <?php /* Always live. See the active card's Monitor button. Monitor and the log end the row, in that order. */ ?>
                            <?php $monitorModeRow = $jobActions->monitorMode($job->id); ?>
                            <button class="btn btn--icon" type="button" data-row-action="monitor"
                                    data-tooltip="<?= ViewEscape::escape($monitorModeRow->buttonTitle()) ?>"
                                    hx-get="/partials/task-monitor/<?= (int) $job->id ?>"
                                    hx-target="#task-log-modal-anchor"
                                    hx-sync="#task-log-modal-anchor:queue last"
                                    hx-swap="innerHTML">
                                <?= Icon::TaskMonitor->html(); ?>
                            </button>
                            <?php $canViewLog = $jobActions->canViewLog($job->id); ?>
                            <button class="btn btn--icon<?= $canViewLog ? '' : ' is-inert' ?>" type="button" data-row-action="log"
                                    <?= $canViewLog ? '' : 'disabled' ?>
                                    data-tooltip="<?= $canViewLog ? 'View Log' : 'No log output captured for this task' ?>"
                                    aria-label="View Log"
                                    <?= $canViewLog ? TaskLogLink::attributes((int) $job->id) : '' ?>>
                                <?= Icon::ViewLog->html(); ?>
                            </button>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
            <?php if ($hiddenReviewed > 0): ?>
                <div class="td-list-foot">
                    <span><?= ViewEscape::escape(CountFormatter::withNoun($hiddenReviewed, 'reviewed run hidden', 'reviewed runs hidden')) ?></span>
                    <button class="btn btn--sm btn--quiet" type="button"
                            hx-get="/partials/task-dashboard"
                            hx-target="#td-history-results"
                            hx-select="#td-history-results"
                            hx-select-oob="#td-review-controls"
                            hx-swap="outerHTML"
                            hx-include="#task-activity-content"
                            hx-sync="#td-history-results:replace"
                            hx-vals='{"page":"1","show_reviewed":"1"}'>Show</button>
                </div>
            <?php endif; ?>
            <?php if ($olderUnreviewed > 0): ?>
                <div class="td-list-foot">
                    <span><?= ViewEscape::escape(CountFormatter::withNoun($olderUnreviewed, 'unreviewed run is older than this range', 'unreviewed runs are older than this range')) ?></span>
                    <button class="btn btn--sm btn--quiet" type="button"
                            hx-get="/partials/task-dashboard"
                            hx-target="#task-activity-content"
                            hx-swap="outerHTML"
                            hx-include="#task-activity-content"
                            hx-sync="#task-activity-content:replace"
                            hx-vals='{"page":"1","date_range":"all"}'>Show All</button>
                </div>
            <?php endif; ?>
            </div>

        <?php /* Shared pagination; this surface supplies only its HTMX behavior. */ ?>
        <?php if ($totalCount > 0):
            $start = ($page - 1) * $pageSize + 1;
            $end = min($page * $pageSize, $totalCount);
            $pagination = [
                'id' => 'task-dashboard-pagination',
                'ariaLabel' => 'Task history pages',
                'page' => $page,
                'perPage' => $pageSize,
                'total' => $totalCount,
                'totalPages' => $totalPages,
                'rangeStart' => $start,
                'rangeEnd' => $end,
                'itemSingular' => 'task',
                'itemPlural' => 'tasks',
                'pageSizeOptions' => array_map(
                    static fn(int $size): array => ['value' => (string) $size, 'label' => (string) $size],
                    SettingsRegistry::TASK_DASHBOARD_PAGE_SIZES,
                ),
                'pageSizeName' => 'page_size',
                'pageSizeComboId' => 'task-dashboard-page-size',
                'pageSizeAttributes' => [
                    'hx-get' => '/partials/task-dashboard',
                    'hx-target' => '#td-history-results',
                    'hx-select' => '#td-history-results',
                    'hx-swap' => 'outerHTML',
                    'hx-include' => '#task-activity-content',
                    'hx-trigger' => 'change',
                    'hx-vals' => '{"page":"1"}',
                ],
                'pageAttributes' => [
                    'hx-get' => '/partials/task-dashboard',
                    'hx-target' => '#td-history-results',
                    'hx-select' => '#td-history-results',
                    'hx-swap' => 'outerHTML',
                    'hx-include' => '#task-activity-content',
                    'hx-vals' => '{"page":"{page}"}',
                ],
            ];
            ?>
            <?php require __DIR__ . '/pagination.php'; ?>
        <?php endif; ?>

        <?php /* The bulk bar, pinned to the viewport's bottom while a selection is held, as on Staged Files. */ ?>
        <?php /* Select All takes the bar from the checked rows to every run the filter matches, which the actions then send as scope=matching. */ ?>
        <div class="bulk-bar" id="td-bulk-bar" data-toast-host hidden
             data-matching-count="<?= $totalCount ?>" data-matching-unfinished="<?= $matchingUnfinished ? '1' : '0' ?>">
            <strong><span id="td-bulk-count-num">0</span> selected</strong>
            <button class="btn btn--link" type="button" data-action="dashboard.select-matching" hidden>
                Select All <?= ViewEscape::escape(CountFormatter::format($totalCount)) ?>
            </button>
            <span class="bulk-bar-spacer"></span>
            <button class="btn" type="button" data-action="dashboard.bulk-review" data-reviewed="1">
                <?= Icon::Reviewed->html() ?> Mark Reviewed
            </button>
            <button class="btn" type="button" data-action="dashboard.bulk-review" data-reviewed="0">
                <?= Icon::ReviewMark->html() ?> Mark Unreviewed
            </button>
            <?php /* The overrides clear a run whose worker is gone, so they show only while the selection holds an unfinished run. */ ?>
            <button class="btn" type="button" data-action="dashboard.bulk-status" data-status="completed" hidden>
                <i class="<?= Icon::StatusCompleted->classes() ?>"></i> Mark Completed
            </button>
            <button class="btn" type="button" data-action="dashboard.bulk-status" data-status="failed" hidden>
                <i class="<?= Icon::StatusNegative->classes() ?>"></i> Mark Failed
            </button>
            <button class="btn" type="button" data-action="dashboard.bulk-status" data-status="canceled" hidden>
                <i class="fa-solid fa-ban"></i> Mark Canceled
            </button>
            <button class="btn bulk-bar-danger" type="button" data-action="dashboard.bulk-delete">
                <i class="<?= Icon::DeleteItem->classes() ?>"></i> Delete
            </button>
            <button class="btn" type="button" data-action="dashboard.clear">Clear</button>
        </div>
        </div><?php /* /#td-history-results */ ?>
    </div><?php /* /.td-history-section */ ?>
</div>
