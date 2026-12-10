<?php

declare(strict_types=1);

use App\Core\Utils\CssNamedColor;
use App\Library\TitleTags\Models\TitleTag;
use App\Web\Presenters\ViewEscape;

/**
 * The open color grid of the tag editor, the group dialog, the bulk appearance dialog and the
 * sync settings: the twenty palette tokens as ten by two, the colors that look the same in every
 * theme, then Custom Color, which opens the shared color popover for a hex value or a CSS color
 * name, and No Color, which shows only while a color is chosen, as No Icon does beside the icons.
 * One box holds it all, so the gap between its rows is the grid's own in every dialog that shows
 * it. `title-tag-editor.js` writes the choice into the form's `[data-ttag-editor-color]` input.
 *
 * @param string $color the stored color: a palette token, a hex value or a CSS color name, or ''
 *        when the tag has none, so no swatch is selected
 */

/** @var string $color */
$selectedColor = strtolower(CssNamedColor::hex($color) ?? $color);
$colorGroups = ['Adapts to the Theme' => [], 'Same in Every Theme' => TitleTag::FIXED_COLORS];
foreach (TitleTag::COLOR_TOKENS as $token) {
    $colorGroups['Adapts to the Theme'][ucfirst(substr($token, 6))] = $token;
}
?>
<div class="ttag-color-picker">
    <div class="ttag-color-groups">
        <?php foreach ($colorGroups as $groupLabel => $swatches): ?>
            <div>
                <div class="color-group-label"><?= ViewEscape::escape($groupLabel) ?></div>
                <div class="ttag-swatch-grid" role="group" aria-label="<?= ViewEscape::escape($groupLabel) ?>">
                    <?php foreach ($swatches as $swatchName => $swatch): ?>
                        <button type="button" class="ttag-swatch<?= $swatch === $selectedColor ? ' is-selected' : '' ?>"
                                style="--ttag-swatch-color:<?= ViewEscape::escape(TitleTag::cssColor($swatch) ?? '') ?>" data-tooltip="<?= ViewEscape::escape($swatchName) ?>" aria-label="<?= ViewEscape::escape($swatchName) ?>"
                                aria-pressed="<?= $swatch === $selectedColor ? 'true' : 'false' ?>"
                                data-action="ttag-editor.color" data-color="<?= ViewEscape::escape($swatch) ?>"></button>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <div class="ttag-editor-color-actions">
        <button type="button" class="btn btn--ghost btn--sm color-trigger ttag-custom-color" id="ttag-editor-custom-color"
                data-action="ttag-editor.custom-color">
            <span class="ttag-custom-color-dot" data-ttag-editor-color-dot
                  style="--ttag-swatch-color:<?= ViewEscape::escape(TitleTag::cssColor($color) ?? 'transparent') ?>"></span>
            Custom Color&hellip;
        </button>
        <button type="button" class="btn btn--ghost btn--sm" data-ttag-editor-no-color
                data-action="ttag-editor.no-color"<?= $color === '' ? ' hidden' : '' ?>>
            <span aria-hidden="true">&times;</span> No Color
        </button>
    </div>
    <div class="popover popover--sm popover--fixed color-popover" data-ttag-editor-color-popover data-color-trigger="#ttag-editor-custom-color" hidden></div>
</div>
