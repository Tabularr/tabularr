<?php
declare(strict_types=1);

use App\Web\Presenters\OptionName;

/**
 * Filters section of the Media Table settings page: what a jump to another folder or
 * library keeps, what opening a title keeps, and where the top search and the tags list look. The rules are in
 * docs/MEDIA_CONTROL_REGISTRY.md "Places, lenses and view settings". All variables and
 * closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val    Stored value for a config key (null when unset).
 * @var callable(string): string        $def    Official default for a config key.
 * @var callable(mixed): bool           $isBool Truthy-string test.
 * @var callable(string, bool, bool=): string  $toggle Renders a toggle control, its third argument true for a switch that shows the opposite of its stored value.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="filters">
    <?= $sectionHead('filters') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-jump-keeps-filter-preset">Keep Filter Preset</strong>
                <span class="settings-row-desc">Going to another folder or library keeps the filter preset. Off returns the table to <?= OptionName::html('No Preset') ?>.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.jump_keeps_filter_preset', $isBool($val('ui.jump_keeps_filter_preset') ?? $def('ui.jump_keeps_filter_preset'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-jump-keeps-search">Keep Search</strong>
                <span class="settings-row-desc">Going to another folder or library keeps the search text. Off clears the search.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.jump_keeps_search', $isBool($val('ui.jump_keeps_search') ?? $def('ui.jump_keeps_search'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-jump-keeps-temp-filter">Keep Temporary Filter</strong>
                <span class="settings-row-desc">Going to another folder or library keeps the temporary filter, such as a tag or a person from the top search. Off clears it.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.jump_keeps_temp_filter', $isBool($val('ui.jump_keeps_temp_filter') ?? $def('ui.jump_keeps_temp_filter'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-title-keeps-filter-preset">Keep Filter Preset When Opening a Title</strong>
                <span class="settings-row-desc">Opening a title from a poster or the top search keeps the filter preset. Off returns the table to <?= OptionName::html('No Preset') ?>.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.title_keeps_filter_preset', $isBool($val('ui.title_keeps_filter_preset') ?? $def('ui.title_keeps_filter_preset'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-title-keeps-temp-filter">Keep Temporary Filter When Opening a Title</strong>
                <span class="settings-row-desc">Opening a title from a poster or the top search keeps the temporary filter, such as a tag. Off clears it.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.title_keeps_temp_filter', $isBool($val('ui.title_keeps_temp_filter') ?? $def('ui.title_keeps_temp_filter'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-top-search-all-libraries">Search Only Current Library and Folder</strong>
                <span class="settings-row-desc">When this is on, a search from the top bar looks only in the library and the folder that the <?= OptionName::html('Media Table') ?> page shows now. When it is off, a search looks in every library and leaves the current folder.</span>
            </div>
            <div class="settings-row-value">
                <?php // The switch is on while the stored ui.top_search_all_libraries is off.?>
                <?= $toggle('ui.top_search_all_libraries', $isBool($val('ui.top_search_all_libraries') ?? $def('ui.top_search_all_libraries')), true) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-tags-all-libraries">Open Tags in All Libraries</strong>
                <span class="settings-row-desc">A tag from the path bar shows its titles in every library and leaves the current folder. Off shows them inside the current folder and libraries.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.tags_all_libraries', $isBool($val('ui.tags_all_libraries') ?? $def('ui.tags_all_libraries'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-path-nav-show-filter-chips">Show Active Filters in Path Bar</strong>
                <span class="settings-row-desc">The path bar shows the active filters and the selected libraries as chips.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('path_nav.show_filter_chips', $isBool($val('path_nav.show_filter_chips') ?? $def('path_nav.show_filter_chips'))) ?>
            </div>
        </div>

    </div>
</section>
