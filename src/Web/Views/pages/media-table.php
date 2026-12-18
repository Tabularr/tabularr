<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\MediaControlRegistry;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\MediaComparisonTable;
use App\Web\Presenters\MediaFolderFilesTable;
use App\Web\Presenters\MediaViewIcon;
use App\Web\Presenters\TitleBackdrop;
use App\Web\Presenters\ViewEscape;
use App\Web\Templating\AssetVersionStamp;

/**
 * The Media Table page.
 *
 * File-browsing UI with view-mode toggles, path navigation breadcrumbs, history
 * and favorites, inline column and filter preset builders, a task-picker modal
 * for batch operations, and a detail side-panel.
 *
 * The page can defer the initial table fetch (`$deferInitialTableFetch`) to
 * reduce time-to-first-paint on slow connections.
 *
 * Expected variables injected by the controller:
 *
 * @param array{
 *     view?:             string,  // "flat" | "folder" | "tree"
 *     sort?:             string,  // column key for current sort
 *     dir?:              string,  // "asc" | "desc"
 *     filter_preset_id?: string,
 *     column_preset_id?: string,
 *     column_draft?:     string,  // the tab's unsaved change to the column preset
 *     q?:                string,  // keyword search
 *     path?:             string   // currently browsed directory path
 * } $state
 *     The current page state, typically derived from query-string parameters.
 *
 * @param array{
 *     page?: int
 * } $meta
 *     Pagination metadata (only `page` is accessed directly in this view).
 *
 * @param array<int, array<string, mixed>> $libraries
 *     Library configuration for the library-selector dropdown (rendered via
 *     the `library-preset-select` partial).
 *
 * @param array<int, array<string, mixed>> $filterPresets
 *     Saved filter presets for the filter-preset dropdown and the JS filter
 *     builder modal.
 *
 * @param array<int, array<string, mixed>> $columnPresets
 *     Saved column presets for the column-preset dropdown and the JS column
 *     builder modal.
 *
 * @param array<int, array<string, mixed>> $columnMetadata
 *     Complete column metadata catalog for the server-rendered table.
 *
 * @param array<string, string> $columnSortKeys
 *     Column sort keys used when a preset is selected before the builder opens.
 *
 * @param list<string> $enabledProviderServices
 *     Metadata sources this install can actually reach, from
 *     {@see \App\Config\Registry\ProviderAvailability::sourceKeys()}. The scan menus hide
 *     their entries for everything absent from this list.
 *
 * @param string[] $visibleColumnKeys
 *     Ordered list of column keys currently displayed in the media table.
 *     Defaults to a core set if not provided.
 *
 * @param array<int, array<string, mixed>> $visibleColumnConfigs
 *     Full configuration objects for each visible column (used by JS).
 *
 * @param array{sort: string, dir: string}|null $defaultSort
 *     The saved default sort, used by a column preset that sets no sort.
 *
 * @param string $csrfToken
 *     Request-verification token used by Media page mutation forms.
 *
 * @param bool $deferInitialTableFetch
 *     When `true`, the media table is loaded via a second HTMX request
 *     after the page shell renders; otherwise the table partial is
 *     inlined via `include`.
 *
 * @param bool $treeDoubleClickNavigate
 *     When `true`, double-clicking a folder row in the tree view navigates
 *     into that folder.  When `false`, it expands or collapses the folder.
 *
 * @param int $treeTitlePreExpandDepth
 *     Number of title-folder levels expanded when the folder opens.
 *
 * @param int $treeExpandAllRows
 *     The most rows Tree view's Expand All opens, one of `SettingsRegistry::TREE_EXPAND_ALL_ROW_LIMITS`.
 *
 * @param string $folderRowStyle
 *     How folder rows stand apart from file rows, one of `SettingsRegistry::FOLDER_ROW_STYLES`.
 *
 * @param bool $treeGuideLines
 *     When `true`, Tree view draws a line from each open folder down past its last row.
 *
 * @param bool $folderValues
 *     When `true`, Folder view's folder rows show what their files share, with their totals.
 *     When `false`, the page asks for none of them, so a folder row shows its name alone.
 *
 * @param bool $autoExpandColumns
 *     When `true`, Auto / Fit Content columns grow to the widest on-screen value.
 *
 * @param bool $tableThinScrollbars
 *     When `true`, the media table uses slim scrollbars.
 *
 * @param bool $tableGridLines
 *     When `true`, the media table rules a line between its rows.
 *
 * @param bool $tableRowCheckboxes
 *     When `true`, the media table draws its row checkboxes and the select-all box.
 *
 * @param bool $naturalSort
 *     When `true`, the media table sorts numbers in names by value.
 *
 * @param bool $checkFilesOnDisk
 *     When `true`, each row is checked against the disk for a missing or changed file.
 *
 * @param bool $jumpKeepsFilterPreset
 * @param bool $jumpKeepsSearch
 * @param bool $jumpKeepsTempFilter
 * @param bool $titleKeepsFilterPreset
 * @param bool $titleKeepsTempFilter
 * @param bool $tagsAllLibraries
 * @param bool $showFilterChipsInPathBar
 *     The switches of the Filter options menu, each the value of its Filters setting.
 *     `$topSearchAllLibraries` is a layout global.
 *
 * @param array{by_id: array<int, array{view: string, name: string}>, own: string, shown: bool}|null $libraryView
 *     The view each library names, by its id, the person's own view, and whether the page shows
 *     a library's view, for `app/library-view`.
 *
 * @param array<int, array<string, mixed>> $taskDefinitions
 *     Task type catalog for the task-picker modal.
 *
 * @param array{order: string, task_keys: list<string>} $pinnedTasks
 *     The pinned tasks in display order, from PinnedTaskService.
 *
 * @param string[] $libraryPaths
 *     Root paths from all configured libraries, injected into the
 *     path-navigation bar's `data-library-paths` attribute for auto-complete
 *     and validation.
 *
 * @param array<string, list<string>> $libraryPathSources
 *     Each library path's media server types, and `servarr` for a path with a media manager,
 *     keyed by path and injected into the path-navigation bar's `data-library-path-sources`
 *     attribute, so a scan menu offers only what the path's connections can do.
 *
 * @param array<int, array<string, mixed>> $conditionLabels
 *     Source and field labels for filter chips before a builder opens.
 *
 * @param array{
 *     libraries?:            array<int, array{id: int, name: string, root_paths: string[], folders: list<array{id: int, path: string}>}>,
 *     library_folders?:      array<int, array{id: int, name: string, library_id: int, group: string}>,
 *     title_tags?:           array<int, array{id: string, name: string, color: string, icon: string}>,
 *     mediamanager_tags?:         array<int, array{name: string}>,
 *     mediamanager_custom_formats?: array<int, array{name: string}>
 * } $filterLookupData
 *     Pre-fetched lookup data used by the filter and style builder value suggestions.
 *     Tags and custom formats are name-only, deduped across instance types. The name
 *     is the rule-value currency, because remote ids collide across radarr and sonarr.
 *
 * @param string $mercureUrl
 *     Mercure hub URL for real-time push updates.
 *
 * @param array{id: int, name: string, path: string, crumb: string}|null $titlePlace
 *     The title the page opens on, which the path bar names and `#filter-title-id` holds.
 *
 * @param bool $titleGone
 *     True when the URL named a title that no longer exists, which the page says in a toast.
 *
 * @param string $workFolderName
 *     The work folder `work_folder_id` shows alone, or "". Its chip stands where the library
 *     dropdown does, and the path bar is hidden, because it navigates library paths only.
 *
 * @internal string $_SESSION['_csrf_token'] is expected by included partials.
 */

$state = $state ?? [];
/** @var array{view?: string, page?: int, sort?: string, dir?: string, q?: string, path?: string, filter_preset_id?: string, column_preset_id?: string, column_draft?: string, task_result_job_id?: int|null, work_folder_id?: int|null, temp_filters?: string, show_comparison_columns?: string, hide_task_context?: string} $state */
$libraries = $libraries ?? [];
/** @var array<int, array<string, mixed>> $libraries */
$workFolderName = Cast::toString($workFolderName ?? '');
$inWorkFolder = (int) ($state['work_folder_id'] ?? 0) > 0 && $workFolderName !== '';
$filterPresets = $filterPresets ?? [];
/** @var array<int, array<string, mixed>> $filterPresets */
$columnPresets = $columnPresets ?? [];
/** @var array<int, array<string, mixed>> $columnPresets */
$columnMetadata = $columnMetadata ?? [];
/** @var array<int, array<string, mixed>> $columnMetadata */
$columnSortKeys = $columnSortKeys ?? [];
/** @var array<string, string> $columnSortKeys */
$enabledProviderServices = $enabledProviderServices ?? [];
/** @var list<string> $enabledProviderServices */
// One authority for the built-in layout: the catalog that declares it.
$visibleColumnKeys = $visibleColumnKeys ?? MediaColumnReferenceCatalog::defaultColumnKeys();
/** @var string[] $visibleColumnKeys */
$visibleColumnConfigs = $visibleColumnConfigs ?? [];
/** @var array<int, array<string, bool|string>> $visibleColumnConfigs */
$deferInitialTableFetch = (bool) ($deferInitialTableFetch ?? false);
$folderRowStyle = SettingsRegistry::folderRowStyle(Cast::toString($folderRowStyle ?? ''));
$treeGuideLines = (bool) ($treeGuideLines ?? false);
$folderValues = (bool) ($folderValues ?? false);
$autoExpandColumns = (bool) ($autoExpandColumns ?? true);
$tableThinScrollbars = (bool) ($tableThinScrollbars ?? true);
$tableGridLines = (bool) ($tableGridLines ?? true);
$tableRowCheckboxes = (bool) ($tableRowCheckboxes ?? false);
$naturalSort = (bool) ($naturalSort ?? false);
$checkFilesOnDisk = (bool) ($checkFilesOnDisk ?? true);
$jumpKeepsFilterPreset = (bool) ($jumpKeepsFilterPreset ?? true);
$jumpKeepsSearch = (bool) ($jumpKeepsSearch ?? false);
$jumpKeepsTempFilter = (bool) ($jumpKeepsTempFilter ?? false);
$titleKeepsFilterPreset = (bool) ($titleKeepsFilterPreset ?? false);
$titleKeepsTempFilter = (bool) ($titleKeepsTempFilter ?? false);
$titlePlace = is_array($titlePlace ?? null) ? $titlePlace : [];
$titlePlaceId = Cast::toInt($titlePlace['id'] ?? 0);
$titlePlaceName = Cast::toString($titlePlace['name'] ?? '');
$titlePlacePath = Cast::toString($titlePlace['path'] ?? '');
$titlePlaceCrumb = Cast::toString($titlePlace['crumb'] ?? '');
$titleGone = (bool) ($titleGone ?? false);
$topSearchAllLibraries = (bool) ($topSearchAllLibraries ?? true);
$tagsAllLibraries = (bool) ($tagsAllLibraries ?? true);
$showFilterChipsInPathBar = (bool) ($showFilterChipsInPathBar ?? true);

// Settings -> Media Table -> Pinned Columns. A ViewRenderer global, see
// WebRuntimeBootstrapper::beginRequest(), so this page and every table fragment fetched
// under it read one value.
$tablePinnedColumns = (bool) ($tablePinnedColumns ?? true);
$treeDoubleClickNavigate = (bool) ($treeDoubleClickNavigate ?? true);
$treeTitlePreExpandDepth = Cast::toInt($treeTitlePreExpandDepth ?? 1);
$treeExpandAllRows = SettingsRegistry::treeExpandAllRows(Cast::toInt($treeExpandAllRows ?? 0));
$taskDefinitions = $taskDefinitions ?? [];
/** @var array<int, array<string, mixed>> $taskDefinitions */
$pinnedTasks = $pinnedTasks ?? ['order' => 'alphabetical', 'task_keys' => []];
$libraryPaths = $libraryPaths ?? [];
/** @var string[] $libraryPaths */
$libraryPathSources = $libraryPathSources ?? [];
/** @var array<string, list<string>> $libraryPathSources */
$meta = $meta ?? [];
/** @var array{page?: int} $meta */
$conditionLabels = $conditionLabels ?? [];
/** @var array<int, array<string, mixed>> $conditionLabels */
$filterLookupData = $filterLookupData ?? [];
/** @var array<string, mixed> $filterLookupData */
?>
    <section class="content-header" data-page-head>
        <div class="toolbar-right">
        <span id="scan-libraries-btn-wrap"
              hx-get="/partials/scan-button"
              hx-target="this" hx-disinherit="hx-target" hx-trigger="load, scan-state-changed from:body, refresh-scan-button from:body, live-updates-opened from:body, run-start-time-came"
              hx-swap="innerHTML">
            <?php
            // First paint only. The wrapper's `load` trigger replaces this with the
            // authoritative partial immediately. Rendered from the same file rather
            // than hand-copied so the two cannot drift, and an idle placeholder is
            // the right guess for the moment before the real state arrives.
            $scanActive = false;
            $scanCount = 0;
            $scanQueuedCount = 0;
            $scanPresetState = [];
            include __DIR__ . '/../partials/scan-button.php';
            ?>
        </span>
            <button type="button" class="btn btn--secondary" id="media-start-task-btn"
                    data-action="task-picker.open-folders">
                <i class="<?= Icon::RunTask->classes() ?> button-icon" aria-hidden="true"></i>Run Task
            </button>
            <div class="toolbar-spacer"></div>
            <?php
            $detailShellVisible = (bool) ($mediaDetailShellVisible ?? true);
            // True while the panel is folded only because no library holds a file yet. The
            // stored preference still says visible, and app/table-layout opens it on the
            // first rows.
            $panelAwaitsFiles = (bool) ($mediaPanelAwaitsFiles ?? false);
            $detailToggleIcon = $detailShellVisible
                    ? 'fa-solid fa-arrow-up-from-bracket'
                    : 'fa-solid fa-arrow-right-to-bracket fa-rotate-90';
            $detailToggleTitle = $detailShellVisible ? 'Hide media panel' : 'Show media panel';
            ?>
            <button type="button"
                    class="btn btn--icon toolbar-panel-toggle-btn"
                    id="detail-shell-toggle-btn"
                    <?php /* data-tooltip rather than title, because app/bootstrap.js rewrites this
                         on every toggle and one element carrying both spellings would show two
                         tooltips, the native one stuck on the state the page was served in. */ ?>
                    data-tooltip="<?= ViewEscape::escape($detailToggleTitle); ?>"
                    aria-label="<?= ViewEscape::escape($detailToggleTitle); ?>"
                    <?php /* aria-expanded rather than aria-pressed, because the button shows and
                         hides a region, and a pressed .btn takes the accent wash on purpose. */ ?>
                    aria-controls="media-panel-shell"
                    aria-expanded="<?= $detailShellVisible ? 'true' : 'false'; ?>"
                    data-action="media-table.toggle-detail-shell">
                <i class="<?= $detailToggleIcon; ?>" aria-hidden="true"></i>
            </button>
            <div class="segmented-control view-toggle-group" role="group" aria-label="View mode">
                <button type="button"
                        class="segmented-control__item view-toggle-btn <?= (($state['view'] ?? 'flat') === 'flat') ? 'is-active' : ''; ?>"
                        data-view="flat"
                        data-tooltip="Flat View"
                        aria-label="Flat View">
                    <?= MediaViewIcon::html('flat') ?>
                </button>
                <button type="button"
                        class="segmented-control__item view-toggle-btn <?= (($state['view'] ?? '') === 'folder') ? 'is-active' : ''; ?>"
                        data-view="folder"
                        data-tooltip="Folder View"
                        aria-label="Folder View">
                    <?= MediaViewIcon::html('folder') ?>
                </button>
                <button type="button"
                        class="segmented-control__item view-toggle-btn <?= (($state['view'] ?? '') === 'tree') ? 'is-active' : ''; ?>"
                        data-view="tree"
                        data-tooltip="Tree View"
                        aria-label="Tree View">
                    <?= MediaViewIcon::html('tree') ?>
                </button>
                <button type="button"
                        class="segmented-control__item view-toggle-btn <?= (($state['view'] ?? '') === 'posters') ? 'is-active' : ''; ?>"
                        data-view="posters"
                        data-tooltip="Posters View"
                        aria-label="Posters View">
                    <?= MediaViewIcon::html('posters') ?>
                </button>
            </div>

            <?php include __DIR__ . '/../partials/style-preset-select.php'; ?>
            <?php include __DIR__ . '/../partials/column-preset-select.php'; ?>
            <?php include __DIR__ . '/../partials/filter-preset-select.php'; ?>
            <?php if ($inWorkFolder): ?>
                <span class="toolbar-scope-chip">
                    <i class="<?= Icon::FolderOpen->classes() ?>" aria-hidden="true"></i>
                    <span class="toolbar-scope-chip-label" data-tooltip="Work folder: <?= ViewEscape::escape($workFolderName) ?>">Work folder: <?= ViewEscape::name($workFolderName) ?></span>
                    <a class="btn btn--icon btn--xs btn--ghost" href="/media" aria-label="Show all libraries" data-tooltip="Show all libraries">
                        <i class="<?= Icon::Close->classes() ?>" aria-hidden="true"></i>
                    </a>
                </span>
            <?php else: ?>
                <?php include __DIR__ . '/../partials/library-preset-select.php'; ?>
            <?php endif; ?>
        </div>
    </section>

    <?php include __DIR__ . '/../partials/first-scan-notice.php'; ?>

    <form id="media-filters" method="get" action="/media" style="display:none;" aria-hidden="true">
        <input type="hidden" name="page" value="<?= (int) ($meta['page'] ?? 1); ?>" id="filter-page">
        <input type="hidden" name="sort"
               value="<?= ViewEscape::escape((string) ($state['sort'] ?? 'created_at')); ?>"
               id="filter-sort">
        <input type="hidden" name="dir"
               value="<?= ViewEscape::escape((string) ($state['dir'] ?? 'desc')); ?>" id="filter-dir">
        <input type="hidden" name="posters_sort"
               value="<?= ViewEscape::escape((string) ($state['posters_sort'] ?? '')); ?>" id="filter-posters-sort">
        <input type="hidden" name="posters_dir"
               value="<?= ViewEscape::escape((string) ($state['posters_dir'] ?? 'asc')); ?>" id="filter-posters-dir">
        <?php /* The order of Folder view's folders, which a page opens without and the history entry keeps. */ ?>
        <input type="hidden" name="folder_sort" value="" id="filter-folder-sort">
        <input type="hidden" name="folder_dir" value="asc" id="filter-folder-dir">
        <input type="hidden" name="view"
               value="<?= ViewEscape::escape((string) ($state['view'] ?? 'flat')); ?>"
               id="filter-view">
        <input type="hidden" name="_view_mode"
               value="<?= ViewEscape::escape((string) ($state['view'] ?? 'flat')); ?>" id="view-mode">
        <input type="hidden" name="filter_preset_id"
               value="<?= ViewEscape::escape((string) ($state['filter_preset_id'] ?? '')); ?>"
               id="filter-preset-id">
        <input type="hidden" name="column_preset_id"
               value="<?= ViewEscape::escape((string) ($state['table_column_preset_id'] ?? '')); ?>"
               id="filter-column-preset-id">
        <?php /* The Posters view remembers a column preset of its own. The toolbar's dropdown shows the one of what is on screen. */ ?>
        <input type="hidden" name="posters_column_preset_id"
               value="<?= ViewEscape::escape((string) ($state['posters_column_preset_id'] ?? '')); ?>"
               id="filter-posters-column-preset-id">
        <input type="hidden" name="column_draft"
               value="<?= ViewEscape::escape((string) ($state['column_draft'] ?? '')); ?>" id="column-draft">
        <input type="hidden" name="style_preset_ids"
               value="<?= ViewEscape::escape((string) ($state['style_preset_ids'] ?? '')); ?>"
               id="style-preset-ids">
        <input type="hidden" name="q" value="<?= ViewEscape::escape((string) ($state['q'] ?? '')); ?>"
               id="filter-q">
        <input type="hidden" name="path"
               value="<?= ViewEscape::escape((string) ($state['path'] ?? '')); ?>" id="filter-path">
        <?php /* The title the path's folder belongs to, while a title is the place. Its name rides on the control for the URL, and its label for the path bar, which names its folder when another title has its name. */ ?>
        <input type="hidden" name="title_id"
               value="<?= $titlePlaceId > 0 ? $titlePlaceId : ''; ?>"
               data-title-name="<?= ViewEscape::escape($titlePlaceName); ?>"
               data-title-path="<?= ViewEscape::path($titlePlacePath); ?>"
               data-title-label="<?= ViewEscape::escape($titlePlaceCrumb); ?>"
               id="filter-title-id">
        <input type="hidden" name="library_ids"
               value="<?= ViewEscape::escape((string) ($state['library_ids'] ?? '')); ?>"
               id="filter-library-ids">
        <?php /* The run's name rides on the control, as path-nav.js writes it when the menu opens a run. */ ?>
        <input type="hidden" name="task_result_job_id"
               value="<?= max(0, (int) ($state['task_result_job_id'] ?? 0)) ?: ''; ?>"
               data-task-label="<?= ViewEscape::escape(is_array($task_result_context ?? null) ? Cast::toString($task_result_context['task_label'] ?? '') : ''); ?>"
               id="task-result-job-id">
        <input type="hidden" name="work_folder_id"
               value="<?= max(0, (int) ($state['work_folder_id'] ?? 0)) ?: ''; ?>"
               id="filter-work-folder-id">
        <input type="hidden" name="temp_filters"
               value="<?= ViewEscape::escape((string) ($state['temp_filters'] ?? '')); ?>"
               id="filter-temp-filters">
        <input type="hidden" name="additional_files"
               value="<?= ViewEscape::escape((string) ($state['additional_files'] ?? '')); ?>"
               id="additional-files">
        <input type="hidden" name="show_comparison_columns"
               value="<?= ($state['show_comparison_columns'] ?? '') === '1' ? '1' : ''; ?>"
               id="show-comparison-columns">
        <input type="hidden" name="hide_task_context"
               value="<?= ($state['hide_task_context'] ?? '') === '1' ? '1' : ''; ?>"
               id="hide-task-context-columns">
    </form>

<?php include __DIR__ . '/../partials/media-table/column-builder-modal.php'; ?>

<?php $initialPath = ViewEscape::escape((string) ($state['path'] ?? '')); ?>
<?php $libraryPathsJson = ViewEscape::jsonAttribute(array_values($libraryPaths)); ?>
<?php $libraryPathSourcesJson = ViewEscape::jsonAttribute((object) $libraryPathSources); ?>
<?php
/** @var array{band?: string, ratings?: bool, title_tags?: bool, location?: string, tab_summaries?: bool, connections?: bool, ids?: bool, id_numbers?: bool, copy_buttons?: bool, keep_open?: bool, episode_columns?: list<string>, selection_columns?: list<string>, folder_files_columns?: list<string>} $panelOptions */
$panelOptions = $mediaPanelOptions ?? [];
// The band options ride on the shell, so the band's stylesheet shows or hides each part and
// a change from the options menu needs no new render. app/media-panel-sheet updates them.
$panelFlag = static fn(string $key, bool $default = true): string => ($panelOptions[$key] ?? $default) ? '1' : '0';
?>
    <section id="media-panel-shell" class="media-panel-shell"
             aria-label="Media panel"
             data-band="<?= ViewEscape::escape($panelOptions['band'] ?? 'full') ?>"
             data-sheet="closed"
             data-ratings="<?= $panelFlag('ratings') ?>"
             data-title-tags="<?= $panelFlag('title_tags') ?>"
             data-location="<?= ViewEscape::escape($panelOptions['location'] ?? 'short') ?>"
             data-tab-summaries="<?= $panelFlag('tab_summaries') ?>"
             data-connections="<?= $panelFlag('connections') ?>"
             data-ids="<?= $panelFlag('ids') ?>"
             data-id-numbers="<?= $panelFlag('id_numbers') ?>"
             data-copy-buttons="<?= $panelFlag('copy_buttons', false) ?>"
             data-keep-open="<?= $panelFlag('keep_open', false) ?>"<?= $panelAwaitsFiles ? ' data-awaits-files="1"' : ''; ?><?= $detailShellVisible ? '' : ' hidden'; ?>>
        <div class="card card--flush media-panel-frame" data-view="idle">

            <?php /* Idle panel: shown on first load when nothing is selected or open */ ?>
            <div id="library-stats-panel" class="media-panel-view media-panel-view--idle">
                <?php if ($inWorkFolder): ?>
                    <?php // The statistics cover libraries only, so a work folder view names the folder instead.?>
                    <?= EmptyState::open(plain: true) ?>
                        <i class="<?= Icon::FolderOpen->classes() ?> empty-state__icon" aria-hidden="true"></i>
                        <?= EmptyState::textOpen() ?>
                            <p class="empty-state__title">Work folder "<?= ViewEscape::name($workFolderName) ?>"</p>
                            <p class="empty-state__hint">Its files show only here and in the results of its tasks. <?= AppLink::html(SettingsDestination::Libraries, section: 'work-folders') ?> lists and removes it.</p>
                        <?= EmptyState::textClose() ?>
                    <?= EmptyState::close() ?>
                <?php else: ?>
                    <?php include __DIR__ . '/../partials/media-panel-idle.php'; ?>
                <?php endif; ?>
            </div>

            <?php /* Details panel: loaded via JS fetch on row click */ ?>
            <div id="media-detail-panel" class="media-panel-view media-panel-view--details" hidden></div>

            <?php
            /*
             * The selection band, shown while two or more files are selected, or a folder. It
             * keeps the detail band's frame, mode and sheet, and draws the placeholder under the
             * header shade, because it has no title of its own whose artwork it could show.
             * app/selection-band fills the count, the size and the panes from the selection
             * summary, and app/task-picker the pinned tasks.
             */
            ?>
            <div id="media-actions-panel" class="media-panel-view media-panel-view--selection" hidden>
                <section class="media-detail media-selection" data-detail-view="selection" aria-label="Selection">
                    <?php $selectionBackdrop = TitleBackdrop::placeholder()->stamped(AssetVersionStamp::fromServer())[0]; ?>
                    <div class="media-detail__clip" aria-hidden="true"><div class="media-detail__backdrop" style="background-image:url(<?= ViewEscape::escape($selectionBackdrop['url']) ?>);" data-backdrop="<?= ViewEscape::escape($selectionBackdrop['look']) ?>"></div><div class="media-detail__shade"></div></div>
                    <div class="media-detail__band">
                        <div class="media-detail__info media-selection__info">
                            <div class="media-selection__count">
                                <h2 class="media-detail__title" id="actions-selection-count"></h2>
                                <span class="media-selection__size" id="selection-size"></span>
                            </div>
                            <div class="media-selection__tasks">
                                <span class="media-selection__lead" id="selection-pinned-lead" data-tooltip="Pinned tasks" hidden><?= Icon::Pin->html() ?></span>
                                <span id="actions-pinned-tasks" class="media-selection__pinned"></span>
                                <button class="btn btn--sm" id="actions-run-task-btn" type="button">
                                    <?= Icon::RunTask->html() ?> Choose Task…
                                </button>
                                <?= InlineStatus::html('', attributes: ['id' => 'actions-status', 'role' => 'status', 'aria-live' => 'polite']) ?>
                            </div>
                        </div>
                        <div class="media-detail__side media-selection__side">
                            <button class="btn btn--sm media-selection__clear" type="button" data-action="media-table.clear-selection" data-tooltip="Clear the selection (Esc)">
                                <?= Icon::ClearSelection->html() ?> Clear Selection
                            </button>
                        </div>
                        <div class="tabs tabs--header media-detail__tabs" role="tablist" aria-label="Selection">
                            <button type="button" role="tab" class="tabs__tab" id="media-selection-tab-files" aria-selected="false"
                                    aria-controls="media-selection-pane-files" data-action="media-panel.tab" data-tab="selection-files">Files
                                <span class="tabs__count" id="selection-file-count"></span>
                            </button>
                            <button type="button" role="tab" class="tabs__tab" id="media-selection-tab-totals" aria-selected="false"
                                    aria-controls="media-selection-pane-totals" data-action="media-panel.tab" data-tab="selection-totals">Totals</button>
                        </div>
                    </div>
                    <div class="media-detail__sheet" hidden>
                        <div class="media-panel-tools media-panel-tools--hang">
                            <button type="button" class="btn btn--quiet btn--sm btn--icon" data-action="media-panel.close-sheet"
                                    data-tooltip="Close" aria-label="Close">
                                <i class="fa-solid fa-chevron-up" aria-hidden="true"></i>
                            </button>
                        </div>
                        <div class="media-detail__pane media-detail__pane--flush" id="media-selection-pane-files" role="tabpanel"
                             aria-labelledby="media-selection-tab-files" data-pane="selection-files" data-columns="1" hidden>
                            <div class="media-detail__lazy" data-pane-loader="selection" data-pane-view="files"></div>
                        </div>
                        <div class="media-detail__pane media-detail__pane--flush" id="media-selection-pane-totals" role="tabpanel"
                             aria-labelledby="media-selection-tab-totals" data-pane="selection-totals" hidden>
                            <div class="media-detail__lazy" data-pane-loader="selection" data-pane-view="totals"></div>
                        </div>
                    </div>
                </section>
            </div>

        </div>
        <?php include __DIR__ . '/../partials/media-table/media-panel-options-menu.php'; ?>
        <?php $columnsFamily = MediaComparisonTable::EPISODES; ?>
        <?php include __DIR__ . '/../partials/media-table/media-panel-columns-menu.php'; ?>
        <?php $columnsFamily = MediaComparisonTable::SELECTION; ?>
        <?php include __DIR__ . '/../partials/media-table/media-panel-columns-menu.php'; ?>
        <?php $columnsFamily = MediaFolderFilesTable::FAMILY; ?>
        <?php include __DIR__ . '/../partials/media-table/media-panel-columns-menu.php'; ?>
    </section>

<?php /*
    Title-tag editor modal, swapped in by the detail panel's 3-dot menu. It has
    to live OUTSIDE the panel shell: .media-panel-frame is a fixed-height band
    with overflow:hidden, so a dialog rendered inside it would be clipped rather
    than overlaying the page.
*/ ?>
    <div id="title-tag-dialog-mount"></div>
    <?php include __DIR__ . '/../partials/media-table/table-options-menu.php'; ?>
    <?php include __DIR__ . '/../partials/media-table/filter-options-menu.php'; ?>

<?php
// The create-tag dialog of the title tag editor, which folds a new tag into the open editor.
$csrfEsc = ViewEscape::escape(Cast::toString($csrfToken ?? ''));
include __DIR__ . '/../partials/tags/tag-modal.php';
?>


    <div class="card card--flush media-table-frame">
        <div class="path-nav-bar" id="path-nav-bar"<?= $inWorkFolder ? ' hidden' : '' ?>
             aria-label="Path navigation"
             data-library-paths="<?= $libraryPathsJson ?>"
             data-library-path-sources="<?= $libraryPathSourcesJson ?>">
            <?php /*
            Left cluster. Every control here acts on the current path: move through it
            (back/forward/up), re-read the table (refresh), or re-read it from disk (scan).
            Nothing conditional may join this cluster: it has a fixed width so the buttons
            never move under the pointer.
        */ ?>
            <div class="path-nav-controls">
                <button type="button" class="path-nav-btn path-nav-btn--history" id="path-nav-back"
                        data-tooltip="Back" aria-label="Navigate back" disabled>
                    <i class="<?= Icon::Back->classes() ?>" aria-hidden="true"></i>
                </button>
                <button type="button" class="path-nav-btn path-nav-btn--history" id="path-nav-forward"
                        data-tooltip="Forward" aria-label="Navigate forward" disabled>
                    <i class="<?= Icon::Forward->classes() ?>" aria-hidden="true"></i>
                </button>
                <?php /* data-tooltip rather than title: app/path-nav.js rewrites this on every
                     path change, to say what Up will actually do from where the reader is. */ ?>
                <button type="button" class="path-nav-btn" id="path-nav-up"
                        data-tooltip="Up one level" aria-label="Go up one folder level">
                    <i class="fa-solid fa-arrow-up" aria-hidden="true"></i>
                </button>
                <button type="button" class="path-nav-btn" id="path-nav-refresh"
                        data-tooltip="Refresh" aria-label="Refresh current view">
                    <i class="fa-solid fa-rotate-right" aria-hidden="true"></i>
                </button>
                <span class="path-nav-divider" aria-hidden="true"></span>
                <div class="path-nav-scan-combo" id="path-nav-scan-btn"
                     data-tooltip="Scan actions"></div>
            </div>

            <?php /*
            The scope field is the one place that answers "what is filtering this table":
            the path breadcrumb, every active filter chip, and the global reset. It is the
            only flexible region of the bar, so everything that comes and goes lives here
            and no appearing control can push the fixed clusters around.
        */ ?>
            <div class="path-nav-input-wrap" id="path-nav-input-wrap">
                <?php /*
                 Also the keyboard route into edit mode: in crumb mode the text input is
                 display:none, so without this button the path field is unreachable by Tab.
            */ ?>
                <button type="button" class="path-nav-input-icon" id="path-nav-edit-path"
                        data-tooltip="Edit path" aria-label="Edit path">
                    <i class="<?= Icon::FolderOpen->classes() ?>" aria-hidden="true"></i>
                </button>
                <?php /* Breadcrumb chips (shown when a path is active and not editing) */ ?>
                <div class="path-nav-crumbs" id="path-nav-crumbs" hidden
                     aria-label="Current path breadcrumb"
                     role="navigation"></div>
                <?php /* Plain text input (shown when editing or no path set) */ ?>
                <input type="text"
                       id="path-nav-input"
                       class="path-nav-input"
                       value="<?= $initialPath; ?>"
                       autocomplete="off"
                       spellcheck="false"
                       aria-label="Current path">
                <?php /* Shown while Folder view's folders are in the order of a column. */ ?>
                <div class="path-nav-folder-sort" id="folder-sort-chip" hidden>
                    <span class="path-nav-folder-sort__arrow" aria-hidden="true"></span>
                    <span class="path-nav-folder-sort__label"><span class="path-nav-folder-sort__by">Folders by </span><span class="path-nav-folder-sort__column"></span></span>
                    <button type="button" class="path-nav-folder-sort__clear" data-action="folder-sort.by-name"
                            data-tooltip="Sort folders by name">
                        <i class="<?= Icon::RemoveItem->classes() ?>" aria-hidden="true"></i>
                    </button>
                </div>
                <button type="button" class="path-nav-clear-all-btn" id="path-nav-clear-all"
                        data-tooltip="Clear all filters" aria-label="Clear all filters" hidden>
                    <i class="<?= Icon::RemoveItem->classes() ?>" aria-hidden="true"></i>
                    <span id="path-nav-clear-all-label">Clear Filters</span>
                </button>
                <button type="button" class="path-nav-options-btn" id="filter-options-btn"
                        aria-label="Filter options" data-tooltip="Filter options"
                        aria-haspopup="dialog" aria-expanded="false" aria-controls="filter-options-menu"
                        data-action="filter-options.toggle">
                    <i class="<?= Icon::Options->classes() ?>" aria-hidden="true"></i>
                </button>
            </div>
            <?php /* Subfolder dropdown (one panel for all chevrons, which path-nav.js pins) */ ?>
            <div id="path-nav-subfolder-panel" class="menu path-nav-dropdown path-nav-subfolder-panel" hidden
                 aria-label="Subfolders"></div>

            <?php /*
            Right cluster. Four list pickers that jump you somewhere else, at a fixed
            width, with nothing conditional in them. An appearing chip or reset button
            here used to slide all of them sideways by up to 510px. That is also why
            the tags button carries no label, count badge or tag name. A width that
            appears and disappears shoves its three neighbors sideways.
        */ ?>
            <?php /* Three of the four panels hold a header, a search box and rows, which is
                 a popup and not a list of options, so their buttons say
                 `aria-haspopup="true"`. Favorites is the one that declares a listbox,
                 and its rows carry the matching `role="option"`. */ ?>
            <div class="path-nav-actions">
                <div class="path-nav-dropdown-wrap" id="path-nav-recent-paths-wrap">
                    <button type="button" class="path-nav-btn path-nav-btn--icon" id="path-nav-recent-paths-btn"
                            data-tooltip="Recent paths" aria-label="Recent paths" aria-expanded="false"
                            aria-haspopup="true">
                        <i class="<?= Icon::FileHistory->classes() ?>" aria-hidden="true"></i>
                    </button>
                    <div id="path-nav-recent-paths-panel" class="popover popover--flush popover--end path-nav-dropdown path-nav-dropdown--recent"
                         aria-label="Recent paths" hidden></div>
                </div>
                <div class="path-nav-dropdown-wrap" id="path-nav-favorites-wrap">
                    <button type="button" class="path-nav-btn path-nav-btn--icon" id="path-nav-favorites-btn"
                            data-path-list-trigger="favorites" data-path-list-source="#path-nav-input"
                            data-favorite-paths="<?= ViewEscape::jsonAttribute($favoritePaths ?? []) ?>"
                            data-tooltip="Favorite paths" aria-label="Favorite paths" aria-expanded="false"
                            aria-haspopup="true">
                        <i class="<?= Icon::Favorite->classes() ?>" aria-hidden="true"></i>
                    </button>
                    <div id="path-nav-favorites-panel" class="popover popover--flush popover--end path-nav-dropdown path-nav-dropdown--narrow"
                         aria-label="Favorite paths" hidden></div>
                </div>
                <div class="path-nav-dropdown-wrap" id="path-nav-tags-wrap">
                    <button type="button" class="path-nav-btn path-nav-btn--icon" id="path-nav-tags-btn"
                            data-tooltip="Title tags" aria-label="Title tags" aria-expanded="false"
                            aria-haspopup="true">
                        <?= Icon::TitleTags->html(); ?>
                    </button>
                    <div id="path-nav-tags-panel" class="popover popover--flush popover--end path-nav-dropdown path-nav-dropdown--wide"
                         aria-label="Title tags" hidden></div>
                </div>
                <div class="path-nav-dropdown-wrap" id="path-nav-task-results-wrap">
                    <button type="button" class="path-nav-btn path-nav-btn--icon" id="path-nav-task-results-btn"
                            data-tooltip="Task results" aria-label="Task results" aria-expanded="false"
                            aria-haspopup="true">
                        <?= Icon::Tasks->html(); ?>
                    </button>
                    <div id="path-nav-task-results-panel" class="popover popover--flush popover--end path-nav-dropdown path-nav-dropdown--results"
                         aria-label="Task results" hidden></div>
                </div>
            </div>
        </div>

        <?php // The render flags live on the wrapper rather than the table, because it survives
        // every HTMX swap of the table below it, so CSS gated on them holds for a
        // fragment too, and the JS has one stable element to read.?>
        <section id="media-table-wrapper"
                 data-folder-row-style="<?= ViewEscape::escape($folderRowStyle); ?>"
                 data-tree-guide-lines="<?= $treeGuideLines ? '1' : '0'; ?>"
                 data-folder-values="<?= $folderValues ? '1' : '0'; ?>"
                 data-auto-expand-columns="<?= $autoExpandColumns ? '1' : '0'; ?>"
                 data-table-thin-scrollbars="<?= $tableThinScrollbars ? '1' : '0'; ?>"
                 data-grid-lines="<?= $tableGridLines ? '1' : '0'; ?>"
                 data-row-checkboxes="<?= $tableRowCheckboxes ? '1' : '0'; ?>"
                 data-natural-sort="<?= $naturalSort ? '1' : '0'; ?>"
                 data-check-file="<?= $checkFilesOnDisk ? '1' : '0'; ?>"
                 data-tree-double-click-navigate="<?= $treeDoubleClickNavigate ? '1' : '0'; ?>"
                 data-select-mode="0"
                 data-pinned-columns="<?= $tablePinnedColumns ? '1' : '0'; ?>">
            <?php if ($deferInitialTableFetch): ?>
                <div class="table-meta">
                    <div id="media-table-meta-status" class="media-table-meta-status">
                        <span class="media-table-meta-summary">Loading media rows using your saved view...</span>
                    </div>
                </div>
            <?php else: ?>
                <?php include __DIR__ . '/../partials/media-table.php'; ?>
            <?php endif; ?>
        </section>
    </div>

    <div id="media-table-overlay" class="media-table-overlay">
        <?= EmptyState::open(large: true, plain: true, extra: 'empty-state--page media-table-overlay-inner') ?>
            <?= EmptyState::busyTitle('Loading…') ?>
        <?= EmptyState::close() ?>
    </div>


<?php include __DIR__ . '/../partials/history-modal.php'; ?>

<?php include __DIR__ . '/../partials/task-picker-modal.php'; ?>


    <script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>">
        window.mediaUiBootstrap = {
            visibleColumnConfigs: <?= ViewEscape::jsonScript(array_values($visibleColumnConfigs)); ?>,
            columnSortKeys: <?= ViewEscape::jsonScript($columnSortKeys); ?>,
            builtInColumns: <?= ViewEscape::jsonScript(MediaColumnReferenceCatalog::builtInColumnPresets()); ?>,
            builtInColumnPresets: <?= ViewEscape::jsonScript(MediaTableMetadata::BUILT_IN_COLUMN_PRESETS); ?>,
            columnPresets: <?= ViewEscape::jsonScript(array_values($columnPresets)); ?>,
            showsTitles: <?= ViewEscape::jsonScript((bool) ($meta['shows_titles'] ?? false)); ?>,
            currentColumnPresetId: <?= ViewEscape::jsonScript((string) ($state['column_preset_id'] ?? '')); ?>,
            filterPresets: <?= ViewEscape::jsonScript(array_values($filterPresets)); ?>,
            currentFilterPresetId: <?= ViewEscape::jsonScript((string) ($state['filter_preset_id'] ?? '')); ?>,
            conditionLabels: <?= ViewEscape::jsonScript(array_values($conditionLabels)); ?>,
            filterLookupData: <?= ViewEscape::jsonScript($filterLookupData); ?>,
            stylePresets: <?= ViewEscape::jsonScript(array_values((array) ($stylePresets ?? []))); ?>,
            activeStylePresetIds: <?= ViewEscape::jsonScript(array_values((array) ($activeStylePresetIds ?? []))); ?>,
            deferInitialTableFetch: <?= $deferInitialTableFetch ? 'true' : 'false'; ?>,
            taskDefinitions: <?= ViewEscape::jsonScript(array_values($taskDefinitions)); ?>,
            pinnedTasks: <?= ViewEscape::jsonScript($pinnedTasks); ?>,
            pendingFileHighlight: <?= ViewEscape::jsonScript($pendingFileHighlight ?? null); ?>,
            titleGone: <?= $titleGone ? 'true' : 'false'; ?>,
            controlRegistry: <?= ViewEscape::jsonScript(MediaControlRegistry::descriptors()); ?>,
            controlGates: <?= ViewEscape::jsonScript($controlGates ?? []); ?>,
            // The view each library names, the person's own view, and whether the page shows a
            // library's view, which app/library-view applies on every library switch.
            libraryView: <?= ViewEscape::jsonScript($libraryView ?? null); ?>,
            // The saved default sort, applied when the user switches to a column preset that
            // sets no sort of its own.
            defaultSort: <?= ViewEscape::jsonScript($defaultSort ?? null); ?>,
            // The providers this install can reach, from App\Config\Registry\ProviderAvailability.
            // The list is stated rather than read off `columnBuilderGroups`, which is empty until
            // the catalog loads, so a menu built before then offers no Deep Scan & Update.
            enabledProviders: <?= ViewEscape::jsonScript(array_values($enabledProviderServices)); ?>,
        };
    </script>

<?php include __DIR__ . '/../partials/media-table/filter-builder-modal.php'; ?>

<?php include __DIR__ . '/../partials/media-table/style-builder-modal.php';
