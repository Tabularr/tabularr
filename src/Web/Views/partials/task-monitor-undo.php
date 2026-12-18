<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\RenameUndoButton;
use App\Web\Presenters\ViewEscape;

/**
 * The side panel's Undo Rename card. Each file list pull sends it out of band, so it appears
 * when the run finishes, and a run with nothing to undo keeps an empty placeholder as the
 * swap target.
 *
 * @param int $jobId
 * @param int $undoCount The renames Undo would put back, or 0.
 * @param bool $undoPruned Whether the move list went with the pruned task history.
 * @param string $undoDetail What Undo does beside the names, or ''.
 * @param bool $undoMoves Whether Undo moves files back to the folders they came from, which names it Undo Move.
 * @param bool $oob
 */
$jobId = Cast::toInt($jobId ?? 0);
$undoCount = Cast::toInt($undoCount ?? 0);
$undoPruned = (bool) ($undoPruned ?? false);
$undoDetail = Cast::toString($undoDetail ?? '');
$undoLabel = RenameUndoButton::label((bool) ($undoMoves ?? false));
$oob = (bool) ($oob ?? false);
// `$libraryReadOnly` is a ViewRenderer global. Undo writes files, so read only access refuses it.
$undoRefused = (bool) ($libraryReadOnly ?? false);
$oobAttribute = $oob ? ' hx-swap-oob="true"' : '';
?>
<?php if ($undoCount > 0 || $undoPruned): ?>
    <section class="card card--sm tm-side-section" id="tm-side-undo"<?= $oobAttribute ?>>
        <h3 class="tm-side-heading">Undo</h3>
        <?php if ($undoCount > 0 && !$undoRefused): ?>
            <button class="btn btn--sm" type="button"
                    hx-post="/ui/tasks/<?= $jobId ?>/undo-rename"
                    hx-swap="none" hx-disabled-elt="this"
                    hx-confirm="<?= ViewEscape::escape(RenameUndoButton::question($undoCount, (bool) ($undoMoves ?? false))) ?>"
                    data-confirm-title="<?= ViewEscape::escape($undoLabel) ?>" data-confirm-ok="<?= ViewEscape::escape((bool) ($undoMoves ?? false) ? 'Undo Move' : 'Undo Rename') ?>" data-confirm-cancel="Cancel"<?php if ($undoDetail !== ''): ?> data-confirm-detail="<?= ViewEscape::escape($undoDetail) ?>"<?php endif; ?>
                    data-hx-after-request="task-monitor.undo-renamed">
                <?= Icon::UndoRename->html() ?> <?= ViewEscape::escape($undoLabel) ?>
            </button>
        <?php else: ?>
            <button class="btn btn--sm" type="button" disabled
                    data-tooltip="<?= ViewEscape::escape($undoPruned ? RenameUndoButton::PRUNED_HINT : 'Library Access is read only') ?>">
                <?= Icon::UndoRename->html() ?> <?= ViewEscape::escape($undoLabel) ?>
            </button>
        <?php endif; ?>
    </section>
<?php else: ?>
    <div id="tm-side-undo" hidden<?= $oobAttribute ?>></div>
<?php endif; ?>
