<?php
declare(strict_types=1);
use App\Web\Presenters\MediaComparisonTable;
use App\Web\Presenters\MediaFolderFilesTable;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\SettingsValueLabels;

/**
 * Media Panel settings describe the panel that opens above the table for a selected row.
 * All variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(mixed): bool $isBool Truthy-string test.
 * @var callable(string, bool): string $toggle Renders a toggle control.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 */
?>
<section class="settings-section" id="detail-panel">
    <?= $sectionHead('detail-panel') ?>
    <div class="card">

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-show-poster-in-detail">Show Poster</strong>
                <span class="settings-row-desc">The media panel shows the selected title's poster.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.show_poster_in_detail', $isBool($val('ui.show_poster_in_detail') ?? $def('ui.show_poster_in_detail'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Title Tags</strong>
                <span class="settings-row-desc">Tags that do not fit beside the title move into a +N chip. <?= OptionName::html('Group Sources When Full') ?> first combines each app's tags into one chip, such as Plex 6.</span>
            </div>
            <div class="settings-row-value">
                <?php
                $tagModes = [
                    ["value" => "fit", "label" => "Fit to Row"],
                    ["value" => "group", "label" => "Group Sources When Full"],
                    ["value" => "limited", "label" => "First Three"],
                    ["value" => "count", "label" => "One Chip"],
                ];
                // A value no option names, such as one a retired option left behind, shows as the default.
                $current = $val('ui.title_tags_in_detail') ?? '';
                if (!in_array($current, array_column($tagModes, 'value'), true)) {
                    $current = $def('ui.title_tags_in_detail');
                }
                ?>
                <div data-combo="<?= SettingsDropdown::attribute([
                        "name" => "ui.title_tags_in_detail",
                        "options" => $tagModes,
                        "value" => $current,
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Tag Order</strong>
                <span class="settings-row-desc">Tags at the end of the order are the first to move into the +N chip. <?= OptionName::html('Manual Tags First') ?> puts the tags you assigned ahead of app and rule tags, and both parts stay alphabetical.</span>
            </div>
            <div class="settings-row-value">
                <?php $current = ViewEscape::escape($val('ui.title_tags_order_in_detail') ?? $def('ui.title_tags_order_in_detail')); ?>
                <div data-combo="<?= SettingsDropdown::attribute([
                        "name" => "ui.title_tags_order_in_detail",
                        "options" => [
                                ["value" => "manual_first", "label" => "Manual Tags First"],
                                ["value" => "alphabetical", "label" => "Alphabetical"],
                        ],
                        "value" => $current,
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-title-tags-compact-in-detail">Compact Tag Chips</strong>
                <span class="settings-row-desc">A tag assigned by a rule or a connection drops its wand marker, leaving the tag's own icon and name.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.title_tags_compact_in_detail', $isBool($val('ui.title_tags_compact_in_detail') ?? $def('ui.title_tags_compact_in_detail'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Panel Background</strong>
                <span class="settings-row-desc">The image behind the media panel's header and the library's header. A title without the chosen image shows the other kind of image, then its poster, then a placeholder picture, and None shows the placeholder for every title but an album. An episode's still comes first unless None is chosen, and an album's fanart comes first whatever is chosen.</span>
            </div>
            <div class="settings-row-value">
                <?php $current = ViewEscape::escape($val('ui.show_banner_in_detail') ?? $def('ui.show_banner_in_detail')); ?>
                <div data-combo="<?= SettingsDropdown::attribute(["name" => "ui.show_banner_in_detail", "options" => [["value" => "none", "label" => "None"], ["value" => "banner", "label" => "Banner"], ["value" => "fanart", "label" => "Fanart"]], "value" => $current]) ?>"></div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-external-ids-compact-in-detail">Compact ID Chips</strong>
                <span class="settings-row-desc">The TVDB, TMDB, and IMDb chips drop their ID numbers, leaving each site's name as the link.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.external_ids_compact_in_detail', $isBool($val('ui.external_ids_compact_in_detail') ?? $def('ui.external_ids_compact_in_detail'))) ?>
            </div>
        </div>

        <?php
        /*
         * The band options. The panel's own options menu writes the same keys, so a change
         * in either place shows in the other.
         */
        // A value no option names shows as the default.
        $choice = static function (string $key, array $options) use ($val, $def): string {
            $current = $val($key) ?? '';
            return in_array($current, array_column($options, 'value'), true) ? $current : $def($key);
        };
        /**
         * @param array<string, string> $labels
         * @return list<array{value: string, label: string}>
         */
        $asOptions = static function (array $labels): array {
            $options = [];
            foreach ($labels as $value => $label) {
                $options[] = ['value' => (string) $value, 'label' => $label];
            }
            return $options;
        };
        $bandOptions = $asOptions(SettingsValueLabels::MEDIA_PANEL_BAND);
        $locationOptions = $asOptions(SettingsValueLabels::MEDIA_PANEL_LOCATION);
        ?>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Band Height</strong>
                <span class="settings-row-desc"><?= OptionName::html('Full') ?> draws the band 122 px tall, with tabs that open the sheet, and <?= OptionName::html('Slim') ?> draws it as one line 44 px tall, whether it shows the library, a file, or a selection, so the table stays where it is when you click a row or clear the selection. On the slim line, the <?= OptionName::html('Explore Library') ?> button still opens the library's drawer under it, and the band options button beside it sets the band back to <?= OptionName::html('Full') ?>.</span>
            </div>
            <div class="settings-row-value">
                <div data-combo="<?= SettingsDropdown::attribute([
                        "name" => "ui.media_panel_band",
                        "options" => $bandOptions,
                        "value" => $choice('ui.media_panel_band', $bandOptions),
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-media-panel-ratings">Ratings on the Band</strong>
                <span class="settings-row-desc">The band shows the first two ratings a title has, in the order IMDb, TMDB, Rotten Tomatoes, and Metacritic.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.media_panel_ratings', $isBool($val('ui.media_panel_ratings') ?? $def('ui.media_panel_ratings'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-media-panel-title-tags">Title Tags on the Band</strong>
                <span class="settings-row-desc">The band shows the tags set to show in the media panel.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.media_panel_title_tags', $isBool($val('ui.media_panel_title_tags') ?? $def('ui.media_panel_title_tags'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Location</strong>
                <span class="settings-row-desc">The band's folder line shows the folder the choice names, and <?= OptionName::html('Off') ?> leaves the line out.</span>
            </div>
            <div class="settings-row-value">
                <div data-combo="<?= SettingsDropdown::attribute([
                        "name" => "ui.media_panel_location",
                        "options" => $locationOptions,
                        "value" => $choice('ui.media_panel_location', $locationOptions),
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-media-panel-tab-summaries">Tab Summaries</strong>
                <span class="settings-row-desc">The <?= OptionName::html('File') ?>, <?= OptionName::html('Tracks') ?>, and <?= OptionName::html('Sources') ?> tabs carry a short summary beside their names, and the <?= OptionName::html('Files') ?>, <?= OptionName::html('Episodes') ?>, <?= OptionName::html('Tracklist') ?>, and <?= OptionName::html('Cast') ?> tabs carry their counts.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.media_panel_tab_summaries', $isBool($val('ui.media_panel_tab_summaries') ?? $def('ui.media_panel_tab_summaries'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-media-panel-connections">Connection Links</strong>
                <span class="settings-row-desc">The band links to the title in each media manager and media server that holds it.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.media_panel_connections', $isBool($val('ui.media_panel_connections') ?? $def('ui.media_panel_connections'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-media-panel-ids">ID Chips</strong>
                <span class="settings-row-desc">The band links to the title on TVDB, TMDB, and IMDb, and to an album and its artist on MusicBrainz.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.media_panel_ids', $isBool($val('ui.media_panel_ids') ?? $def('ui.media_panel_ids'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-media-panel-copy-buttons">Copy Buttons at Rest</strong>
                <span class="settings-row-desc">The media panel's copy buttons stay visible, instead of appearing only while the pointer is over them.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.media_panel_copy_buttons', $isBool($val('ui.media_panel_copy_buttons') ?? $def('ui.media_panel_copy_buttons'))) ?>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong id="setting-title-ui-media-panel-sheet-keep-open">Pin the Sheet Open</strong>
                <span class="settings-row-desc">The sheet under the media panel, or the library's drawer, stays open as the selection changes and across page loads, at the tab last used. The pin beside the sheet's close button sets the same.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('ui.media_panel_sheet_keep_open', $isBool($val('ui.media_panel_sheet_keep_open') ?? $def('ui.media_panel_sheet_keep_open'))) ?>
            </div>
        </div>

        <?php
        $comparisonColumns = [];
        foreach (MediaComparisonTable::COLUMNS as $columnKey => $column) {
            $comparisonColumns[] = ['value' => $columnKey, 'label' => $column['label']];
        }
        $folderFileColumns = [];
        foreach (MediaFolderFilesTable::COLUMNS as $columnKey => $column) {
            $folderFileColumns[] = ['value' => $columnKey, 'label' => $column['label']];
        }
        ?>
        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Episode Columns</strong>
                <span class="settings-row-desc">The columns that the <?= OptionName::html('Episodes') ?> and <?= OptionName::html('Tracklist') ?> panes show for comparison. The <?= OptionName::html('Columns') ?> menu above those panes changes the same choice, which is kept separate from the media table's column preset.</span>
            </div>
            <div class="settings-row-value">
                <div data-combo="<?= SettingsDropdown::attribute([
                        "name" => "ui.media_panel_episode_columns",
                        "options" => $comparisonColumns,
                        "value" => $val('ui.media_panel_episode_columns') ?? $def('ui.media_panel_episode_columns'),
                        "multiSelect" => true,
                        "checkmark" => true,
                        "closeOnSelect" => false,
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Selection Columns</strong>
                <span class="settings-row-desc">The columns the selection band's <?= OptionName::html('Files') ?> pane compares when two or more rows are selected.</span>
            </div>
            <div class="settings-row-value">
                <div data-combo="<?= SettingsDropdown::attribute([
                        "name" => "ui.media_panel_selection_columns",
                        "options" => $comparisonColumns,
                        "value" => $val('ui.media_panel_selection_columns') ?? $def('ui.media_panel_selection_columns'),
                        "multiSelect" => true,
                        "checkmark" => true,
                        "closeOnSelect" => false,
                ]) ?>"></div>
            </div>
        </div>

        <div class="settings-row">
            <div class="settings-row-key">
                <strong>Folder File Columns</strong>
                <span class="settings-row-desc">The columns a folder's <?= OptionName::html('Files') ?> pane lists beside each file's name: what each file is on disk, its subtitles and artwork included. The <?= OptionName::html('Columns') ?> menu over the list changes the same choice.</span>
            </div>
            <div class="settings-row-value">
                <div data-combo="<?= SettingsDropdown::attribute([
                        "name" => "ui.media_panel_folder_files_columns",
                        "options" => $folderFileColumns,
                        "value" => $val('ui.media_panel_folder_files_columns') ?? $def('ui.media_panel_folder_files_columns'),
                        "multiSelect" => true,
                        "checkmark" => true,
                        "closeOnSelect" => false,
                ]) ?>"></div>
            </div>
        </div>

    </div>
</section>
