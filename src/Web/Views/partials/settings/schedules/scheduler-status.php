<?php
declare(strict_types=1);

use App\Core\Process\ProcessLeaseStatus;
use App\Core\Utils\Cast;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;

/**
 * The scheduler's state beside the list's heading: running, with the heartbeat
 * age and the holder in its title, or not running. The list partial renders it on every
 * reload, so Refresh and every mutation update it.
 *
 * The background runner's lease is the scheduler, because it is what fires schedules.
 *
 * @var ProcessLeaseStatus|null $lease
 * @var int $staleSeconds The heartbeat age past which the runner counts as gone.
 */

/** @var ProcessLeaseStatus|null $lease */
$lease = $lease ?? null;
$staleSeconds = Cast::toInt($staleSeconds ?? 90);

$age = $lease?->heartbeatAgeSeconds();
$stale = $lease === null || $lease->isStale($staleSeconds);
if ($stale) {
    $word = 'Scheduler not running';
    $detail = 'It starts on the next request or when Tabularr starts.'
        . ($age !== null ? ' Last heartbeat ' . $age . ' s ago.' : ' No heartbeat recorded yet.');
} else {
    $word = 'Scheduler running';
    $detail = 'Heartbeat ' . Cast::toString($age) . ' s ago'
        . ($lease !== null && $lease->holderPid > 0 ? ', pid ' . $lease->holderPid . ' on ' . $lease->holderHost : '')
        . '.';
}
?>
<?= Badge::html($word, $stale ? BadgeTone::Muted : BadgeTone::Accent, dot: !$stale,
    attributes: ['id' => 'scheduler-status', 'data-tooltip' => $detail, 'data-visual-nondeterministic' => true]) ?>
