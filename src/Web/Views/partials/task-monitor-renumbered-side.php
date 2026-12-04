<?php
declare(strict_types=1);

use App\Web\Presenters\RenumberedNote;
use App\Web\Presenters\ViewEscape;

/**
 * The side panel's card that says what a media server does with the episodes a run renumbers. Each
 * file list pull sends it out of band, and a run with nothing to say keeps an empty placeholder as
 * the swap target.
 *
 * @param RenumberedNote|null $renumbered
 * @param bool $oob
 */
$renumbered = ($renumbered ?? null) instanceof RenumberedNote ? $renumbered : null;
$oobAttribute = (bool) ($oob ?? false) ? ' hx-swap-oob="true"' : '';
?>
<?php if ($renumbered !== null): ?>
    <section class="card card--sm tm-side-section" id="tm-side-renumbered"<?= $oobAttribute ?>>
        <h3 class="tm-side-heading"><?= ViewEscape::escape($renumbered->heading()) ?></h3>
        <p class="tm-side-note"><?= $renumbered->renumberedNoteHtml() ?></p>
    </section>
<?php else: ?>
    <div id="tm-side-renumbered" hidden<?= $oobAttribute ?>></div>
<?php endif; ?>
