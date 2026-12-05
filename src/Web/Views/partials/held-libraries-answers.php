<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Library\Cleanup\HeldAnswer;
use App\Library\Cleanup\HeldRemoval;
use App\Web\Confirm\ConfirmLines;
use App\Web\Confirm\KeptHeldLibraries;
use App\Web\Confirm\RemovedHeldLibraries;
use App\Web\Presenters\HeldLibrariesPanel;
use App\Web\Presenters\HelpIcon;
use App\Web\Presenters\ViewEscape;

/**
 * The two answers to a held removal of libraries, on Settings → Status and in Restore Complete.
 *
 * Each names the state it was drawn with, and the server refuses it when the state has changed.
 * Each says on hover what it does, and the help beside the two says the case each is for, so a
 * person picks by what happened to config.json.
 *
 * @param HeldRemoval $heldRemoval
 * @param string $heldUrl    Where the answers post.
 * @param string $heldTarget The element the response replaces.
 */

$heldRemoval = ($heldRemoval ?? null) instanceof HeldRemoval ? $heldRemoval : null;
if ($heldRemoval === null) {
    return;
}
$post = ' hx-post="' . ViewEscape::escape(Cast::toString($heldUrl ?? '')) . '"'
    . ' hx-target="' . ViewEscape::escape(Cast::toString($heldTarget ?? '')) . '" hx-swap="outerHTML" hx-disabled-elt="this"'
    . ' data-confirm-focus="cancel"';
?>
<button type="button" class="btn btn--sm"<?= $post ?>
        data-tooltip="<?= ViewEscape::escape(HeldAnswer::Keep->does()) ?>"
        hx-vals="<?= ViewEscape::jsonAttribute(['answer' => 'keep', 'hold' => $heldRemoval->fingerprint]) ?>"
        hx-confirm="<?= ViewEscape::escape(HeldLibrariesPanel::keepQuestion($heldRemoval)) ?>"
        data-confirm-title="Keep Held Libraries"
        data-confirm-variant="warning"
        data-confirm-ok="Keep Libraries"
        data-confirm-detail="<?= ViewEscape::escape(HeldLibrariesPanel::keepDetail($heldRemoval)) ?>"
        <?php if ($heldRemoval->replaced !== []): ?>
        data-confirm-list-label="What config.json loses:"
        data-confirm-list="<?= ViewEscape::jsonAttribute(ConfirmLines::of(KeptHeldLibraries::cases())) ?>"
        <?php endif; ?>>Keep Held Libraries</button>
<button type="button" class="btn btn--sm btn--danger"<?= $post ?>
        data-tooltip="<?= ViewEscape::escape(HeldAnswer::Remove->does()) ?>"
        hx-vals="<?= ViewEscape::jsonAttribute(['answer' => 'remove', 'hold' => $heldRemoval->fingerprint]) ?>"
        hx-confirm="<?= ViewEscape::escape(HeldLibrariesPanel::removeQuestion($heldRemoval)) ?>"
        data-confirm-title="Remove Held Libraries"
        data-confirm-variant="danger"
        data-confirm-ok="Remove Libraries"
        data-confirm-check="<?= ViewEscape::escape(HeldLibrariesPanel::removeAcknowledgment($heldRemoval)) ?>"
        data-confirm-detail="<?= ViewEscape::escape(HeldLibrariesPanel::removeDetail($heldRemoval)) ?>"
        data-confirm-list-label="What goes away:"
        data-confirm-list="<?= ViewEscape::jsonAttribute(ConfirmLines::of(RemovedHeldLibraries::cases())) ?>">Remove Held Libraries</button>
<?= HelpIcon::popover('Which Button to Press', ['Press ' . HeldAnswer::Remove->when() . '.', 'Press ' . HeldAnswer::Keep->when() . '.']) ?>
