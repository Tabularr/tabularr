<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\HeldLibrariesLink;

/**
 * The tools action status banner on the settings pages.
 *
 * Returned after a manual action, such as creating or restoring a backup. Renders
 * a colored status bar with an icon and a message.
 *
 * Variables injected by the controller:
 *
 * @param string $message Human-readable status text.
 * @param bool $isError true for error styling, a red warning icon;
 *                        false for success styling, a green check icon.
 */
$message = Cast::toString($message ?? '');
$isError = !empty($isError ?? false);
$state = Cast::toString($state ?? ($isError ? 'error' : 'success'));
$state = in_array($state, ['queued', 'running', 'success', 'error'], true) ? $state : 'success';
$targetId = Cast::toString($targetId ?? 'settings-tools-status');
$action = Cast::toString($action ?? '');
$jobId = Cast::toInt($jobId ?? 0);
$requestId = Cast::toString($requestId ?? '');

$isActive = in_array($state, ['queued', 'running'], true);
$tone = match ($state) {
    'error' => CalloutTone::Danger,
    'success' => CalloutTone::Success,
    default => CalloutTone::Accent,
};
$iconClass = match ($state) {
    'error' => Icon::ErrorAlert->glyph(),
    'success' => Icon::StatusSuccess->glyph(),
    default => Icon::BusySpinner->glyph() . ' fa-spin',
};
?>
<?= Callout::html(
    '<i class="fa-solid ' . $iconClass . '" aria-hidden="true"></i><span>' . HeldLibrariesLink::html($message) . '</span>',
    $tone,
    attributes: [
        'id' => $targetId,
        'data-database-action-state' => $state,
        'data-database-action' => $action,
        'data-task-job-id' => $jobId > 0 ? (string) $jobId : '',
        'data-request-id' => $requestId,
        'role' => 'status',
        'aria-live' => 'polite',
        'aria-busy' => $isActive ? 'true' : 'false',
    ],
    extra: $action !== '' ? 'database-action-status' : '',
    bodyTag: '',
) ?>
