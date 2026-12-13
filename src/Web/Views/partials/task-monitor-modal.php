<?php
declare(strict_types=1);

use App\Core\Progress\StageSnapshot;
use App\Core\Utils\Cast;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Jobs\TaskJob;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Models\TaskMonitorMode;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\Progress;
use App\Web\Presenters\ScriptTaskBadge;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * The task monitor: a dialog sized for the run's scope.
 *
 * The main column says where the run is. The Run Info panel on its right says what the run
 * used and what it ran over, beside the button that hides it. A file-mode run shows the progress band, the outcome tabs and the
 * file list, which HTMX refreshes from `/partials/task-monitor/{jobId}/files` while the
 * shell around it is never swapped. A stage-mode run, one that touches no files, shows its
 * stage checklist there instead.
 *
 * docs/TASK_OUTCOMES.md "Task monitor" is the design.
 *
 * @param int $jobId The task job ID.
 * @param \App\Tasks\Jobs\TaskJob|array{} $job The job, or [] when it could not be loaded.
 * @param array<string, mixed> $definition The task definition's `toArray()`, or [].
 * @param TaskMonitorMode $mode Which main column the run gets.
 * @param StageSnapshot $snapshot The stored checklist, empty for most file-mode runs.
 * @param string $mercureUrl Hub URL for a file-mode run's topics.
 * @param string $liveUrl Hub URL for a stage-mode run's topics, '' once the run is over.
 * @param array<string, int> $tabCounts Keyed by TaskMonitorTab value.
 * @param string $startedAtIso Explicit-UTC start instant for the client estimate, or ''.
 * @param bool $dryRun Whether the run changed nothing by design.
 */
$jobId = Cast::toInt($jobId ?? 0);
/** @var \App\Tasks\Jobs\TaskJob|array{} $job */
$_job = $job ?? null;
$job = $_job instanceof TaskJob ? $_job : null;
// A run that reports by season or title finds a row by the unit's name or by any of its file names.
$searchUnit = $job !== null ? $job->reportUnit : ReportUnit::File;
$searchLabel = $searchUnit->groupsFiles() ? 'Search ' . $searchUnit->nouns() . ' and file names' : 'Search file names';
$definition = is_array($definition ?? null) ? $definition : [];
$mode = ($mode ?? null) instanceof TaskMonitorMode ? $mode : TaskMonitorMode::Files;
$snapshot = ($snapshot ?? null) instanceof StageSnapshot ? $snapshot : StageSnapshot::empty();
$mercureUrl = Cast::toString($mercureUrl ?? '');
$liveUrl = Cast::toString($liveUrl ?? '');


$taskLabel = Cast::toString($definition['label'] ?? ($job !== null ? $job->taskKey : 'Task'));
$taskIcon = Cast::toString($definition['icon'] ?? Icon::TaskFallback->glyph());
$jobStatus = strtolower($job !== null ? $job->status : 'queued');
if ($job !== null && $job->cancelRequestedAt !== null && $jobStatus === 'running') {
    $jobStatus = 'cancel_requested';
}
$isActive = JobLifecycle::isUnfinishedStatus($jobStatus);
$runOver = !$isActive;
$isStages = $mode === TaskMonitorMode::Stages;
$isSystem = ($definition['scope'] ?? '') === 'system';
$percent = $job !== null ? max(0, min(100, $job->percent)) : 0;
?>
<div class="modal-backdrop task-monitor-backdrop"
     id="task-monitor-modal"
     data-job-id="<?= $jobId ?>"
     data-monitor-mode="<?= ViewEscape::escape($mode->value) ?>"
     data-run-over="<?= $runOver ? '1' : '0' ?>"
     data-run-failed="<?= $jobStatus === 'failed' ? '1' : '0' ?>"
     data-run-errors="<?= $jobStatus === 'completed_with_errors' ? '1' : '0' ?>"
     data-row-menus-raised
     data-modal-dismiss="taskMonitorCloseModal"
     data-modal-dismiss-reason="backdrop"
     <?php if ($isStages): ?>
     data-on-mount="task-monitor.mount-stages"
     data-live-url="<?= ViewEscape::escape($liveUrl) ?>"
     <?php else: ?>
     data-on-mount="task-monitor.mount"
     data-mercure-url="<?= ViewEscape::escape($mercureUrl) ?>"
     <?php endif; ?>>
    <div class="modal-content modal-size--tall modal-size--fill-narrow task-monitor-content <?= $isSystem ? 'modal-size--standard' : 'modal-size--wide' ?> tm-show-details"
         role="dialog"
         aria-modal="true"
         aria-labelledby="task-monitor-title-text">

        <div class="modal-header">
            <div class="modal-header__main">
                <?= ModalChrome::titleIcon('fa-solid ' . $taskIcon) ?>
                <?= ModalChrome::title($taskLabel, id: 'task-monitor-title-text') ?>
                <span class="task-monitor-job-id">Task #<?= $jobId ?></span>
                <button class="btn btn--ghost btn--icon btn--xs btn--quiet task-monitor-job-id-copy" type="button"
                        data-tooltip="Copy task ID" aria-label="Copy task ID"
                        data-action="clipboard.copy" data-copy-text="<?= $jobId ?>">
                    <?= Icon::CopyAction->html() ?>
                </button>
                <?php if (($definition['origin'] ?? '') === 'script'): ?>
                    <?= ScriptTaskBadge::html() ?>
                <?php endif; ?>
                <?php if ((bool) ($dryRun ?? false)): ?>
                    <?= Badge::html('Dry run', BadgeTone::Info, icon: Icon::RunDry, attributes: ['data-tooltip' => 'This run reports what it would do and changes no file.']) ?>
                <?php endif; ?>
            </div>
            <div class="modal-header__actions">
                <button class="btn btn--ghost tm-side-toggle"
                        type="button"
                        id="tm-side-toggle"
                        aria-controls="tm-side"
                        aria-pressed="true"
                        data-tooltip="Hide the run info"
                        data-action="task-monitor.toggle-side">
                    <i class="<?= Icon::SidePanel->classes() ?>" aria-hidden="true"></i> Run Info
                </button>
                <?= ModalChrome::help(HelpDialog::TaskMonitor, $helpTopics ?? null) ?>
                <?= ModalChrome::close(attributes: ['data-action' => 'task-monitor.close']) ?>
            </div>
        </div>

        <div class="tm-body">
            <main class="tm-main">
                <?php
                $oob = false;
                require __DIR__ . '/task-monitor-state.php';
                ?>
                <?php if ($isStages): ?>
                    <div class="tms-overall" id="task-monitor-stage-progress">
                        <div class="tms-overall-head">
                            <span class="tms-overall-label">Progress</span>
                            <span class="tms-overall-pct" data-stage-percent><?= $percent ?>%</span>
                        </div>
                        <?= Progress::html((float) $percent, fillAttributes: ['data-stage-progress-fill' => true]) ?>
                    </div>
                    <div class="task-monitor-stream tm-stages-main" id="task-monitor-stages-content">
                        <?php
                        $isActive = !$runOver;
                        require __DIR__ . '/task-monitor-stages.php';
                        ?>
                    </div>
                <?php else: ?>
                    <?php
                    $oob = false;
                    require __DIR__ . '/task-monitor-progress.php';
                    ?>
                    <div class="list-toolbar list-toolbar--inset list-toolbar--dense">
                        <?php
                        $tab = TaskMonitorTab::All;
                        require __DIR__ . '/task-monitor-tabs.php';
                        ?>
                        <div class="list-toolbar__end">
                            <div class="tm-view-toggles" role="group" aria-label="View">
                                <?= ToggleSwitch::html(true, ['data-view-toggle' => 'details', 'data-action-change' => 'task-monitor.view-toggle'], 'Details', small: true) ?>
                                <?= ToggleSwitch::html(false, ['data-view-toggle' => 'full-paths', 'data-action-change' => 'task-monitor.view-toggle'], 'Full paths', small: true) ?>
                                <?= ToggleSwitch::html(false, ['data-view-toggle' => 'times', 'data-action-change' => 'task-monitor.view-toggle'], 'Times', small: true) ?>
                            </div>
                            <?= SearchField::open(small: true) ?>
                                <input type="search"
                                       class="search-field-input"
                                       id="tmf-search-input"
                                       name="q"
                                       aria-label="<?= ViewEscape::escape($searchLabel) ?>"
                                       placeholder="<?= ViewEscape::escape($searchLabel) ?>…"
                                       autocomplete="off"
                                       data-action-input="task-monitor.search">
                            <?= SearchField::close() ?>
                            <?php // Shown when the list stopped following by itself, because the run
                                  // finishes files faster than a person can read them.?>
                            <span class="tm-live-note" data-live-note hidden>Too fast to follow</span>
                            <button type="button"
                                    class="btn btn--xs"
                                    id="tm-live"
                                    data-action="task-monitor.follow-live"
                                    data-state="live"
                                    aria-pressed="true"
                                    data-tooltip="The list follows the file being processed when it matches the filters. Click to stop following."<?= $runOver ? ' hidden' : '' ?>>
                                <?= StateDot::html(attributes: ['data-live-dot' => true]) ?>
                                <span data-live-label>Following Live</span>
                            </button>
                        </div>
                    </div>
                    <?php
                    // Filled by the first pull, which sends the box out of band.
                    $failedCount = 0;
                    $failureGroups = [];
                    $oob = false;
                    require __DIR__ . '/task-monitor-failures.php';
                    ?>
                    <div id="task-monitor-stream" class="task-monitor-stream">
                        <div id="task-monitor-inner" class="task-monitor-inner" hx-sync="this:replace" hx-disinherit="hx-sync">
                            <?= EmptyState::loading('Loading task details…', attributes: ['id' => 'tmr-loading']) ?>
                        </div>
                    </div>
                <?php endif; ?>
            </main>

            <?php
            $sideStages = $isStages ? null : $snapshot;
            require __DIR__ . '/task-monitor-side-panel.php';
            ?>
        </div>
        <?php
        $oob = false;
        require __DIR__ . '/task-monitor-footer.php';
        ?>
    </div>
</div>
