<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;

/**
 * The comparison picker above a list of season tables: the first dropdown is the baseline every
 * table on the page compares against, and the second is the order compared with it, whose seasons
 * that differ are marked in blue. Both start on Choose an Order, which compares nothing, so the
 * tables first show their plain values. Once both are chosen, a line under each dropdown, aligned
 * to its left edge as a field's note is, says how the choice shows in the tables, in the text
 * color with only the tag's word in the color of its tag there, and the button between them swaps
 * the two. `app/review-matches-seasons` shows the lines, marks the cells, and counts the marks in
 * the browser, without a request, and remembers a pair the person chose in this browser, so a
 * view swapped in later draws with the same pair.
 */

$pickerOptions = [
    ''     => 'Choose an Order',
    'disk' => 'On Disk',
    'tvdb' => 'TVDB Aired',
    'tmdb' => 'TMDB Aired',
    'best' => 'TMDB Order That Fits Best',
];
$pickerSelect = static function (string $role, string $label) use ($pickerOptions): string {
    $html = '<select class="control control--sm pm-picker__select" data-season-pick="' . ViewEscape::escape($role) . '" data-action-change="review-matches.season-pick" aria-label="' . ViewEscape::escape($label) . '" data-tooltip="' . ViewEscape::escape($label) . '">';
    foreach ($pickerOptions as $key => $name) {
        $html .= '<option value="' . ViewEscape::escape($key) . '"' . ($key === '' ? ' selected' : '') . '>' . ViewEscape::escape($name) . '</option>';
    }

    return $html . '</select>';
};
?>
<div class="pm-picker" role="group" aria-label="The orders the season tables compare" data-season-picker data-on-mount="review-matches.season-picker-mount">
    <span class="pm-picker__label">Compare</span>
    <div class="pm-picker__field">
        <?= $pickerSelect('base', 'The baseline the tables compare against') ?>
        <span class="pm-picker__note" data-season-note hidden>Shown as <span class="pm-picker__word pm-picker__word--baseline">Baseline</span> in each table</span>
    </div>
    <button type="button" class="btn btn--sm btn--icon pm-picker__swap" data-action="review-matches.season-swap" data-season-swap disabled aria-label="Swap the two orders" data-tooltip="Swap the two orders"><?= Icon::SwapOrders->html() ?></button>
    <div class="pm-picker__field">
        <?= $pickerSelect('target', 'The order compared with the baseline') ?>
        <span class="pm-picker__note" data-season-note hidden>Shown as <span class="pm-picker__word pm-picker__word--compared">Compared</span> in each table</span>
    </div>
</div>
