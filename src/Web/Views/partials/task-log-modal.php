<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Tasks\Execution\TaskWorkerService;
use App\Tasks\Jobs\TaskJob;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\TaskMessageText;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * The task log modal.
 *
 * Returned by `GET /partials/task-log/{jobId}`. The saved log rides in a hidden
 * `<textarea>` and `app/task-log` draws it into the log pane. A `media_file_id` query
 * parameter scopes the output to one file.
 *
 * Variables injected by the controller:
 *
 * @param array{
 *     id?:            int,
 *     task_key?:       string,
 *     status?:        string,
 *     queued_at?:     string,
 *     started_at?:    string,
 *     finished_at?:   string,
 *     error_message?: string,
 *     latest_log_line?: string
 * } $job
 *     The job record (used for header info and fallback log lines).
 *
 * @param int $jobId Job ID for the header and back-to-monitor link.
 * @param string $error Non-empty error string; empty on success.
 * @param int $selectedMediaFileId Media file ID for scoped log output (0 = job-level).
 *
 * @param array{
 *     media_file_id?:   int,
 *     new_media_file_id?: int,
 *     result_status?:   string,
 *     new_file_path?:   string,
 *     file_path?:       string
 * } $selectedFileHistory
 *     Per-file history row linked to `$selectedMediaFileId`.
 *
 * @param string|null $fileRawOutput Per-file raw output text, or null.
 * @param string|null $jobRawOutput Job-level raw output text, or null.
 */
/** @var \App\Tasks\Jobs\TaskJob|array{} $job */
$_job = $job ?? null;
$job = $_job instanceof TaskJob ? $_job : [];
$jobId = $_job instanceof TaskJob ? $_job->id : Cast::toInt($jobId ?? 0);
$error = Cast::toString($error ?? '');
$liveLog = ($liveLog ?? false) === true;
$selectedMediaFileId = Cast::toInt($selectedMediaFileId ?? 0);
$selectedFileHistory = is_array($selectedFileHistory ?? null) ? $selectedFileHistory : [];
/** @var array{media_file_id?: int, new_media_file_id?: int, result_status?: string, new_file_path?: string, file_path?: string} $selectedFileHistory */
$fileRawOutput = isset($fileRawOutput) && is_string($fileRawOutput) ? trim($fileRawOutput) : '';
$jobRawOutput = isset($jobRawOutput) && is_string($jobRawOutput) ? trim($jobRawOutput) : '';

$dateFormatter = $dateFormatter ?? null;
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */

$lines = [];
if ($jobId > 0) {
    $lines[] = '=== Task Job #' . $jobId
            . ' | Task: ' . ($job instanceof TaskJob ? $job->taskKey : '-')
            . ' | Status: ' . ($job instanceof TaskJob ? $job->status : '-')
            . ' ===';
    $logTime = static fn(?string $v): string => $dateFormatter !== null ? $dateFormatter->logLine($v) : ($v ?? '-');
    $lines[] = 'Queued: ' . ($job instanceof TaskJob ? $logTime($job->queuedAt) : '-')
            . '  Started: ' . ($job instanceof TaskJob ? $logTime($job->startedAt) : '-')
            . '  Finished: ' . ($job instanceof TaskJob ? $logTime($job->finishedAt) : '-');
    if ($job instanceof TaskJob && !empty($job->errorMessage)) {
        $lines[] = 'Error: ' . TaskMessageText::forDisplay($job->errorMessage);
    }
    if ($job instanceof TaskJob && !empty($job->latestLogLine)) {
        $lines[] = 'Last: ' . $job->latestLogLine;
    }
    $lines[] = '';
}

if ($error !== '') {
    $lines[] = 'ERROR: ' . $error;
}

$selectedOrigId = (int) ($selectedFileHistory['media_file_id'] ?? 0);
$selectedNewId = (int) ($selectedFileHistory['new_media_file_id'] ?? 0);
$selectedResult = (string) ($selectedFileHistory['result_status'] ?? '');
$selectedPath = trim((string) (
        $selectedFileHistory['new_file_path']
        ?? $selectedFileHistory['file_path']
        ?? ''
));

if ($selectedMediaFileId > 0) {
    $resolvedFileId = $selectedNewId > 0 ? $selectedNewId : ($selectedOrigId > 0 ? $selectedOrigId : $selectedMediaFileId);
    $lines[] = '=== File #' . $resolvedFileId
            . ($selectedResult !== '' ? (' | Result: ' . $selectedResult) : '')
            . ' ===';
    if ($selectedPath !== '') {
        $lines[] = 'Path: ' . $selectedPath;
    }
    $lines[] = '';
}

if ($selectedMediaFileId > 0 && $fileRawOutput !== '') {
    $lines[] = '--- per-file output ---';
    $lines[] = $fileRawOutput;
    $lines[] = '--- end per-file output ---';
} elseif ($jobRawOutput !== '') {
    if ($selectedMediaFileId > 0) {
        $lines[] = '(no file-specific output; showing task output)';
        $lines[] = '';
    }
    $lines[] = '--- output ---';
    $lines[] = $jobRawOutput;
    if (!$liveLog) {
        $lines[] = '--- end output ---';
    }
} elseif ($error === '' && $jobId > 0) {
    $lines[] = $liveLog ? '(waiting for task output)' : ($selectedMediaFileId > 0 ? '(no file-specific output recorded)' : '(no output captured for this run)');
}


$logText = implode("\n", $lines);
?>
<div class="modal-backdrop"
     id="task-log-modal"
     data-job-id="<?= (int) $jobId ?>"
     data-finalized-line="<?= ViewEscape::escape('[TaskWorkerService] ' . TaskWorkerService::LOG_FINALIZED_MESSAGE) ?>"
     data-tail-url="<?= ViewEscape::escape($liveLog ? '/ui/tasks/' . $jobId . '/log-tail' : '') ?>"
     data-modal-dismiss="removeModal"
     data-on-mount="task-log.mount">
    <div class="modal-content task-log-modal-content modal-size--standard modal-size--tall" role="dialog" aria-modal="true" aria-labelledby="task-log-title">
        <div class="modal-header">
            <div class="modal-header__main">
                <?= ModalChrome::title('Task Log, Task #' . (int) $jobId, id: 'task-log-title') ?>
            </div>
            <div class="modal-header__actions">
                <button class="btn" type="button" id="task-log-copy-btn"
                        data-action="task-log.copy">Copy Log
                </button>
                <?= ModalChrome::help(HelpDialog::TaskLog, $helpTopics ?? null) ?>
                <?= ModalChrome::close('Close task log', ['data-action' => 'modal.remove']) ?>
            </div>
        </div>
        <?php if ($liveLog): ?>
            <div class="list-toolbar list-toolbar--inset">
                <span id="task-log-status" class="task-log-status" role="status">Following live output</span>
                <span id="task-log-progress" class="task-log-progress"></span>
                <button class="btn" type="button" id="task-log-follow">Pause Updates</button>
                <?= ToggleSwitch::html(true, ['id' => 'task-log-times'], 'Timestamps', small: true) ?>
                <?= ToggleSwitch::html(false, ['id' => 'task-log-detail'], 'Debug lines', small: true, label: ['data-tooltip' => 'Shows the task\'s debug lines here while this is on, and the log files and the saved log keep their own levels.']) ?>
                <button class="btn" type="button" id="task-log-bottom" hidden>Jump to End</button>
            </div>
        <?php endif; ?>
        <textarea id="task-log-saved" hidden readonly><?= ViewEscape::escape($logText) ?></textarea>
        <div id="task-log-modal-body" class="log-pane log-pane--framed task-log-modal-body" tabindex="0" role="log"></div>
        <?php if ($jobId > 0): ?>
            <?php // A log stacked on the monitor closes back to it, so this footer hides there.?>
            <div class="modal-footer modal-footer--split task-log-footer">
                <button class="btn btn--ghost" type="button"
                        hx-get="/partials/task-monitor/<?= (int) $jobId ?>"
                        hx-target="#task-log-modal-anchor"
                        hx-sync="#task-log-modal-anchor:queue last"
                        hx-swap="innerHTML">
                    <i class="<?= Icon::Back->classes() ?> button-icon" aria-hidden="true"></i>Back to Monitor
                </button>
            </div>
        <?php endif; ?>
    </div>
</div>
