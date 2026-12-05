<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;

/**
 * The comparison picker above a list of season tables: the first dropdown is the baseline every
 * table on the page compares against, and the second is the order compared with it, whose seasons
 * that differ are marked in blue. Under each dropdown, aligned to its left edge as a field's note
 * is, a line says how the choice shows in the tables, in the color of its tag there. The button
 * between them swaps the two. `app/review-matches-seasons` marks the cells and counts the marks
 * in the browser, without a request, and remembers the pair in this browser, so a view swapped
 * in later draws with the same pair. It starts on TheTVDB Aired against the TMDB order that fits
 * best.
 */

$pickerOptions = [
    'disk' => 'On Disk',
    'tvdb' => 'TVDB Aired',
    'tmdb' => 'TMDB Aired',
    'best' => 'TMDB Order That Fits Best',
];
$pickerSelect = static function (string $role, string $chosen, string $label) use ($pickerOptions): string {
    $html = '<select class="control control--sm pm-picker__select" data-season-pick="' . ViewEscape::escape($role) . '" data-action-change="review-matches.season-pick" aria-label="' . ViewEscape::escape($label) . '" data-tooltip="' . ViewEscape::escape($label) . '">';
    foreach ($pickerOptions as $key => $name) {
        $html .= '<option value="' . ViewEscape::escape($key) . '"' . ($key === $chosen ? ' selected' : '') . '>' . ViewEscape::escape($name) . '</option>';
    }

    return $html . '</select>';
};
?>
<div class="pm-picker" role="group" aria-label="The orders the season tables compare" data-season-picker data-on-mount="review-matches.season-picker-mount">
    <span class="pm-picker__label">Compare</span>
    <div class="pm-picker__field">
        <?= $pickerSelect('base', 'tvdb', 'The baseline the tables compare against') ?>
        <span class="pm-picker__note pm-picker__note--baseline">Tagged Baseline in each table</span>
    </div>
    <button type="button" class="btn btn--sm btn--icon" data-action="review-matches.season-swap" aria-label="Swap the two orders" data-tooltip="Swap the two orders"><?= Icon::SwapOrders->html() ?></button>
    <div class="pm-picker__field">
        <?= $pickerSelect('target', 'best', 'The order compared with the baseline') ?>
        <span class="pm-picker__note pm-picker__note--compared">Tagged Compared, and its seasons that differ from the baseline are blue</span>
    </div>
</div>
