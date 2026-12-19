<?php
declare(strict_types=1);

use App\Web\Presenters\ViewEscape;

/**
 * The media panel's band options, which the sliders button on a title's or a selection's band opens,
 * and the same button on the library band, which shows only the Band and Sheet sections, because
 * the sections marked `data-options-detail-only` are about a title's band.
 *
 * It sits in the panel shell rather than in the detail partial, so a row click that replaces
 * the band leaves an open menu and its state alone. Every row is a database setting, written
 * through `/settings/save` by app/media-panel-sheet, which also mirrors the value onto the
 * shell's data attribute so the band follows at once. Settings › Media Table lists the same
 * keys.
 *
 * @var array{band?: string, ratings?: bool, title_tags?: bool, location?: string, tab_summaries?: bool, connections?: bool, ids?: bool, id_numbers?: bool, copy_buttons?: bool, keep_open?: bool} $panelOptions
 */

$panelOptions = $panelOptions ?? [];
$checked = static fn(bool $on): string => $on ? ' checked' : '';
$band = $panelOptions['band'] ?? 'full';
$location = $panelOptions['location'] ?? 'short';

/**
 * One checkbox row. `$attribute` is the shell's data attribute the value mirrors onto.
 */
$flagRow = static function (string $key, string $attribute, string $label, bool $on, bool $inverted = false, bool $sub = false) use ($checked): string {
    return '<label class="menu-item media-panel-options__row' . ($sub ? ' media-panel-options__row--sub' : '') . '">'
        . '<input type="checkbox" data-action-change="media-panel.save-option"'
        . ' data-setting-key="' . ViewEscape::escape($key) . '"'
        . ' data-shell-attribute="' . ViewEscape::escape($attribute) . '"'
        . ($inverted ? ' data-inverted="1"' : '')
        . $checked($on) . '>'
        . '<span class="menu-item-label">' . ViewEscape::escape($label) . '</span></label>';
};
?>
<div class="menu menu--end media-panel-options" id="media-panel-options" role="dialog" aria-label="Band options" hidden>
    <div class="menu-heading">Band</div>
    <label class="menu-item media-panel-options__row">
        <input type="radio" name="media-panel-band" value="full" data-action-change="media-panel.save-option"
               data-setting-key="ui.media_panel_band" data-shell-attribute="band"<?= $checked($band === 'full') ?>>
        <span class="menu-item-label">Full</span><span class="menu-item-meta">122 px</span>
    </label>
    <label class="menu-item media-panel-options__row">
        <input type="radio" name="media-panel-band" value="slim" data-action-change="media-panel.save-option"
               data-setting-key="ui.media_panel_band" data-shell-attribute="band"<?= $checked($band === 'slim') ?>>
        <span class="menu-item-label">Slim</span><span class="menu-item-meta">44 px</span>
    </label>
    <?php // On the Band and Links are about a title's band, so the library band's button hides them, as app/media-panel-sheet does.?>
    <div data-options-detail-only>
    <div class="menu-sep" role="presentation"></div>
    <div class="menu-heading">On the Band</div>
    <?= $flagRow('ui.media_panel_ratings', 'ratings', 'Ratings', $panelOptions['ratings'] ?? true) ?>
    <?= $flagRow('ui.media_panel_title_tags', 'title-tags', 'Title Tags Set to Show Here', $panelOptions['title_tags'] ?? true) ?>
    <label class="menu-item media-panel-options__row">
        <input type="checkbox" data-action-change="media-panel.location-toggle"<?= $checked($location !== 'off') ?>>
        <span class="menu-item-label">Location</span>
    </label>
    <label class="menu-item media-panel-options__row media-panel-options__row--sub">
        <input type="radio" name="media-panel-location" value="short" data-action-change="media-panel.save-option"
               data-setting-key="ui.media_panel_location" data-shell-attribute="location"<?= $checked($location === 'short') ?><?= $location === 'off' ? ' disabled' : '' ?>>
        <span class="menu-item-label">Library and Title Folder</span>
    </label>
    <label class="menu-item media-panel-options__row media-panel-options__row--sub">
        <input type="radio" name="media-panel-location" value="full" data-action-change="media-panel.save-option"
               data-setting-key="ui.media_panel_location" data-shell-attribute="location"<?= $checked($location === 'full') ?><?= $location === 'off' ? ' disabled' : '' ?>>
        <span class="menu-item-label">Full Folder Path</span>
    </label>
    <?= $flagRow('ui.media_panel_tab_summaries', 'tab-summaries', 'Summaries on the Tabs', $panelOptions['tab_summaries'] ?? true) ?>
    <div class="menu-sep" role="presentation"></div>
    <div class="menu-heading">Links</div>
    <?= $flagRow('ui.media_panel_connections', 'connections', 'Media Managers and Servers', $panelOptions['connections'] ?? true) ?>
    <?= $flagRow('ui.media_panel_ids', 'ids', 'TVDB, TMDB, IMDb, and MusicBrainz', $panelOptions['ids'] ?? true) ?>
    <?= $flagRow('ui.external_ids_compact_in_detail', 'id-numbers', 'With the ID Numbers', $panelOptions['id_numbers'] ?? true, inverted: true, sub: true) ?>
    <?= $flagRow('ui.media_panel_copy_buttons', 'copy-buttons', 'Always Show Copy Buttons', $panelOptions['copy_buttons'] ?? false) ?>
    </div>
    <div class="menu-sep" role="presentation"></div>
    <div class="menu-heading">Sheet</div>
    <?= $flagRow('ui.media_panel_sheet_keep_open', 'keep-open', 'Pin Open Across Selections', $panelOptions['keep_open'] ?? false) ?>
</div>
