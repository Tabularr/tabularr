<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Execution\DryRunEditDialog;
use App\Tasks\Execution\EditDryRunOptions;
use App\Tasks\Execution\FoundFilesOffer;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Jobs\TaskJob;
use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Models\TaskMonitorMode;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\TaskLogLink;
use App\Web\Presenters\TaskMonitorSidePanel;
use App\Web\Presenters\ViewEscape;

/**
 * The monitor's pinned run status, duration and actions refresh with the job.
 *
 * In file mode the file list pull hands it `$pagination`, and the pager sits between the
 * status bar and the actions without its range summary, which the tabs already show.
 *
 * The run's next step is the one primary button, in the accent color and last in the row:
 * Download CSV after an export, else Run for Real after a dry run, else View Staged Files once
 * output waits there, else View Results after a Find task or a task with result columns. Another
 * of those the run also offers is a secondary button before it. Retry Failed, Retry Blocked,
 * Retry Deferred, Read Detailed MediaInfo and Run Again, which a run that left files out because
 * they wait for their Detailed MediaInfo offers, and Run Again, which a canceled or failed run offers to run
 * the whole task again on the same files and options, stay quiet and come first, in that order,
 * because reading why a file failed comes before running it again, and View Log is a quiet icon.
 *
 * Edit Options… is quiet too and follows them. A dry run of a task Run Task starts offers it
 * while the dry run waits, works, or has ended, and it opens Run Task on the dry run's options,
 * files, and scope in place, so a person changes an option and starts a new dry run. A dry run of
 * a task its own dialog starts, such as Set Episode Order in Media Servers, opens that dialog on
 * the dry run's choices instead. It is not offered while the dry run is being stopped.
 *
 * Once a later task retries the run, Open Task opens the newest retry in place of every retry
 * button, so the footer never offers the same retry twice, and a file left after that retry is
 * retried from the newer run.
 *
 * A finished dry run that found files to change, or files it could not judge, offers Run for
 * Real on the files it found as its next step, as "Run for Real on 5 Files", which counts the
 * files, or the seasons or titles of a run that reports by one, still checked in its list, and
 * Run for Real, which runs on everything the dry run ran on, stays quiet before it.
 * {@see FoundFilesOffer} says when the first is held back and why, and a dry run that found
 * nothing offers the second alone, as its next step.
 *
 * Run for Real is offered while a dry run waits or works too, beside Cancel Task, and its
 * question then says the dry run stops first and the real run takes everything the dry run runs
 * on. The stop refreshes this footer before the answer arrives, so the button holds
 * its swap shield until its request ends, as `data-confirm-hold` in htmx-confirm.js says. A dry
 * run runs for real once, whichever button runs it, so a dry run it stopped, which ends canceled,
 * and a finished dry run that ran for real open the real run with Open Task in place of both, as
 * a retried run opens its retry.
 */
$jobId = Cast::toInt($jobId ?? 0);
$job = ($job ?? null) instanceof TaskJob ? $job : null;
$definition = is_array($definition ?? null) ? $definition : [];
$tabCounts = is_array($tabCounts ?? null) ? $tabCounts : [];
$footerMode = ($mode ?? null) instanceof TaskMonitorMode ? $mode : TaskMonitorMode::Files;
$startedAtIso = Cast::toString($startedAtIso ?? '');
$finishedAtIso = Cast::toString($finishedAtIso ?? '');
$oob = (bool) ($oob ?? false);
$dryRun = (bool) ($dryRun ?? $job?->isDryRun() ?? false);
$footerStatus = $job->status ?? 'queued';
if ($footerStatus === 'running' && $job?->cancelRequestedAt !== null) {
    $footerStatus = 'cancel_requested';
}
$footerActive = JobLifecycle::isUnfinishedStatus($footerStatus);
$footerCompleted = in_array($footerStatus, ['completed', 'completed_with_errors'], true);
$footerStatusLabel = ucfirst(str_replace('_', ' ', $footerStatus));
$footerStatusClass = match ($footerStatus) {
    'completed' => ' tm-status--completed',
    'completed_with_errors' => ' tm-status--completed-with-errors',
    'failed' => ' tm-status--failed',
    default => '',
};
// A task that runs its deferred files again itself, in the run that waits for them, offers no
// Retry Deferred, because the button would only start another run that finds the same wait, and
// its run is never Nothing done, which asks a person to act.
$footerRetriesDeferredItself = (bool) ($retriesDeferredItself ?? false);
$footerNothingDone = ($job?->accomplishedNothingBecauseFilesWereBusy() ?? false) && !$footerRetriesDeferredItself;
if ($footerNothingDone) {
    $footerStatusLabel = 'Nothing done';
    $footerStatusClass = ' tm-status--completed-with-errors';
}
$footerRetryRefused = (bool) ($libraryReadOnly ?? false) && (bool) ($definition['writes_files'] ?? false);
$footerFailed = max($job->resultFailed ?? 0, Cast::toInt($tabCounts[TaskMonitorTab::Failed->value] ?? 0));
// The files the task could not do its work on, for a reason the file or the setup holds, such as a
// model that is not installed, which Retry Blocked runs again once the cause is mended.
$footerBlocked = Cast::toInt($tabCounts[TaskMonitorTab::Blocked->value] ?? 0);
$footerRetryIds = is_array($retryIds ?? null) ? $retryIds : [];
$footerRetriedIn = Cast::toInt(reset($footerRetryIds) ?: 0);
// The real runs of this dry run, newest first. A dry run that Run for Real stopped, and a finished
// one that ran for real, open the newest in place of Run for Real, because a dry run runs for real once.
$footerRealRunIds = is_array($realRunIds ?? null) ? $realRunIds : [];
$footerRealRunIn = $dryRun && in_array($footerStatus, ['canceled', 'completed', 'completed_with_errors'], true)
    ? Cast::toInt(reset($footerRealRunIds) ?: 0) : 0;
// A dry run that waits or works runs for real once it is stopped, and one asked to stop is left alone.
$footerRealWhileWorking = $dryRun && $footerActive && $footerStatus !== 'cancel_requested';
$footerRealOffered = $dryRun && $footerRealRunIn < 1 && ($footerCompleted || $footerRealWhileWorking);
// A canceled or failed run runs the whole task again on the same files and options, as its Run
// Again on the Tasks page does, so a run that stopped at its start for a missing model runs again
// once the model is installed, unless a later task retries it or it is a dry run Run for Real stopped.
$footerRunAgain = in_array($footerStatus, ['canceled', 'failed'], true) && $footerRetriedIn < 1 && $footerRealRunIn < 1;
// Run for Real on the files a finished dry run found, which takes the primary place while it runs.
$footerFound = $footerRealOffered && $footerCompleted && ($foundOffer ?? null) instanceof FoundFilesOffer ? $foundOffer : null;
$footerFoundWording = TaskResultWording::fromDefinitionArray($definition)->forUnit($job->reportUnit ?? ReportUnit::File);
// Both Run for Real buttons name the run's rows in the task's own noun, as folders for a task whose
// rows are folders, so "Run for Real on 2 Files" reads "Run for Real on 2 Folders" there. Run for
// Real itself names no rows, because it runs on everything the dry run ran on, which can be files,
// folders, or titles the task was not given one by one.
$footerMany = $footerFoundWording->itemNoun(2);
$footerEveryLabel = 'Run for Real';
$footerEveryTip = 'Runs on everything the dry run ran on, not only the ' . $footerMany . ' it found.';
$footerEveryQuestion = $footerRealWhileWorking
    ? 'The dry run stops first. Then the task runs for real on everything the dry run runs on, including what it has not reached yet, so ' . $footerMany . ' can change.'
    : 'The task runs for real on everything dry run #' . $jobId . ' ran on and checks it all again, so ' . $footerMany . ' can change.';
// Edit Options, which opens Run Task on the dry run's options, files, and scope, or the dialog
// that starts the task on the dry run's choices.
$footerEditOptions = $job !== null && EditDryRunOptions::isOffered($job, DryRunEditDialog::of(Cast::toString($definition['class_name'] ?? ''), (bool) ($definition['task_picker_eligible'] ?? false)) !== null);
// The files the run left out because they wait for their Detailed MediaInfo.
$footerDetailedWaits = Cast::toInt($detailedWaits ?? 0);
$footerStaged = Cast::toInt($tabCounts[TaskMonitorTab::Staged->value] ?? 0);
$footerPagination = $footerMode === TaskMonitorMode::Files && is_array($pagination ?? null) ? $pagination : null;
// The file an Export Table View as CSV run saved, which the controller names only once the run finished.
// The link has no download attribute, which would save the sign-in page as the file when the
// sign-in expired. The answer's own header makes it a download.
$footerExportUrl = $footerCompleted ? Cast::toString($exportDownloadUrl ?? '') : '';
$footerHasResults = $footerMode === TaskMonitorMode::Files
    && (strtolower(Cast::toString($definition['result_profile'] ?? '')) === TaskResultProfile::Finder->value || !empty($definition['result_columns'] ?? []));
// The buttons below draw in this order, so the step chosen first here is also the last one drawn.
$footerNext = match (true) {
    $footerExportUrl !== ''             => 'csv',
    $footerRealOffered                  => 'real',
    $footerCompleted && $footerStaged > 0 => 'staged',
    $footerHasResults                   => 'results',
    default                             => '',
};
?>
<div class="modal-footer modal-footer--split" id="task-monitor-footer" data-live-morph
     data-job-status="<?= ViewEscape::escape($footerStatus) ?>"
     data-nothing-done="<?= $footerNothingDone ? '1' : '0' ?>"
     data-on-mount="task-monitor.mount-footer"
     hx-get="/partials/task-monitor/<?= $jobId ?>"
     hx-trigger="task-monitor-footer-refresh"
     hx-select="#task-monitor-footer" hx-target="this" hx-swap="outerHTML"
     hx-select-oob="#task-monitor-state, #tm-side-run, #task-monitor-stage-progress, #task-monitor-stages-content"
     hx-disinherit="hx-select hx-target hx-select-oob"<?= $oob ? ' hx-swap-oob="true"' : '' ?>>
    <div class="modal-statusbar">
        <span class="parts parts--inline">
            <span class="tm-progress-status<?= $footerStatusClass ?>" id="task-monitor-progress-status" role="status"><?= ViewEscape::escape($footerStatusLabel) ?></span>
            <span><span id="tm-run-duration-label"><?= in_array($footerStatus, ['queued', 'starting'], true) ? 'Waiting' : ($footerActive ? 'Elapsed' : 'Total time') ?></span>
                <span id="tm-run-duration"
                      data-started-at="<?= ViewEscape::escape($startedAtIso) ?>"
                      data-finished-at="<?= ViewEscape::escape($finishedAtIso) ?>"><?= ViewEscape::escape($job !== null ? TaskMonitorSidePanel::durationLabel($job) : '—') ?></span></span>
        </span>
    </div>
    <?php
    if ($footerPagination !== null) {
        // The pager sits between the status bar and the actions, so showing or hiding Run
        // Info does not move it. A footer too narrow for all three wraps.
        $pagination = ['showSummary' => false, 'inline' => true] + $footerPagination;
        require __DIR__ . '/pagination.php';
    }
    ?>
    <div class="modal-footer__actions">
        <button class="btn btn--ghost btn--icon" type="button" data-tooltip="View Log" aria-label="View Log"
                <?= TaskLogLink::attributes($jobId, stacked: true) ?>>
            <?= Icon::ViewLog->html() ?>
        </button>
        <?php if (!$footerActive && $footerRetriedIn > 0 && ($footerFailed > 0 || $footerBlocked > 0 || ($job->resultDeferred ?? 0) > 0 || $footerStatus === 'canceled')): ?>
            <button class="btn btn--ghost" type="button" data-action="task-monitor.open-task" data-job-id="<?= $footerRetriedIn ?>">Open Task #<?= $footerRetriedIn ?></button>
        <?php endif; ?>
        <?php if ($footerRealRunIn > 0): ?>
            <button class="btn btn--ghost" type="button" data-action="task-monitor.open-task" data-job-id="<?= $footerRealRunIn ?>">Open Task #<?= $footerRealRunIn ?></button>
        <?php endif; ?>
        <?php if (!$footerActive && $footerRetriedIn < 1 && $footerFailed > 0): ?>
            <button class="btn btn--ghost" type="button"
                    <?= $footerRetryRefused ? 'disabled data-tooltip="Library Access is read only"' : '' ?>
                    hx-post="/ui/tasks/<?= $jobId ?>/retry"
                    hx-vals='{"failed":"1"}'
                    hx-swap="none" hx-disabled-elt="this"
                    data-hx-after-request="task-monitor.retried">
                <i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Retry Failed <?= ViewEscape::escape(CountFormatter::format($footerFailed)) ?>
            </button>
        <?php endif; ?>
        <?php if (!$footerActive && $footerRetriedIn < 1 && $footerBlocked > 0): ?>
            <button class="btn btn--ghost" type="button"
                    <?= $footerRetryRefused ? 'disabled data-tooltip="Library Access is read only"' : '' ?>
                    hx-post="/ui/tasks/<?= $jobId ?>/retry"
                    hx-vals='{"blocked":"1"}'
                    hx-swap="none" hx-disabled-elt="this"
                    data-hx-after-request="task-monitor.retried">
                <i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Retry Blocked <?= ViewEscape::escape(CountFormatter::format($footerBlocked)) ?>
            </button>
        <?php endif; ?>
        <?php if ($footerCompleted && $footerRetriedIn < 1 && ($job->resultDeferred ?? 0) > 0 && !$footerRetriesDeferredItself): ?>
            <button class="btn btn--ghost" type="button"
                    <?= $footerRetryRefused ? 'disabled data-tooltip="Library Access is read only"' : '' ?>
                    hx-post="/ui/tasks/<?= $jobId ?>/retry"
                    hx-vals='{"deferred":"1"}'
                    hx-swap="none" hx-disabled-elt="this"
                    data-hx-after-request="task-monitor.retried">
                <i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Retry Deferred <?= ViewEscape::escape(CountFormatter::format($job->resultDeferred ?? 0)) ?>
            </button>
        <?php endif; ?>
        <?php if ($footerCompleted && $footerRetriedIn < 1 && $footerDetailedWaits > 0): ?>
            <button class="btn btn--ghost" type="button"
                    <?= $footerRetryRefused ? 'disabled data-tooltip="Library Access is read only"' : '' ?>
                    hx-post="/ui/tasks/<?= $jobId ?>/retry"
                    hx-vals='{"detailed":"1"}'
                    hx-swap="none" hx-disabled-elt="this"
                    data-hx-after-request="task-monitor.retried">
                <?= Icon::ReadDetailedAndRetry->html() ?> Read Detailed MediaInfo and Run Again
            </button>
        <?php endif; ?>
        <?php if ($footerRunAgain): ?>
            <button class="btn btn--ghost" type="button"
                    <?= $footerRetryRefused ? 'disabled data-tooltip="Library Access is read only"' : '' ?>
                    hx-post="/ui/tasks/<?= $jobId ?>/retry"
                    hx-swap="none" hx-disabled-elt="this"
                    data-hx-after-request="task-monitor.retried">
                <i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Run Again
            </button>
        <?php endif; ?>
        <?php if ($footerEditOptions): ?>
            <button class="btn btn--ghost" type="button" data-action="task-monitor.edit-options" data-job-id="<?= $jobId ?>">
                <?= Icon::Options->html() ?> Edit Options…
            </button>
        <?php endif; ?>
        <?php if ($footerHasResults): ?>
            <a class="btn <?= $footerNext === 'results' ? 'btn--primary' : 'btn--secondary' ?>" id="task-monitor-results-link"
               href="/media?task_result_job_id=<?= $jobId ?>"
               <?= $footerCompleted ? '' : 'hidden' ?>>View Results</a>
        <?php endif; ?>
        <?php if ($footerCompleted && $footerStaged > 0): ?>
            <a class="btn <?= $footerNext === 'staged' ? 'btn--primary' : 'btn--secondary' ?>" href="<?= ViewEscape::escape(AppLink::url(AppDestination::Staged, query: ['job' => $jobId])) ?>">View Staged Files</a>
        <?php endif; ?>
        <?php if ($footerRealOffered): ?>
            <button class="btn <?= $footerNext !== 'real' ? 'btn--secondary' : ($footerFound?->runs() === true ? 'btn--ghost' : 'btn--primary') ?>" type="button"
                    id="task-monitor-real-every"
                    data-tooltip="<?= ViewEscape::escape($footerEveryTip) ?>"
                    hx-post="/ui/tasks/<?= $jobId ?>/run-for-real"
                    hx-swap="none" hx-disabled-elt="this"
                    hx-confirm="<?= ViewEscape::escape($footerEveryQuestion) ?>"
                    data-confirm-title="<?= ViewEscape::escape($footerEveryLabel) ?>" data-confirm-ok="Run for Real" data-confirm-cancel="<?= $footerRealWhileWorking ? 'Keep Running' : 'Cancel' ?>"
                    <?= $footerRealWhileWorking ? 'data-confirm-hold' : '' ?>
                    data-hx-after-request="task-monitor.ran-for-real">
                <?= Icon::RunLive->html() ?> <?= ViewEscape::escape($footerEveryLabel) ?>
            </button>
        <?php endif; ?>
        <?php if ($footerFound !== null): ?>
            <?php $footerFoundLabel = $footerFound->label($footerFoundWording); ?>
            <button class="btn <?= $footerFound->runs() && $footerNext === 'real' ? 'btn--primary' : 'btn--secondary' ?>" type="button"
                    id="task-monitor-real-found"
                    <?php if ($footerFound->runs()): ?>
                    hx-post="/ui/tasks/<?= $jobId ?>/run-for-real"
                    hx-vals='{"found_files":"1"}'
                    hx-swap="none" hx-disabled-elt="this"
                    hx-confirm="<?= ViewEscape::escape($footerFound->question($footerFoundWording, $jobId)) ?>"
                    data-confirm-title="<?= ViewEscape::escape($footerFoundLabel) ?>" data-confirm-ok="Run for Real" data-confirm-cancel="Cancel"
                    data-hx-after-request="task-monitor.ran-for-real"
                    <?php else: ?>
                    disabled data-tooltip="<?= ViewEscape::escape($footerFound->refusal($footerFoundWording)) ?>"
                    <?php endif; ?>>
                <?= Icon::RunLive->html() ?> <?= ViewEscape::escape($footerFoundLabel) ?>
            </button>
        <?php endif; ?>
        <?php if ($footerExportUrl !== ''): ?>
            <a class="btn <?= $footerNext === 'csv' ? 'btn--primary' : 'btn--secondary' ?>" id="task-monitor-export-download" href="<?= ViewEscape::escape($footerExportUrl) ?>">
                <?= Icon::Download->html('button-icon') ?>Download CSV
            </a>
        <?php endif; ?>
        <?php if ($footerActive): ?>
            <button class="btn btn--danger" type="button" id="task-monitor-cancel-btn"
                    hx-post="/ui/tasks/<?= $jobId ?>/cancel"
                    hx-swap="none"
                    hx-confirm="Task #<?= $jobId ?> stops. Files it already changed stay changed, and a file in progress is not finished."
                    data-confirm-title="Cancel Task" data-confirm-variant="warning"
                    data-confirm-ok="Cancel Task" data-confirm-cancel="Keep Running"<?= $footerStatus === 'cancel_requested' ? ' disabled' : '' ?>>
                <?= $footerStatus === 'cancel_requested' ? 'Cancel requested' : 'Cancel Task' ?>
            </button>
        <?php endif; ?>
    </div>
</div>
