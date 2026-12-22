<?php
declare(strict_types=1);

use App\Tasks\Jobs\TaskJob;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\TaskMessageText;
use App\Web\Presenters\ViewEscape;

/**
 * The run's queue, startup, cancellation or failure state stays visible above its details. A
 * queued scan a running scan takes in says so, from `$intakeLine` and `$intakeJobId`, and a queued run
 * that another run holds back names that run, from `$waitLine`. A run that
 * finished with errors, or finished and still needs attention, shows its whole sentence, because
 * the Task Dashboard row shows it in at most two lines and leaves the rest to this view.
 */
$stateJob = ($job ?? null) instanceof TaskJob ? $job : null;
$stateStatus = $stateJob->status ?? 'queued';
if ($stateStatus === 'running' && $stateJob?->cancelRequestedAt !== null) {
    $stateStatus = 'cancel_requested';
}
$finishedSentence = in_array($stateStatus, ['completed', 'completed_with_errors'], true) ? TaskMessageText::forDisplay($stateJob?->errorMessage) : '';
// A task that ended its canceled run with a line of its own, such as how many marks a restore wrote,
// leaves that line as both the run's last line and its message, which the worker's own ending and a
// forced cancel never do, so the callout says it rather than that the run stopped.
$canceledSentence = $stateStatus === 'canceled' && $stateJob !== null && $stateJob->errorMessage !== null && $stateJob->errorMessage !== '' && $stateJob->errorMessage === $stateJob->latestLogLine
    ? TaskMessageText::forDisplay($stateJob->errorMessage)
    : '';
$stateTitle = match ($stateStatus) {
    'queued' => 'Queued',
    'starting' => 'Starting',
    'cancel_requested' => 'Cancel requested',
    'failed' => 'Task failed',
    'canceled' => 'Task canceled',
    'completed_with_errors' => $finishedSentence === '' ? '' : 'Finished with errors',
    'completed' => $finishedSentence === '' ? '' : 'Finished',
    default => '',
};
$intakeLine = is_string($intakeLine ?? null) ? $intakeLine : '';
$intakeJobId = is_int($intakeJobId ?? null) ? $intakeJobId : 0;
$waitLine = is_string($waitLine ?? null) ? $waitLine : '';
$stateMessage = match (true) {
    $stateStatus === 'queued' && $intakeLine !== '' => ucfirst($intakeLine) . '. Task #' . $intakeJobId . ' walks them before it finishes, and this run then ends.',
    $stateStatus === 'queued' && $waitLine !== '' => $waitLine,
    default => '',
};
$stateMessage = $stateMessage !== '' ? $stateMessage : match ($stateStatus) {
    'queued' => TaskMessageText::forDisplay($stateJob?->latestLogLine) ?: 'Waiting for an available worker. File discovery has not started.',
    'starting' => 'The worker is preparing this task.',
    'cancel_requested' => 'The task is being stopped. A file in progress is not finished.',
    'failed' => TaskMessageText::forDisplay($stateJob?->errorMessage) ?: 'The task stopped before it could finish.',
    'canceled' => $canceledSentence !== '' ? $canceledSentence : 'The task stopped before it could finish.',
    default => $finishedSentence,
};
$stateTone = match ($stateStatus) {
    'failed' => CalloutTone::Danger,
    'completed', 'completed_with_errors' => CalloutTone::Warning,
    default => CalloutTone::Accent,
};
?>
<?= Callout::html(
    '<strong>' . ViewEscape::escape($stateTitle) . '</strong> ' . OptionName::marked($stateMessage),
    $stateTone,
    match ($stateTone) {
        CalloutTone::Danger => Icon::StatusError,
        CalloutTone::Warning => Icon::StatusWarning,
        default => Icon::StatusInfo,
    },
    small: true,
    attributes: ['id' => 'task-monitor-state', 'role' => 'status', 'hx-swap-oob' => ($oob ?? false) ? 'true' : false, 'hidden' => $stateTitle === ''],
    extra: 'tm-run-state',
    bodyTag: 'div',
) ?>
