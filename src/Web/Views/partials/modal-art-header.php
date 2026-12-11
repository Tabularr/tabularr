<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\ModalArt;
use App\Web\Presenters\ViewEscape;
use App\Web\Templating\AssetVersionStamp;

/**
 * The header of a dialog about one title, drawn on the title's artwork.
 *
 * It stays a `.modal-header`, so the dialog's drag and help hooks still find it. The poster's
 * frame is always there, because it gives the header its height and holds the name's place: a
 * title with no poster draws the empty frame, and a poster that never loads leaves its glyph in
 * the frame, so one dialog draws one header whether its pictures load or not.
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
        <span class="media-panel-poster modal-art__poster" aria-hidden="true">
            <span class="media-panel-poster__placeholder"><?= Icon::Title->html() ?></span>
            <img src="<?= ViewEscape::escape($art->poster) ?>" alt="" data-action-error="modal-art.poster-fallback">
        </span>
    <?php else: ?>
        <span class="media-panel-poster media-panel-poster--empty modal-art__poster" aria-hidden="true"><?= Icon::Title->html() ?></span>
    <?php endif; ?>
    <div class="modal-art__id">
        <p class="modal-art__name"><?= ViewEscape::name($art->name) ?></p>
        <?php if ($art->meta !== [] || $artFactsHtml !== ''): ?>
            <p class="modal-art__meta parts parts--cut"><?= LineParts::html($art->meta) ?><?= $artFactsHtml ?></p>
        <?php endif; ?>
    </div>
</div>
