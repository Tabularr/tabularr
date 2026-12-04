<?php

declare(strict_types=1);

use App\Web\Presenters\ModalArt;
use App\Web\Presenters\ViewEscape;
use App\Web\Templating\AssetVersionStamp;

/**
 * The header of a dialog about one title, drawn on the title's artwork.
 *
 * It stays a `.modal-header`, so the dialog's drag and help hooks still find it.
 *
 * @var ModalArt $art
 * @var string $artTitleHtml The dialog's name, from ModalChrome::title(), already escaped.
 * @var string $artActionsHtml The help and close buttons, from ModalChrome, already escaped.
 * @var string $artFactsHtml What follows the art's own facts, already escaped, or unset.
 */
$artFactsHtml ??= '';
// The title's pictures in the order the probe tries them, ending on the stamped placeholder.
$artBackdrops = $art->backdrops->stamped(AssetVersionStamp::fromServer());
?>
<div class="modal-header modal-art">
    <div class="modal-art__backdrop" style="background-image:url(<?= ViewEscape::escape($artBackdrops[0]['url']) ?>)" aria-hidden="true">
        <?php
        $probeUrl = $artBackdrops[0]['url'];
        $probeNext = array_slice($artBackdrops, 1);
        require __DIR__ . '/backdrop-probe.php';
        ?>
    </div>
    <div class="modal-header__main"><?= $artTitleHtml ?></div>
    <div class="modal-header__actions"><?= $artActionsHtml ?></div>
    <?php if ($art->poster !== ''): ?>
        <img class="modal-art__poster" src="<?= ViewEscape::escape($art->poster) ?>" alt="" data-action-error="modal-art.poster-fallback">
    <?php endif; ?>
    <div class="modal-art__id">
        <p class="modal-art__name"><?= ViewEscape::escape($art->name) ?></p>
        <?php if ($art->meta !== '' || $artFactsHtml !== ''): ?>
            <p class="modal-art__meta"><?= ViewEscape::escape($art->meta) ?><?= $art->meta !== '' && $artFactsHtml !== '' ? ' · ' : '' ?><?= $artFactsHtml ?></p>
        <?php endif; ?>
    </div>
</div>
