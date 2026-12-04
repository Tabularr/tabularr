<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\MediaServer\MetadataLocks\LockedCounts;
use App\Web\Config\Icon;
use App\Web\Presenters\LockUndoButton;
use App\Web\Presenters\ViewEscape;

/**
 * The side panel's Undo Lock card. Each file list pull sends it out of band, so it appears when the
 * run finishes, and a run with nothing to undo keeps an empty placeholder as the swap target.
 *
 * @param int $jobId
 * @param LockedCounts|null $undoLocks What Undo would unlock, null for nothing.
 * @param bool $oob
 */
$jobId = Cast::toInt($jobId ?? 0);
$undoLocks = ($undoLocks ?? null) instanceof LockedCounts ? $undoLocks : null;
$oobAttribute = (bool) ($oob ?? false) ? ' hx-swap-oob="true"' : '';
?>
<?php if ($undoLocks !== null): ?>
    <section class="card card--sm tm-side-section" id="tm-side-undo-lock"<?= $oobAttribute ?>>
        <h3 class="tm-side-heading">Undo</h3>
        <button class="btn btn--sm" type="button"
                hx-post="/ui/tasks/<?= $jobId ?>/undo-lock"
                hx-swap="none" hx-disabled-elt="this"
                hx-confirm="<?= ViewEscape::escape(LockUndoButton::question($undoLocks)) ?>"
                data-confirm-title="Undo Lock" data-confirm-ok="Undo Lock" data-confirm-cancel="Cancel"
                data-confirm-detail="<?= ViewEscape::escape(LockUndoButton::detail($undoLocks)) ?>"
                data-hx-after-request="task-monitor.undo-locked">
            <?= Icon::UndoLock->html() ?> <?= ViewEscape::escape(LockUndoButton::LABEL) ?>
        </button>
    </section>
<?php else: ?>
    <div id="tm-side-undo-lock" hidden<?= $oobAttribute ?>></div>
<?php endif; ?>
