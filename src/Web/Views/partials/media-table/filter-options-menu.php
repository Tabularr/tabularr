<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\ViewEscape;

/**
 * Renders the path bar's filter options, the switches of Settings → Media Table → Filters.
 *
 * A row names where app/filter-options writes its value: an `appState` field, the top search
 * shell's attribute, or both. It carries its registry default in `data-default`, which Reset
 * restores.
 *
 * @var bool $jumpKeepsFilterPreset
 * @var bool $jumpKeepsSearch
 * @var bool $jumpKeepsTempFilter
 * @var bool $titleKeepsFilterPreset
 * @var bool $titleKeepsTempFilter
 * @var bool $topSearchAllLibraries
 * @var bool $tagsAllLibraries
 * @var bool $showFilterChipsInPathBar
 */
$default = static fn(string $key): string => SettingsRegistry::defaultBool($key) ? '1' : '0';
?>
<div id="filter-options-menu" class="menu menu--fixed" role="dialog" aria-label="Filter options" hidden>
    <div class="menu-group">
        <div class="menu-heading">Changing Folder or Library</div>
        <label class="menu-item" data-tooltip="Going to another folder or library keeps the filter preset.">
            <input type="checkbox" data-action-change="filter-options.save-flag"
                   data-setting-key="ui.jump_keeps_filter_preset"
                   data-default="<?= $default('ui.jump_keeps_filter_preset') ?>"
                   data-state-field="jumpKeepsFilterPreset"
                   data-shell-attribute="data-jump-keeps-filter-preset"<?= $jumpKeepsFilterPreset ? ' checked' : '' ?>>
            <span>Keep Filter Preset</span>
        </label>
        <label class="menu-item" data-tooltip="Going to another folder or library keeps the search text.">
            <input type="checkbox" data-action-change="filter-options.save-flag"
                   data-setting-key="ui.jump_keeps_search"
                   data-default="<?= $default('ui.jump_keeps_search') ?>"
                   data-state-field="jumpKeepsSearch"<?= $jumpKeepsSearch ? ' checked' : '' ?>>
            <span>Keep Search</span>
        </label>
        <label class="menu-item" data-tooltip="Going to another folder or library keeps the temporary filter, such as a tag.">
            <input type="checkbox" data-action-change="filter-options.save-flag"
                   data-setting-key="ui.jump_keeps_temp_filter"
                   data-default="<?= $default('ui.jump_keeps_temp_filter') ?>"
                   data-state-field="jumpKeepsTempFilter"<?= $jumpKeepsTempFilter ? ' checked' : '' ?>>
            <span>Keep Temporary Filter</span>
        </label>
    </div>

    <div class="menu-group">
        <div class="menu-heading">Opening a Title</div>
        <label class="menu-item" data-tooltip="Opening a title from a poster or the top search keeps the filter preset.">
            <input type="checkbox" data-action-change="filter-options.save-flag"
                   data-setting-key="ui.title_keeps_filter_preset"
                   data-default="<?= $default('ui.title_keeps_filter_preset') ?>"
                   data-state-field="titleKeepsFilterPreset"
                   data-shell-attribute="data-title-keeps-filter-preset"<?= $titleKeepsFilterPreset ? ' checked' : '' ?>>
            <span>Keep Filter Preset</span>
        </label>
        <label class="menu-item" data-tooltip="Opening a title from a poster or the top search keeps the temporary filter, such as a tag.">
            <input type="checkbox" data-action-change="filter-options.save-flag"
                   data-setting-key="ui.title_keeps_temp_filter"
                   data-default="<?= $default('ui.title_keeps_temp_filter') ?>"
                   data-state-field="titleKeepsTempFilter"<?= $titleKeepsTempFilter ? ' checked' : '' ?>>
            <span>Keep Temporary Filter</span>
        </label>
    </div>

    <div class="menu-group">
        <div class="menu-heading">Search and Tags</div>
        <?php // The box is checked while the stored ui.top_search_all_libraries is off, and
              // data-default stays the stored default, which app/filter-options turns round.?>
        <label class="menu-item" data-tooltip="A search from the top bar looks only in the library and the folder that the Media Table shows.">
            <input type="checkbox" data-action-change="filter-options.save-flag"
                   data-setting-key="ui.top_search_all_libraries"
                   data-default="<?= $default('ui.top_search_all_libraries') ?>"
                   data-inverted="1"
                   data-shell-attribute="data-search-all-libraries"<?= $topSearchAllLibraries ? '' : ' checked' ?>>
            <span>Search Only Current Library and Folder</span>
        </label>
        <label class="menu-item" data-tooltip="A tag from the path bar shows its titles in every library and leaves the current folder.">
            <input type="checkbox" data-action-change="filter-options.save-flag"
                   data-setting-key="ui.tags_all_libraries"
                   data-default="<?= $default('ui.tags_all_libraries') ?>"
                   data-state-field="tagsAllLibraries"<?= $tagsAllLibraries ? ' checked' : '' ?>>
            <span>Open Tags in All Libraries</span>
        </label>
    </div>

    <div class="menu-group">
        <div class="menu-heading">Path Bar</div>
        <label class="menu-item" data-tooltip="Active filters show as chips in the path bar.">
            <input type="checkbox" data-action-change="filter-options.save-flag"
                   data-setting-key="path_nav.show_filter_chips"
                   data-default="<?= $default('path_nav.show_filter_chips') ?>"
                   data-state-field="showFilterChipsInPathBar"<?= $showFilterChipsInPathBar ? ' checked' : '' ?>>
            <span>Show Active Filters</span>
        </label>
    </div>

    <div class="menu-group">
        <div class="menu-row">
            <a class="menu-item" href="<?= ViewEscape::escape(AppLink::url(SettingsDestination::MediaTable, section: 'filters')) ?>">
                <i class="<?= Icon::Settings->classes() ?> menu-item-slot" aria-hidden="true"></i>
                <span>Filter Settings</span>
            </a>
            <button type="button" class="btn btn--link" id="filter-options-reset" data-action="filter-options.reset"
                    data-tooltip="Sets every option in this menu back to its default, on the settings page too.">Reset</button>
        </div>
    </div>
</div>
