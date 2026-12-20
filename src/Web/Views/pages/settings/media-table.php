<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Config\SettingsPage;
use App\Web\Help\HelpSubject;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsPageBaseline;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * The Media Table settings page: how the media table opens, looks and behaves.
 *
 * It is the reference page for the settings shell (docs/SETTINGS_UI.md): one page
 * form, a page header with Reset and Save, the sections listed in `$shellSections` and a
 * section rail built from that list. Each section is a partial under
 * `partials/settings/media-table/`, and the keys they render are declared on
 * `SettingsPage::MediaTable`.
 *
 * Expected variables injected by the controller:
 *
 * @param array<string, string> $values
 *     Flat key-value map of currently stored config entries. Known keys:
 *     - `ui.default_view_mode`:             "last_used" | "flat" | "folder" | "tree" | "posters"
 *     - `ui.posters_card_size`:              "small" | "medium" | "large"
 *     - `ui.default_header_visibility`:     "last_used" | "show" | "hide"
 *     - `ui.default_filter_preset`:         "last_used" | "__none__" | preset ID
 *     - `ui.default_column_preset`:         "last_used" | "__none__" | preset ID
 *     - `ui.default_library`:               "last_used" | "__all__" | library ID
 *     - `ui.default_style_presets`:         "last_used" | "__none__" | "__all__" | comma-separated preset IDs
 *     - `ui.default_sort_field`:            column name (e.g. "file.file_path")
 *     - `ui.default_sort_direction`:        "asc" | "desc"
 *     - `ui.defer_initial_table_load`:      "0" | "1"
 *     - `ui.folder_row_style`:              "normal" | "dim" | "shaded" | "accent"
 *     - `ui.tree_guide_lines`:              "0" | "1", lines from open folders in Tree view
 *     - `ui.folder_values`:                 "0" | "1", the values on Folder view's folder rows
 *     - `ui.tree_expand_all_rows`:          5000 | 10000 | 25000 | 50000, the most rows Expand All opens
 *     - `ui.table_styled_dividers`:         "0" | "1", styled `|` between multi-track
 *                                             cell values. Off joins the same glyph as
 *                                             plain text. Default on.
 *     - `ui.table_auto_expand_columns`:     "0" | "1", fit Auto and Fit Content columns to the rows as the table loads them
 *                                             to the widest on-screen value. Default off.
 *     - `ui.table_thin_scrollbars`:         "0" | "1", thin scrollbars in the media table.
 *     - `ui.table_grid_lines`:              "0" | "1", a line between the media table's rows.
 *     - `ui.table_row_checkboxes`:          "0" | "1", draw the media table's checkboxes.
 *     - `ui.table_natural_sort`:            "0" | "1", sort text with digit runs by value.
 *     - `ui.table_pinned_columns`:          "0" | "1", honor a column's pinned flag.
 *     - `ui.player_video_transcode`:        "ask" | "always" | "never", what the preview
 *                                             player does when the browser cannot decode
 *                                             a file's video stream.
 *     - `ui.player_default_volume`:         integer string (0..100), volume a preview opens at.
 *     - `ui.check_file`:                    "0" | "1"
 *     - `ui.check_file_auto_scan`:          "0" | "1"
 *     - `ui.library_stats_ttl_minutes`:     integer string (1..10080)
 *     - `ui.show_poster_in_detail`:         "0" | "1"
 *     - `ui.show_banner_in_detail`:         "none" | "banner" | "fanart"
 *     - `ui.title_tags_in_detail`:          "fit" | "group" | "limited" | "count", how
 *                                             title tags fit on the detail panel header.
 *     - `ui.title_tags_order_in_detail`:    "manual_first" | "alphabetical"
 *     - `ui.title_tags_compact_in_detail`:  "0" | "1", drop the wand marker from an
 *                                             automatically assigned chip on the detail panel.
 *     - `ui.external_ids_compact_in_detail`: "0" | "1", drop the id numbers from the detail
 *                                             panel's external link chips.
 *     - `ui.media_panel_band`:              "full" | "slim", the 122 px band or the 44 px line, in every view of the panel.
 *     - `ui.media_panel_ratings`:           "0" | "1", ratings on the band's title line.
 *     - `ui.media_panel_title_tags`:        "0" | "1", title tags on the band's title line.
 *     - `ui.media_panel_location`:          "short" | "full" | "off", the band's folder line.
 *     - `ui.media_panel_tab_summaries`:     "0" | "1", short summaries on the band's tabs.
 *     - `ui.media_panel_connections`:       "0" | "1", the connection links on the band.
 *     - `ui.media_panel_ids`:               "0" | "1", the TVDB, TMDB and IMDb chips.
 *     - `ui.media_panel_copy_buttons`:      "0" | "1", copy buttons shown at rest.
 *     - `ui.media_panel_sheet_keep_open`:   "0" | "1", the panel's sheet, at a band's tabs
 *                                             or the library drawer, stays open across
 *                                             rows and bands.
 *     - `ui.media_panel_episode_columns`:   comma list of comparison columns, for Episodes
 *                                             and Tracklist.
 *     - `ui.media_panel_selection_columns`: comma list of comparison columns, for a selection.
 *     - `ui.media_panel_folder_files_columns`: comma list of file columns, for a folder's
 *                                             Files.
 *     - `path_nav.recent_paths_max`:        integer string (1..500)
 *     - `path_nav.favorites_max`:           integer string (1..500)
 *     - `path_nav.show_filter_chips`:       "0" | "1"
 *     - `ui.jump_keeps_filter_preset`:      "0" | "1", a jump keeps the filter preset.
 *     - `ui.jump_keeps_search`:             "0" | "1", a jump keeps the search text.
 *     - `ui.jump_keeps_temp_filter`:        "0" | "1", a jump keeps the temporary filter.
 *     - `ui.title_keeps_filter_preset`:     "0" | "1", opening a title keeps the filter preset.
 *     - `ui.title_keeps_temp_filter`:       "0" | "1", opening a title keeps the temporary filter.
 *     - `ui.top_search_all_libraries`:      "0" | "1", a top search looks in every library.
 *     - `ui.tags_all_libraries`:            "0" | "1", a path bar tag looks in every library.
 *     - `ui.online_presets`:                "0" | "1", the builders' Templates offer the preset website's presets.
 *
 * @param array<string, array{
 *     type:     string,       // e.g. "string", "bool", "number"
 *     category: string,       // e.g. "ui", "path_nav"
 *     default:  string
 * }> $defaults
 *     Schema metadata for every known config key, keyed the same as `$values`.
 *     Used to supply fallback values when a key has no stored value.
 *
 * @param array<int, array{
 *     id?:        int|string,
 *     name?:      string,
 *     columns?:   array<int, mixed>,
 *     is_system?: bool
 * }> $columnPresets
 *     Saved column presets, offered by the Default Column Preset row.
 *
 * @param array<int, array{
 *     id?:        int|string,
 *     name?:      string,
 *     rules?:     array<int, mixed>,
 *     is_system?: bool
 * }> $filterPresets
 *     Saved filter presets, offered by the Default Filter Preset row.
 *
 * @param array<int, array{
 *     id?:        int|string,
 *     name?:      string,
 *     styles?:    array<int, mixed>,
 *     is_system?: bool
 * }> $stylePresets
 *     Saved style presets, offered by the Default Style Presets row.
 *
 * @param array<int, array{
 *     id?:        int|string,
 *     name?:      string
 * }> $libraries
 *     All libraries, offered by the Default Library row.
 *
 * @internal string $_SESSION['_csrf_token'] is the CSRF token this page's forms post back.
 */

/** @var array<string, string> $values */
$values = $values ?? [];
/** @var array<string, array{type: string, category: string, default: string, min?: int, max?: int}> $defaults */
$defaults = $defaults ?? [];
/** @var list<\App\MediaTable\Presets\UiPreset> $columnPresets */
$columnPresets = $columnPresets ?? [];
/** @var list<\App\MediaTable\Presets\UiPreset> $filterPresets */
$filterPresets = $filterPresets ?? [];
/** @var list<\App\MediaTable\Presets\UiPreset> $stylePresets */
$stylePresets = $stylePresets ?? [];
/** @var list<array{id?: int|string, name?: string}> $libraries */
$libraries = $libraries ?? [];
/** @var array<string, string> $client_mounts */
$client_mounts = is_array($client_mounts ?? null) ? $client_mounts : [];
$client_filesystem = Cast::toString($client_filesystem ?? 'windows');

$csrf = Cast::toString($_SESSION['_csrf_token'] ?? '');
$csrfEsc = ViewEscape::escape($csrf);

// $val returns the DB value, null when not set, so number inputs render blank.
// $def returns the official default from the central map, which toggles and selects use
// as a fallback.
$val = static fn(string $k) => $values[$k] ?? null;
$def = static fn(string $k) => $defaults[$k]['default'] ?? '';

/**
 * The `min`/`max` attribute for a number field, taken from the registry's own bounds.
 *
 * A bound is an integer in `SettingsRegistry` and reaches the page as one, so it renders
 * through a cast rather than through the escaper. A number cannot carry markup, and the
 * cast says which of the two this is. `$absent` covers a key with no bound declared and is
 * escaped rather than trusted, so this helper is not an exception to the rule the page
 * follows everywhere else.
 */
$bound = static fn(string $k, string $which, string $absent = ''): int|string
    => isset($defaults[$k][$which])
        ? (int) $defaults[$k][$which]
        : ViewEscape::escape($absent);

// A switch says its own state, so it draws no caption beside it. An inverted switch is on while
// its setting is off, for a name that says the opposite of its key.
$toggle = static function (string $name, bool $checked, bool $inverted = false): string {
    return ToggleSwitch::setting($name, $checked, inverted: $inverted);
};

$isBool = static fn(mixed $raw): bool => in_array(strtolower(trim(Cast::toString($raw))), ['1', 'true', 'yes', 'on'], true);

// $adv marks a row as advanced and $advancedToggle draws the Show Advanced switch. Both are
// inherited by the section partials this page includes. Hiding is CSS only. See the
// partial's docblock for why the rows must stay in the form.
require __DIR__ . '/../../partials/settings/_advanced.php';
/** @var callable(string ...): string $adv */
/** @var callable(\App\Web\Config\SettingsPage, bool): string $advancedToggle */
$showAdvancedSettings = (bool) ($showAdvancedSettings ?? false);

// The sections, in page order. The rail is built from this list, and each partial renders
// its header from the same entry, so the two cannot disagree.
$shellSections = [
    'defaults'          => ['title' => 'Defaults', 'icon' => Icon::SettingsGeneral, 'description' => 'What the ' . OptionName::html('Media Table') . ' opens with, unless its address names another choice.'],
    'appearance'        => ['title' => 'Appearance', 'icon' => Icon::Preview, 'description' => 'How the table and its scrollbars look.'],
    'detail-panel'      => ['title' => 'Media Panel', 'icon' => Icon::BuilderColumns->glyph(), 'description' => 'The panel that opens above the table for a selected row.'],
    'folder-navigation' => ['title' => 'Navigation', 'icon' => 'fa-route', 'description' => 'Moving between folders, libraries, and paths.'],
    'filters'           => ['title' => 'Filters', 'icon' => Icon::BuilderFilter->glyph(), 'description' => 'What changing folder or library keeps, and where searches and tags look.'],
    'presets'           => ['title' => 'Presets', 'icon' => Icon::Website->glyph(), 'description' => 'Where the preset builders take presets from, and whether a menu of presets shows their descriptions.'],
    'path-translation'  => ['title' => 'Client Path Translation', 'icon' => Icon::PathMapping->glyph(), 'description' => 'How paths are shown here, and which client roots they map to on the server. The mappings below save with their own ' . OptionName::html('Save Path Translation') . ' button.', 'tag' => 'Advanced', 'advanced' => true, 'help' => HelpSubject::ClientPathTranslation->topic()],
    'file-checks'       => ['title' => 'File Checks', 'icon' => 'fa-file-circle-check', 'description' => 'Whether rows show missing or changed files, and when a bulk rename asks first.'],
    'playback'          => ['title' => 'Playback', 'icon' => Icon::TransportPlay, 'description' => 'Previewing a file in the browser.'],
    'performance'       => ['title' => 'Performance', 'icon' => Icon::Performance->glyph(), 'description' => 'Load order and background recalculation.', 'tag' => 'Advanced', 'advanced' => true],
];
require __DIR__ . '/../../partials/settings/_shell.php';
/** @var callable(string, string=): string $sectionHead */
/** @var callable(string=): string $shellRail */

// The Reset button's baseline. The page names its SettingsPage case and takes the key
// list from there, so it holds no copy of that list to fall behind the one the save
// handler enforces.
$baseline = SettingsPageBaseline::build(
    SettingsPage::MediaTable->keys(),
    $values,
);
$pageDefaultsJson = ViewEscape::jsonAttribute($baseline['defaults']);
$allAtDefaults = $baseline['allAtDefaults'];
?>

<div class="settings-page"<?= $showAdvancedSettings ? '' : ' data-hide-advanced' ?>>

    <form id="settings-media-table-form" class="js-settings-form"
          hx-post="/settings/media-table/save"
          hx-target="#settings-save-status"
          hx-swap="innerHTML"
          data-defaults="<?= $pageDefaultsJson ?>"
          data-settings-form-post="changed" method="post">

        <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">

        <header class="settings-action-bar" data-page-head>
            <div class="settings-header-text">
                <h1 class="settings-action-bar-title">Media Table</h1>
                <p class="settings-header-sub">How the media table opens, looks, and behaves.</p>
            </div>
            <div class="settings-action-bar-actions">
                <?= $advancedToggle(SettingsPage::MediaTable, $showAdvancedSettings) ?>
                <button id="settings-reset-btn" type="button" class="btn btn--ghost"
                        data-action-enter="settings.preview-defaults"
                        data-action-leave="settings.restore-defaults"
                        data-action="settings.commit-defaults"
                        <?= $allAtDefaults ? 'disabled' : '' ?>>
                    <i class="<?= Icon::Reset->classes() ?>" aria-hidden="true"></i>
                    Reset Defaults
                </button>
                <button id="settings-save-btn" type="submit" class="btn btn--primary" disabled>
                    <i class="<?= Icon::Save->classes() ?>" aria-hidden="true"></i>
                    Save
                </button>
                <span id="settings-save-status" class="settings-save-status" role="status" aria-live="polite"></span>
            </div>
        </header>

        <div class="settings-page-main">
            <?php include __DIR__ . '/../../partials/settings/media-table/section-defaults.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/media-table/section-appearance.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/media-table/section-detail-panel.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/media-table/section-navigation.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/media-table/section-filters.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/media-table/section-presets.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/media-table/section-path-translation.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/media-table/section-file-checks.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/media-table/section-playback.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/media-table/section-performance.php'; ?>

        </div>

        <?= $shellRail() ?>
    </form>

</div><?php // /.settings-page
