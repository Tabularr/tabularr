<?php
declare(strict_types=1);

use App\Tasks\Jobs\TaskJob;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\TaskMessageText;
use App\Web\Presenters\ViewEscape;

/**
 * The run's queue, startup, cancellation or failure state stays visible above its details. A
 * queued scan a running scan takes in says so, from `$intakeLine` and `$intakeJobId`.
 */
$stateJob = ($job ?? null) instanceof TaskJob ? $job : null;
$stateStatus = $stateJob->status ?? 'queued';
if ($stateStatus === 'running' && $stateJob?->cancelRequestedAt !== null) {
    $stateStatus = 'cancel_requested';
}
$stateTitle = match ($stateStatus) {
    'queued' => 'Queued',
    'starting' => 'Starting',
    'cancel_requested' => 'Cancel requested',
    'failed' => 'Task failed',
    'canceled' => 'Task canceled',
    default => '',
};
$intakeLine = is_string($intakeLine ?? null) ? $intakeLine : '';
$intakeJobId = is_int($intakeJobId ?? null) ? $intakeJobId : 0;
$stateMessage = match (true) {
    $stateStatus === 'queued' && $intakeLine !== '' => ucfirst($intakeLine) . '. Task #' . $intakeJobId . ' walks them before it finishes, and this run then ends.',
    default => '',
};
$stateMessage = $stateMessage !== '' ? $stateMessage : match ($stateStatus) {
    'queued' => TaskMessageText::forDisplay($stateJob?->latestLogLine) ?: 'Waiting for an available worker. File discovery has not started.',
    'starting' => 'The worker is preparing this task.',
    'cancel_requested' => 'The task is being stopped. A file in progress is not finished.',
    'failed' => TaskMessageText::forDisplay($stateJob?->errorMessage) ?: 'The task stopped before it could finish.',
    'canceled' => 'The task stopped before it could finish.',
    default => '',
};
?>
<?= Callout::html(
    '<strong>' . ViewEscape::escape($stateTitle) . '</strong> ' . ViewEscape::escape($stateMessage),
    $stateStatus === 'failed' ? CalloutTone::Danger : CalloutTone::Accent,
    $stateStatus === 'failed' ? Icon::StatusError : Icon::StatusInfo,
    small: true,
    attributes: ['id' => 'task-monitor-state', 'role' => 'status', 'hx-swap-oob' => ($oob ?? false) ? 'true' : false, 'hidden' => $stateTitle === ''],
    extra: 'tm-run-state',
    bodyTag: 'div',
) ?>
