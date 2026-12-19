<?php

declare(strict_types=1);

use App\Backup\Recovery\BackgroundRestoreKind;
use App\Backup\Recovery\RestoreStep;
use App\Core\Utils\Cast;
use App\Web\Presenters\Progress;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\ViewEscape;

/**
 * The progress of a restore that a gate page started in the background. Its script reads
 * {@see \App\Web\Services\BackgroundRestorePage::PROGRESS_PATH} every two seconds, moves the bar
 * of the copy in place, and reloads when the step changes or the restore is done, which then
 * shows the Updating the Database page and, after it, Tabularr.
 *
 * @var BackgroundRestoreKind $kind
 * @var string                $backupName
 * @var RestoreStep           $step
 * @var float|null            $percent      How far the copy is, or null when it cannot be told.
 * @var string                $copied       How much of the backup is copied, or ''.
 * @var string                $progressPath
 * @var string|null           $cspNonce
 */

$kind = ($kind ?? null) instanceof BackgroundRestoreKind ? $kind : BackgroundRestoreKind::Offer;
$step = ($step ?? null) instanceof RestoreStep ? $step : RestoreStep::Copy;
$backupName = Cast::toString($backupName ?? '');
$percent = is_float($percent ?? null) ? $percent : null;
$copied = Cast::toString($copied ?? '');
$progressPath = Cast::toString($progressPath ?? '');
?>
<div class="card card--lg card--raised">
    <div class="gate-busy">
        <?= Spinner::html(large: true) ?>
        <h1 class="gate-title">Restoring the Backup</h1>
    </div>
    <p class="gate-lead">
        Tabularr is restoring <code><?= ViewEscape::name($backupName) ?></code>, and it opens by
        itself once the backup is up to date. Closing this page does not stop the restore.
    </p>

    <ol class="gate-restore-steps">
        <?php foreach (RestoreStep::cases() as $each): ?>
            <?php if ($each === $step): ?>
                <li class="gate-restore-step gate-restore-step--current" aria-current="step"><?= ViewEscape::escape($each->label($kind)) ?></li>
            <?php elseif ($each->before($step)): ?>
                <li class="gate-restore-step"><?= ViewEscape::escape($each->label($kind)) ?> <span class="gate-restore-done">Done</span></li>
            <?php else: ?>
                <li class="gate-restore-step"><?= ViewEscape::escape($each->label($kind)) ?></li>
            <?php endif; ?>
        <?php endforeach; ?>
    </ol>

    <?= Progress::html($percent ?? 0.0, busy: $percent === null, attributes: $percent === null ? [] : [
        'role' => 'progressbar',
        'aria-valuenow' => (string) (int) round($percent),
        'aria-valuemin' => '0',
        'aria-valuemax' => '100',
    ]) ?>
    <p class="gate-progress-label">
        <span class="gate-step-label"><?= ViewEscape::escape($step->label($kind)) ?></span><?php if ($copied !== ''): ?>: <span class="gate-restore-copied"><?= ViewEscape::escape($copied) ?></span><?php endif; ?>
    </p>

    <p class="gate-foot">
        A backup of several gigabytes takes a few minutes. Do not stop Tabularr while this runs.
    </p>
</div>
<script type="module" nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>">
    // Reads how far the restore is, moves the bar of the copy, and reloads when the step changes
    // or no restore runs any more, which shows the failure, or the Updating the Database page
    // once the backup is in place. A failed read does nothing, because the reload in the layout
    // is the floor under this script.
    (function () {
        var POLL_MS = 2000;
        var renderedStep = <?= ViewEscape::jsonScript($step->value) ?>;
        function poll() {
            fetch(<?= ViewEscape::jsonScript($progressPath) ?>, { headers: { 'Accept': 'application/json' }, cache: 'no-store' })
                // An answer that is not this state, such as the app's own page once the restore
                // is done, reloads, and a server that does not answer is asked again.
                .then(function (r) { return r.json().catch(function () { return null; }); })
                .then(function (state) {
                    if (!state || state.restore !== 'running' || state.step !== renderedStep) {
                        window.location.reload();
                        return;
                    }
                    var bar = document.querySelector('.progress__fill');
                    var track = document.querySelector('.progress');
                    var copied = document.querySelector('.gate-restore-copied');
                    if (bar && typeof state.percent === 'number') {
                        bar.style.width = Math.max(0, Math.min(100, state.percent)) + '%';
                        if (track) {
                            track.setAttribute('aria-valuenow', String(Math.round(state.percent)));
                        }
                    }
                    if (copied && typeof state.copied === 'string') {
                        copied.textContent = state.copied;
                    }
                    window.setTimeout(poll, POLL_MS);
                })
                .catch(function () { window.setTimeout(poll, POLL_MS); });
        }
        window.setTimeout(poll, POLL_MS);
    })();
</script>
