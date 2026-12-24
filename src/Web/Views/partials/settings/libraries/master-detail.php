<?php
declare(strict_types=1);

/**
 * The master and detail of the Libraries settings page: the list of libraries on the left
 * and the chosen library's detail on the right, or a strip of chips above the detail when
 * there are three or fewer libraries. It is rendered on the page and returned as the swap
 * target of every library and path endpoint in LibraryController, so it depends on the
 * payload below and nothing else.
 *
 * All Libraries opens by default. It has a head and tiles of its own with the totals, and one
 * table holds every library's paths, a row group each. Picking a library shows its own head,
 * tiles and danger card, and its row group alone, so a column never moves between the two.
 * `app/settings-libraries` re-selects what was open before a swap. Every library's parts are
 * rendered and carry its `data-library-key`, and the ones that are closed are `hidden`.
 *
 * The click handler in `app/settings-libraries` binds behavior by reading `data-*` off
 * these hooks, which keep their names from the card layout the page had before the shell:
 *   - .library-detail[data-library-key]             the head of one library
 *   - [data-library-key] in the stack               a part of one library, which picking it shows
 *   - .library-detail-name[data-lib-id|name|desc]   opens the edit library modal
 *   - .add-path-btn                                 opens the add path modal
 *   - .lib-scan-combo[data-lib-combo]             the library's scan menu
 *   - #scan-libraries-menu[data-change-location]    the scan menu of All Libraries, from `app/media-table-scan`
 *   - .library-path-row[data-path-*]              one path, with .path-actions-combo
 *   - [data-library-action][data-lib-id]          a button that runs one menu action
 *   - .settings-master-item[data-library-key]     selects a library, and an empty key All Libraries
 *   - .library-detail-open[data-library-select]   selects a library from its group row in All Libraries
 *   - [data-paths-select-toggle]                  Select Multiple, which unhides each .library-col-select
 *   - [data-path-select], [data-library-paths-select], [data-paths-select-all]
 *                                                 a path's checkbox, a library's, and every path shown
 *   - [data-paths-bulk]                           the bulk bar a selection raises, with its Edit
 *
 * @var array<int, array{
 *     id?: int, config_key?: string, name?: string, description?: string,
 *     paths?: array<int, array{
 *         id?: int, path?: string, media_type?: string, title_depth?: int,
 *         connection_config_key?: string, inotify_enabled?: bool,
 *         media_servers?: list<string>, read_only?: bool, read_nfo?: bool,
 *         metadata_source?: string, episode_order?: string, provider_language?: string, certification_country?: string,
 *         use_original_title?: bool|null
 *     }>
 * }> $libraries
 * @var bool $inotify_supported Optional; whether this host can monitor filesystem changes.
 * @var string $inotify_unsupported_reason Why this host cannot monitor changes, or empty.
 * @var list<string> $enabled_provider_services The metadata sources with a usable connection.
 * @var array<string, array{title_count: int, file_count: int, folder_count: int, total_size_bytes: int, recently_added_30d: int, missing_mediainfo_count: int, computed_at: string, stale: bool}|null> $library_stats
 *      The cached statistics of each library by config key, or null when none was computed yet.
 * @var array<string, string> $connection_names Connection config key to display name.
 * @var array<string, string> $connection_types Connection config key to its lowercase type.
 * @var array<string, string> $unwritable_paths What the operating system said when the last write
 *      test of a library path failed, keyed on the normalized path. A path the app cannot open
 *      at all is not in it, because the callout above the list names that one.
 * @var array<string, string> $path_metadata What each path's metadata choices are, keyed on the
 *      normalized path.
 * @var array<string, array{state: string, directories: int, complete: bool}> $watch_scope What
 *      the watcher's last fill found about each library path, keyed on the normalized path,
 *      from {@see \App\Library\Watch\WatchScopeRecord}. A path with no entry was never counted.
 * @var bool $libraryReadOnly Template global. Library Access is read only.
 * @var \App\Core\Utils\ByteFormatter|null $byteFormatter Template global.
 * @var \App\Core\Utils\DateFormatter|null $dateFormatter Template global.
 */

use App\Config\Model\LibraryDefaultView;
use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\SettingsPath;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\LibraryTotals;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\MediaKindIcons;
use App\Web\Presenters\MediaServerTypes;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\ViewEscape;

$libraries = is_array($libraries ?? null) ? $libraries : [];
$libraryStats = is_array($library_stats ?? null) ? $library_stats : [];
$connectionNames = is_array($connection_names ?? null) ? $connection_names : [];
$connectionTypes = is_array($connection_types ?? null) ? $connection_types : [];
$unwritablePaths = is_array($unwritable_paths ?? null) ? $unwritable_paths : [];
$appReadOnly = (bool) ($libraryReadOnly ?? false);
$watchScope = is_array($watch_scope ?? null) ? $watch_scope : [];
$pathMetadataSummaries = is_array($path_metadata ?? null) ? $path_metadata : [];
$inotifyHostOk = (bool) ($inotify_supported ?? true);
$inotifyHostReason = rtrim(Cast::toString($inotify_unsupported_reason ?? ''), '.');
$monitoringTitle = $inotifyHostOk
        ? 'File changes under this path start a scan of the changed title folder.'
        : 'Filesystem monitoring is inactive on this server' . ($inotifyHostReason !== '' ? ': ' . $inotifyHostReason : '') . '.';
$byteFormatter = $byteFormatter ?? null;
$dateFormatter = $dateFormatter ?? null;

$fmtBytes = $byteFormatter !== null
        ? $byteFormatter->format(...)
        : static fn(int $bytes): string => number_format($bytes) . ' B';
$fmtRoundedBytes = $byteFormatter !== null
        ? $byteFormatter->formatRounded(...)
        : static fn(int $bytes): string => number_format($bytes) . ' B';
$fmtCount = static fn(int $n, string $one, string $many): string => CountFormatter::withNoun($n, $one, $many);
// Defines $showPath(), the user's chosen path form, for visible text and tooltips only.
// Every data-* path attribute below stays in server form.
require __DIR__ . '/../../_path-display.php';
/** @var callable(string): string $showPath */

/**
 * The mark beside a path: a lock when the path is set to read only, or a warning when the app
 * could not write there. Library Access covers every path, so its lock is in the top bar.
 */
$pathMark = static function (bool $readOnly, string $path) use ($unwritablePaths, $appReadOnly): string {
    if ($readOnly) {
        return ' <span class="library-path-mark" data-tooltip="Read only, so Tabularr creates, changes, moves, and deletes no file under this path.">'
            . Icon::LibraryReadOnly->html() . '<span class="sr-only">Read only</span></span>';
    }
    $detail = $unwritablePaths[PathNormalizer::normalize($path)] ?? null;
    if ($detail === null || $appReadOnly) {
        return '';
    }
    $undeletable = $detail === DirectoryWriteProbe::UNDELETABLE_DETAIL;
    $title = $undeletable
        ? 'Tabularr can add files here but not delete them. Tasks that replace, move, or delete files under this path will not run.'
        : 'Tabularr could not write here' . ($detail === '' ? '' : ': ' . $detail) . '. Tasks that change files under this path will not run.';

    return ' <span class="library-path-mark library-path-mark--warning" data-tooltip="' . ViewEscape::escape($title) . '">'
        . Icon::StatusWarning->html() . '<span class="sr-only">' . ($undeletable ? 'Cannot delete' : 'Cannot write') . '</span></span>';
};

/** Per-media-type presentation, keyed by the stored path type: the glyph and the name. */
$mediaMeta = [];
foreach ([...MediaKind::cases(), null] as $mediaKind) {
    $mediaMeta[$mediaKind->value ?? MediaKind::UNKNOWN_PATH_TYPE] = [
            'icon' => MediaKindIcons::library($mediaKind)->classes(),
            'label' => $mediaKind?->label() ?? MediaKind::UNKNOWN_PATH_LABEL,
    ];
}
$mixedType = 'mixed';
$mixedLabel = 'More than one media type';
$mediaMeta[$mixedType] = ['icon' => Icon::MixedLibraryType->classes(), 'label' => $mixedLabel];
$noPathType = 'none';
$mediaMeta[$noPathType] = ['icon' => Icon::UnknownType->classes(), 'label' => 'No paths yet'];
/**
 * The media type of a library: the one its paths share, mixed when they hold several known ones,
 * Other when one of them is, and none when the library has no path yet.
 */
$libraryMediaType = static function (array $paths) use ($mediaMeta, $mixedType, $noPathType): string {
    $types = [];
    foreach ($paths as $path) {
        $candidate = strtolower(trim(Cast::toString(is_array($path) ? ($path['media_type'] ?? 'unknown') : 'unknown')));
        $types[isset($mediaMeta[$candidate]) && $candidate !== $noPathType ? $candidate : MediaKind::UNKNOWN_PATH_TYPE] = true;
    }
    if ($types === []) {
        return $noPathType;
    }
    if (isset($types[MediaKind::UNKNOWN_PATH_TYPE])) {
        return MediaKind::UNKNOWN_PATH_TYPE;
    }

    return count($types) === 1 ? (string) array_key_first($types) : $mixedType;
};
/**
 * A media type as an icon tile: an accent tile for a known type or several, and a neutral one for
 * Other or for a library with no path yet.
 *
 * @param string $sizeClass The icon tile's size class, such as `icon-tile--xs`, or '' for the 40px tile.
 */
$mediaTile = static function (string $type, string $sizeClass) use ($mediaMeta): string {
    $type = isset($mediaMeta[$type]) ? $type : 'unknown';
    $meta = $mediaMeta[$type];
    $classes = 'icon-tile' . ($sizeClass !== '' ? ' ' . $sizeClass : '') . (in_array($type, ['unknown', 'none'], true) ? ' icon-tile--neutral' : '');

    return '<span class="' . ViewEscape::escape($classes) . '" data-media-type="' . ViewEscape::escape($type) . '" data-tooltip="' . ViewEscape::escape($meta['label']) . '" aria-hidden="true"><i class="' . ViewEscape::escape($meta['icon']) . '"></i></span>';
};
/** The logo of a metadata service as a small brand mark. */
$serviceMark = static fn(string $service): string => ServiceMark::html($service, 'sm');

/**
 * The action menu, identical at library and path level, where the delete label names the
 * scope and `$serverTypes` are the media server types its paths name. A Get Latest entry
 * appears only for a type the scope names, and Deep Scan & Update only when it names one,
 * because a server a path does not name never reads it. `separator => true` draws a rule
 * after that option.
 *
 * Purge and Delete sit together in the destructive group, Delete last, furthest from
 * where the pointer enters the menu. They read as near-twins otherwise, so the labels
 * and icons carry the difference: purge erases scanned data and keeps the
 * configuration, and delete removes the configuration itself.
 *
 * A label is plain text. The list is JSON for a `data-*` attribute and combobox.js
 * escapes each label once when it renders the option, so an entity written here reaches
 * the screen literally.
 *
 * A path offers the whole list, because a path row has a menu and nothing else. Its
 * reads of one source fold into a Get Latest Data submenu, and Deep Scan & Update, Re-read
 * Names, Re-read MediaInfo and Change Location into an Advanced submenu, so the menu stays
 * short. Purge and Delete stay at the top level, where a destructive action is seen before it
 * is chosen. Move to Library sits with the path's settings, and only while there is another
 * library to move the path to.
 *
 * A library splits the list over the places its detail already has: Edit is the head's
 * button, the scans and the Advanced submenu are the head's menu, and the destructive pair is
 * the card below. The reads of one source and Re-read MediaInfo belong to a path's menu alone.
 * Every menu and slice is cut from this one list.
 *
 * @return list<array<string, mixed>>
 */
$enabledProviderServices = is_array($enabled_provider_services ?? null)
        ? array_values(array_filter($enabled_provider_services, 'is_string'))
        : [];
/** @var array<string, string> $mediaServerActions each media server's Get Latest action => its type, in catalog order */
$mediaServerActions = [];
$mediaServerOptions = [];
$mediaServers = MediaServerTypes::forBrowser();
foreach ($mediaServers as $server) {
    $mediaServerActions['force-' . $server['type']] = $server['type'];
    $mediaServerOptions[] = ['value' => 'force-' . $server['type'], 'label' => $server['label']];
}
// The delete entry of each row's menu, by the row it deletes.
$deleteOptions = [
    'library' => ['value' => 'delete', 'label' => 'Delete Library', 'optClass' => 'menu-item--danger', 'icon' => Icon::DeleteItem->classes()],
    'path' => ['value' => 'delete', 'label' => 'Delete Path', 'optClass' => 'menu-item--danger', 'icon' => Icon::DeleteItem->classes()],
];
// Move to Library needs a library to move the path to.
$hasOtherLibrary = count($libraries) > 1;
$menuOptions = static function (array $deleteOption, array $serverTypes, bool $readsNfo = false) use ($enabledProviderServices, $mediaServerActions, $mediaServerOptions, $hasOtherLibrary): array {
    /** @var list<string> $serverTypes */
    $options = [
            ['value' => 'edit', 'label' => 'Edit', 'icon' => Icon::EditItem->classes()],
            ['value' => 'metadata-settings', 'label' => 'Metadata Settings', 'icon' => Icon::MetadataChoices->classes()],
            ['value' => 'title-folder-exceptions', 'label' => 'Title Folder Exceptions', 'icon' => Icon::FolderPath->classes()],
            ['value' => 'move-to-library', 'label' => 'Move to Library…', 'icon' => Icon::MoveToLibrary->classes(), 'separator' => true],
            ['value' => 'scan', 'label' => 'Scan', 'icon' => Icon::Rescan->classes()],
            ['value' => 'scan-and-update', 'label' => 'Scan & Update', 'icon' => Icon::ScanAndUpdate->classes()],
            ['value' => 'deep-scan-and-update', 'label' => 'Deep Scan & Update', 'icon' => Icon::DeepScanAndUpdate->classes()],
            ['value' => 'force-servarr', 'label' => 'Media Managers'],
            ...$mediaServerOptions,
            ['value' => 'force-nfo', 'label' => 'NFO Files', 'icon' => Icon::NfoFiles->classes()],
            ['value' => 'reread-names', 'label' => 'Re-read Names', 'icon' => Icon::RereadNames->classes()],
            ['value' => 'force-mediainfo', 'label' => 'Re-read MediaInfo', 'icon' => Icon::RereadMediaInfo->classes()],
            ['value' => 'change-location', 'label' => 'Change Location…', 'icon' => Icon::MediaLocation->classes()],
            ['value' => 'purge', 'label' => 'Purge Scanned Data', 'optClass' => 'menu-item--danger', 'icon' => 'fa-solid fa-eraser'],
            $deleteOption,
    ];
    $usableServerTypes = array_values(array_intersect(ConnectionRole::MediaServer->types(), $enabledProviderServices, $serverTypes));
    $options = array_values(array_filter(
            $options,
            static function (array $option) use ($enabledProviderServices, $usableServerTypes, $mediaServerActions, $readsNfo, $hasOtherLibrary): bool {
                $value = Cast::toString($option['value']);
                if ($value === 'move-to-library') {
                    return $hasOtherLibrary;
                }
                if ($value === 'force-nfo') {
                    return $readsNfo;
                }
                if ($value === 'force-servarr') {
                    return in_array('servarr', $enabledProviderServices, true);
                }
                if (isset($mediaServerActions[$value])) {
                    return in_array($mediaServerActions[$value], $usableServerTypes, true);
                }

                return true;
            },
    ));

    return $options;
};
$dangerActions = ['purge', 'delete'];
/** The options of one slice of a library's actions, with no rule after the last of them. */
$slice = static function (array $libraryActions, array $actions): array {
    /** @var list<array<string, mixed>> $libraryActions */
    $options = array_values(array_filter(
            $libraryActions,
            static fn(array $option): bool => in_array(Cast::toString($option['value'] ?? ''), $actions, true),
    ));
    if ($options !== []) {
        unset($options[array_key_last($options)]['separator']);
    }

    return $options;
};
/**
 * The media server types a library path names, read through each named connection's type.
 *
 * @param array<string, mixed> $path
 * @return list<string>
 */
$pathServerTypes = static function (array $path) use ($connectionTypes): array {
    $types = [];
    foreach ((array) ($path['media_servers'] ?? []) as $key) {
        $type = Cast::toString($connectionTypes[trim(Cast::toString($key))] ?? '');
        if ($type !== '') {
            $types[$type] = true;
        }
    }

    return array_keys($types);
};
$latestDataActions = ['force-servarr', ...array_keys($mediaServerActions), 'force-nfo'];
$advancedActions = ['deep-scan-and-update', 'reread-names', 'force-mediainfo', 'change-location'];
/** A library's own Advanced submenu. Re-read MediaInfo is a path's alone. */
$libraryAdvancedActions = array_values(array_diff($advancedActions, ['force-mediainfo']));
/**
 * A menu cut from the actions, one rule after each group of `$groups`. The value
 * `get-latest` stands for the reads of one source and `advanced` for the rare repairs,
 * each a submenu of what the list offers, left out when it offers none of them.
 *
 * @return list<array<string, mixed>>
 */
$nestedMenu = static function (array $libraryActions, array $groups, array $advanced) use ($latestDataActions): array {
    /** @var list<string> $advanced */
    /** @var list<array<string, mixed>> $libraryActions */
    /** @var list<list<string>> $groups */
    /** @var array<string, array<string, mixed>> $byValue */
    $byValue = [];
    foreach ($libraryActions as $option) {
        unset($option['separator']);
        $byValue[Cast::toString($option['value'] ?? '')] = $option;
    }
    /** @return array<string, mixed>|null */
    $submenu = static function (string $value, string $label, string $icon, array $values) use ($byValue): ?array {
        /** @var list<string> $values */
        $children = [];
        foreach ($values as $childValue) {
            if (isset($byValue[$childValue])) {
                $children[] = $byValue[$childValue];
            }
        }

        return $children === [] ? null : ['value' => $value, 'label' => $label, 'icon' => $icon, 'children' => $children];
    };
    /** @var list<array<string, mixed>> $menu */
    $menu = [];
    foreach ($groups as $group) {
        /** @var list<array<string, mixed>> $groupOptions */
        $groupOptions = [];
        foreach ($group as $value) {
            $option = match ($value) {
                'get-latest' => $submenu($value, 'Get Latest Data', Icon::GetLatestData->classes(), $latestDataActions),
                'advanced' => $submenu($value, 'Advanced', Icon::AdvancedActions->classes(), $advanced),
                default => $byValue[$value] ?? null,
            };
            if ($option !== null) {
                $groupOptions[] = $option;
            }
        }
        if ($groupOptions !== []) {
            $groupOptions[array_key_last($groupOptions)]['separator'] = true;
            array_push($menu, ...$groupOptions);
        }
    }
    if ($menu !== []) {
        unset($menu[array_key_last($menu)]['separator']);
    }

    return $menu;
};

$totals = LibraryTotals::of(array_values(array_map(
        static fn(array $library): array => [
                'name' => Cast::toString($library['name'] ?? '') !== '' ? Cast::toString($library['name'] ?? '') : 'Untitled library',
                'stats' => $libraryStats[Cast::toString($library['config_key'] ?? '')] ?? null,
        ],
        $libraries,
)));
$strip = count($libraries) <= 3;

// What the one table's columns are sized from: the longest manager name, the most servers of a
// path and the widest Watch chip. They are the same whichever library is open, so no column moves.
$allPathCount = 0;
$longestManager = 0;
$mostServers = 1;
$anyWatched = false;
$anyWatchLimited = false;
foreach ($libraries as $library) {
    foreach (is_array($library['paths'] ?? null) ? $library['paths'] : [] as $path) {
        $allPathCount++;
        $managerKey = Cast::toString($path['connection_config_key'] ?? '');
        $longestManager = max($longestManager, mb_strlen(Cast::toString($connectionNames[$managerKey] ?? $managerKey)));
        $mostServers = max($mostServers, count((array) ($path['media_servers'] ?? [])));
        if ((bool) ($path['inotify_enabled'] ?? false)) {
            $anyWatched = true;
            $anyWatchLimited = $anyWatchLimited || ($watchScope[PathNormalizer::normalize(Cast::toString($path['path'] ?? ''))]['state'] ?? '') === 'limit';
        }
    }
}
$columnStyle = '--library-manager-chars: ' . min(17, max(8, $longestManager)) . '; --library-server-marks: ' . $mostServers
        . '; --library-watch-width: ' . match (true) {
            $anyWatchLimited => '138px',
            !$inotifyHostOk => '104px',
            default => '84px',
        };
/** The six stat tiles of a library, or of all of them. */
$statTiles = static function (int $titles, int $files, int $folders, int $bytes, int $recentFiles, int $missingMediaInfo) use ($fmtRoundedBytes): string {
    $html = '<div class="settings-stat-tiles">';
    foreach ([
            'Titles' => CountFormatter::format($titles),
            'Files' => CountFormatter::format($files),
            'Folders' => CountFormatter::format($folders),
            'Size' => $fmtRoundedBytes($bytes),
            'Last 30 days' => CountFormatter::format($recentFiles),
            'No MediaInfo' => CountFormatter::format($missingMediaInfo),
    ] as $label => $value) {
        $warning = $label === 'No MediaInfo' && $missingMediaInfo > 0;
        $html .= '<div class="stat-tile' . ($warning ? ' stat-tile--warning' : '') . '">'
            . '<div class="stat-tile__value" data-visual-nondeterministic="text">' . ViewEscape::escape($value) . '</div>'
            . '<div class="stat-tile__label">' . ViewEscape::escape($label) . '</div></div>';
    }

    return $html . '</div>';
};
/** When statistics were computed, in the reader's date format. */
$when = static fn(string $computedAt): string => $dateFormatter !== null ? $dateFormatter->event($computedAt) : $computedAt;
$allTile = static fn(string $sizeClass): string => '<span class="icon-tile' . ($sizeClass !== '' ? ' ' . ViewEscape::escape($sizeClass) : '') . '" aria-hidden="true"><i class="' . Icon::AllLibraries->classes() . '"></i></span>';
?>
<?php if (empty($libraries)): ?>
    <?= EmptyState::open() ?>
        <i class="<?= Icon::NoLibraries->classes() ?> empty-state__icon" aria-hidden="true"></i>
        <?= EmptyState::textOpen() ?>
            <p class="empty-state__title">No libraries yet</p>
            <p class="empty-state__hint">Create a library to group the paths you want scanned.</p>
        <?= EmptyState::textClose() ?>
        <button id="add-library-btn" data-setting-key="libraries.add" type="button" class="btn btn--primary"><i
                    class="<?= Icon::AddItem->classes() ?>"
                    aria-hidden="true"></i> Add Library
        </button>
    <?= EmptyState::close() ?>
<?php else: ?>
    <?php
    // Which of these paths this machine cannot open right now, loaded after this list
    // has painted rather than during the render.
    //
    // The detail that matters is `hx-trigger="load"`, not the endpoint. Probing an
    // unreachable share costs a network timeout, about 30 s for a UNC whose host is not
    // answering, and asking inline would make a sleeping NAS look like a settings page
    // that hangs. The list is patched in place after a save, which keeps this callout as it
    // was, and it asks again on `libraries-changed`, which every save of the list raises,
    // so the answer refreshes after every save. `app/settings-libraries` marks the
    // libraries it names with the warning dot in the master list.
    //
    // hx-target is pinned to `this`, because htmx inherits it from ancestors and the
    // surrounding page targets #library-list, so an unpinned request would replace the
    // entire list with this fragment.
    ?>
    <div id="library-reachability" class="library-reachability" data-script-filled data-live-morph
         hx-post="/settings/libraries/reachability"
         hx-trigger="load, libraries-changed from:body"
         hx-target="this"
         hx-swap="innerHTML"></div>
    <div class="settings-master-detail<?= $strip ? ' settings-master-detail--strip' : '' ?>">
        <div class="<?= $strip ? 'settings-master settings-master--strip' : 'card card--sm settings-master' ?>" role="tablist"
             aria-label="Libraries">
            <div class="settings-master-head">
                <?php if (!$strip): ?>
                    <?= SearchField::open(small: true, fill: true) ?>
                        <input type="search" class="search-field-input" placeholder="Filter…" aria-label="Filter libraries" autocomplete="off"
                               data-library-filter>
                    <?= SearchField::close() ?>
                <?php endif; ?>
                <button id="add-library-btn" data-setting-key="libraries.add" type="button" class="btn btn--sm btn--ghost" data-tooltip="Add a library">
                    <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i> Add Library
                </button>
            </div>
            <button type="button" id="library-tab-all"
                    class="section-nav-item section-nav-item--strip-compact<?= $strip ? ' section-nav-item--strip' : '' ?> settings-master-item is-active"
                    role="tab" aria-selected="true" data-library-key="" data-library-name="">
                <?= $allTile('icon-tile--xs') ?>
                <span class="settings-master-item-text">
                    <span class="settings-master-item-name">All Libraries</span>
                    <?php if (!$strip): ?>
                        <span class="settings-master-item-caption" data-visual-nondeterministic="text"><span class="parts parts--cut"><?= LineParts::html([
                                $fmtCount($allPathCount, 'path', 'paths'),
                                ...($totals->measured > 0 ? [$fmtCount($totals->files, 'file', 'files'), $fmtBytes($totals->bytes)] : []),
                            ]) ?></span></span>
                    <?php endif; ?>
                </span>
            </button>
            <?php foreach ($libraries as $libraryIndex => $library):
                $configKey = Cast::toString($library['config_key'] ?? (string) ($library['id'] ?? ''));
                $name = Cast::toString($library['name'] ?? '');
                $paths = is_array($library['paths'] ?? null) ? $library['paths'] : [];
                $stats = $libraryStats[$configKey] ?? null;
                $caption = [$fmtCount(count($paths), 'path', 'paths')];
                if (is_array($stats)) {
                    $caption[] = $fmtCount((int) ($stats['file_count'] ?? 0), 'file', 'files');
                    $caption[] = $fmtBytes((int) ($stats['total_size_bytes'] ?? 0));
                }
                ?>
                <button type="button" id="library-tab-<?= ViewEscape::escape($configKey) ?>"
                        class="section-nav-item section-nav-item--strip-compact<?= $strip ? ' section-nav-item--strip' : '' ?> settings-master-item"
                        role="tab"
                        aria-selected="false"
                        data-library-key="<?= ViewEscape::escape($configKey) ?>" data-library-name="<?= ViewEscape::escape($name) ?>">
                    <?= $mediaTile($libraryMediaType($paths), 'icon-tile--xs') ?>
                    <span class="settings-master-item-text">
                        <span class="settings-master-item-name"><?= $name !== '' ? ViewEscape::name($name) : '<em>Untitled library</em>' ?><?= StateDot::html(StateDotTone::Warning, 'A path of this library cannot be opened right now', ['hidden' => true], 'settings-master-dot') ?></span>
                        <?php if (!$strip): ?>
                            <span class="settings-master-item-caption"
                                  data-visual-nondeterministic="text"><span class="parts parts--cut"><?= LineParts::html($caption) ?></span></span>
                        <?php endif; ?>
                    </span>
                </button>
            <?php endforeach; ?>
        </div>

        <div class="library-detail-stack library-detail-stack--all settings-detail" role="tabpanel" style="<?= ViewEscape::escape($columnStyle) ?>">
        <div class="library-detail-all-only">
            <header class="settings-detail-head">
                <?= $allTile('') ?>
                <div class="settings-detail-title">
                    <h2>All Libraries</h2>
                    <?php $unmeasuredNote = $totals->unmeasuredNote(); ?>
                    <p class="settings-detail-caption"<?= $unmeasuredNote === '' ? '' : ' data-tooltip="' . ViewEscape::escape($unmeasuredNote) . '"' ?>
                       data-visual-nondeterministic="text"><span class="parts"><?= LineParts::html([
                           $fmtCount(count($libraries), 'library', 'libraries'),
                           $fmtCount($allPathCount, 'path', 'paths'),
                           $totals->age($when),
                       ]) ?></span></p>
                </div>
                <div class="settings-detail-actions">
                    <div class="toolbar-scan-split toolbar-scan-split--sm">
                        <span id="scan-libraries-btn-wrap" hx-get="/partials/scan-button?size=sm"
                              hx-trigger="load, scan-state-changed from:body, refresh-scan-button from:body, live-updates-opened from:body, run-start-time-came"
                              hx-target="this" hx-swap="innerHTML">
                            <?php $scanActive = false; $scanCount = 0; $scanQueuedCount = 0; $scanPresetState = []; $scanSmall = true; include __DIR__ . '/../../scan-button.php'; ?>
                        </span>
                        <div class="toolbar-scan-menu" id="scan-libraries-menu" data-script-filled data-change-location data-tooltip="More actions for all libraries"></div>
                    </div>
                </div>
            </header>
            <?php if ($totals->measured > 0): ?>
                <?= $statTiles(
                    $totals->titles,
                    $totals->files,
                    $totals->folders,
                    $totals->bytes,
                    $totals->recentFiles,
                    $totals->missingMediaInfo,
                ) ?>
            <?php endif; ?>
        </div>
        <?php foreach ($libraries as $library):
            $dbId = Cast::toInt($library['id'] ?? 0);
            $libraryName = Cast::toString($library['name'] ?? '');
            $configKey = Cast::toString($library['config_key'] ?? (string) ($library['id'] ?? ''));
            $description = Cast::toString($library['description'] ?? '');
            $paths = is_array($library['paths'] ?? null) ? $library['paths'] : [];
            $stats = $libraryStats[$configKey] ?? null;
            $libraryType = $libraryMediaType($paths);
            // A library offers Deep Scan & Update when any of its paths names a media server.
            $libraryServerTypes = [];
            foreach ($paths as $path) {
                foreach ($pathServerTypes(is_array($path) ? $path : []) as $type) {
                    $libraryServerTypes[$type] = true;
                }
            }
            $libraryActions = $menuOptions($deleteOptions['library'], array_keys($libraryServerTypes));

            // The head caption: the managers this library's paths are bound to, the path
            // count and when the statistics were computed.
            $managers = [];
            foreach ($paths as $path) {
                $key = Cast::toString($path['connection_config_key'] ?? '');
                if ($key !== '') {
                    $managers[$key] = Cast::toString($connectionNames[$key] ?? $key);
                }
            }
            $captionParts = array_values(array_unique($managers));
            $captionParts[] = $fmtCount(count($paths), 'path', 'paths');
            if (is_array($stats)) {
                $captionParts[] = 'statistics ' . $when(Cast::toString($stats['computed_at'] ?? '')) . (!empty($stats['stale']) ? ' (stale)' : '');
            } else {
                $captionParts[] = 'no statistics yet';
            }
            // The library's Change Location opens on the deepest folder its paths share.
            $libraryLocation = MediaLocationMove::sharedFolder(array_values(array_filter(
                    array_map(static fn(mixed $path): string => is_array($path) ? Cast::toString($path['path'] ?? '') : '', $paths),
                    static fn(string $path): bool => $path !== '',
            )));
            ?>
            <article id="library-detail-<?= ViewEscape::escape($configKey) ?>" class="library-detail library-detail-single"
                     data-library-key="<?= ViewEscape::escape($configKey) ?>"
                     data-library-location="<?= ViewEscape::escape($libraryLocation) ?>"
                     data-library-name="<?= ViewEscape::escape($libraryName) ?>">
                <header class="settings-detail-head">
                    <?= $mediaTile($libraryType, '') ?>
                    <div class="settings-detail-title">
                        <h2><span class="library-detail-name"
                                  data-lib-id="<?= ViewEscape::escape($configKey) ?>"
                                  data-lib-name="<?= ViewEscape::escape($libraryName) ?>"
                                  data-lib-desc="<?= ViewEscape::escape($description) ?>"
                                  data-lib-default-view="<?= ViewEscape::escape(LibraryDefaultView::fromConfig($library['default_view'] ?? null)->value) ?>"
                                  data-tooltip="Edit library"><?= $libraryName !== '' ? ViewEscape::name($libraryName) : '<em>Untitled library</em>' ?></span>
                        </h2>
                        <p class="settings-detail-caption"
                           data-visual-nondeterministic="text"><span class="parts"><?= LineParts::html([...$captionParts, $description]) ?></span></p>
                    </div>
                    <div class="settings-detail-actions">
                        <button type="button" class="btn btn--sm" data-library-edit
                                data-tooltip="Edit this library's name, ID, and description">
                            <i class="<?= Icon::EditItem->classes() ?>" aria-hidden="true"></i> Edit
                        </button>
                        <button class="btn btn--sm add-path-btn"
                                type="button" data-tooltip="Add a path to this library">
                            <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i> Add Path
                        </button>
                        <?php if ($dbId > 0): ?>
                            <span class="toolbar-scan-split toolbar-scan-split--sm">
                                <span>
                                    <button class="btn btn--sm btn--primary scan-library-btn" type="button"
                                            data-tooltip="Scan this library for new and changed files"
                                            hx-post="/ui/libraries/scan-library"
                                            hx-vals="<?= ViewEscape::jsonAttribute(['library_id' => (string) $dbId, 'scan_gates' => 'scan']) ?>" hx-target="this"
                                            hx-swap="none">
                                        <i class="<?= Icon::Rescan->classes() ?>" aria-hidden="true"></i> Scan
                                    </button>
                                </span>
                                <div id="lib-dropdown-<?= $dbId ?>" class="lib-scan-combo toolbar-scan-menu" data-script-filled
                                     data-menu-name="<?= ViewEscape::escape($libraryName) ?>"
                                     data-lib-id="<?= $dbId ?>"
                                     data-tooltip="More actions for this library"
                                     data-lib-combo="<?= ViewEscape::jsonAttribute([
                                             'icon' => 'fa-solid fa-chevron-down',
                                             'placeholder' => '',
                                             'closeOnSelect' => true,
                                             'checkmark' => false,
                                             'options' => $nestedMenu($libraryActions, [['scan', 'scan-and-update', 'advanced']], $libraryAdvancedActions),
                                     ]) ?>"></div>
                            </span>
                        <?php endif; ?>
                    </div>
                </header>

                <?php if (is_array($stats)): ?>
                    <?= $statTiles(
                        (int) ($stats['title_count'] ?? 0),
                        (int) ($stats['file_count'] ?? 0),
                        (int) ($stats['folder_count'] ?? 0),
                        (int) ($stats['total_size_bytes'] ?? 0),
                        (int) ($stats['recently_added_30d'] ?? 0),
                        (int) ($stats['missing_mediainfo_count'] ?? 0),
                    ) ?>
                <?php endif; ?>

            </article>
        <?php endforeach; ?>
        <?php // The id makes the card the paths' container, so when a move or a delete takes a
        // library's last path, the focus stays in this card rather than going to the top of the list.?>
        <div id="library-paths-card" class="card card--flush library-paths">
            <?php
            // Select Multiple shows a checkbox before each path, so several paths open in one dialog.
            $selectToggle = '<button type="button" class="btn btn--sm btn--ghost" data-paths-select-toggle aria-pressed="false"'
                . ' data-tooltip="Show a checkbox beside each path, to change the settings of several paths at once">'
                . '<i class="' . Icon::BulkSelect->classes() . '" aria-hidden="true"></i> Select Multiple</button>';
            ?>
            <?php // The head leads with Select Multiple. One library's head ends with its Add Path, where All Libraries has one in each group row.?>
            <div class="card__head library-detail-all-only library-paths-head">
                <?= $selectToggle ?>
            </div>
            <?php foreach ($libraries as $library): ?>
                <div class="card__head library-detail-single library-paths-head"
                     id="library-paths-head-<?= ViewEscape::escape(Cast::toString($library['config_key'] ?? (string) ($library['id'] ?? ''))) ?>"
                     data-library-key="<?= ViewEscape::escape(Cast::toString($library['config_key'] ?? (string) ($library['id'] ?? ''))) ?>">
                    <?= $selectToggle ?>
                    <button class="btn btn--sm btn--ghost add-path-btn" type="button">
                        <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i> Add Path
                    </button>
                </div>
            <?php endforeach; ?>
            <?php
            // Type is the tile without its name, and Watch is drawn only once a path of any library
            // has monitoring on, because the path is what a reader comes to this table for.
            $columnCount = $anyWatched ? 8 : 7;
            ?>
            <table class="data-table data-table--lg data-table--one-line data-table--inset data-table--grouped library-paths-table">
                <thead>
                <tr>
                    <th class="data-table__select library-col-select" hidden><input type="checkbox" data-paths-select-all aria-label="Select every path shown"></th>
                    <th class="library-col-path">Path</th>
                    <th class="data-table__fit settings-col-standard data-table__icon library-col-type">
                        Type
                    </th>
                    <th class="data-table__num settings-col-standard settings-col-depth library-col-depth">
                        Depth
                    </th>
                    <?php if ($anyWatched): ?>
                        <th class="data-table__fit library-col-watch">Watch</th>
                    <?php endif; ?>
                    <th class="data-table__fit data-table__center library-col-servers">Servers</th>
                    <th class="data-table__fit library-col-manager">Manager</th>
                    <th class="data-table__actions library-col-actions"></th>
                </tr>
                </thead>
                <?php foreach ($libraries as $libraryIndex => $library):
                    $dbId = Cast::toInt($library['id'] ?? 0);
                    $libraryName = Cast::toString($library['name'] ?? '');
                    $configKey = Cast::toString($library['config_key'] ?? (string) ($library['id'] ?? ''));
                    $paths = is_array($library['paths'] ?? null) ? $library['paths'] : [];
                    ?>
                    <tbody id="library-paths-<?= ViewEscape::escape($configKey) ?>" data-library-key="<?= ViewEscape::escape($configKey) ?>" data-library-name="<?= ViewEscape::name($libraryName) ?>">
                    <tr class="data-table__group library-group library-detail-all-only">
                        <th scope="rowgroup" colspan="<?= $columnCount ?>">
                            <div class="library-group-head">
                                <span class="library-col-select" hidden><input type="checkbox" data-library-paths-select
                                       aria-label="Select every path of <?= ViewEscape::escape($libraryName !== '' ? $libraryName : 'Untitled library') ?>"<?= $paths === [] ? ' disabled' : '' ?>></span>
                                <button type="button" class="library-detail-open"
                                        data-library-select="<?= ViewEscape::escape($configKey) ?>"
                                        data-tooltip="Show this library's detail">
                                    <?= $mediaTile($libraryMediaType($paths), 'icon-tile--xs') ?>
                                    <span><?= $libraryName !== '' ? ViewEscape::name($libraryName) : '<em>Untitled library</em>' ?></span>
                                </button>
                                <button class="btn btn--sm btn--ghost add-path-btn" type="button">
                                    <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i> Add Path
                                </button>
                            </div>
                        </th>
                    </tr>
                    <?php if ($paths === []): ?>
                        <tr>
                            <td class="data-table__select library-col-select" hidden></td>
                            <td class="data-table__muted data-table__wrap library-col-path">No path yet. Add one, and the next scan finds this
                                library's files.</td>
                            <td class="settings-col-standard library-col-type"></td>
                            <td class="settings-col-standard settings-col-depth library-col-depth"></td>
                            <?php if ($anyWatched): ?>
                                <td class="library-col-watch"></td>
                            <?php endif; ?>
                            <td class="library-col-servers"></td>
                            <td class="library-col-manager"></td>
                            <td class="library-col-actions"></td>
                        </tr>
                    <?php endif; ?>
                    <?php foreach ($paths as $pathIndex => $path):
                        $pathRaw = Cast::toString($path['path'] ?? '');
                        // data-path-path carries the server path, which the edit form posts
                        // back, and the visible cell below follows the display setting.
                        $pathValue = ViewEscape::escape($pathRaw);
                        $mediaRaw = strtolower(trim(Cast::toString($path['media_type'] ?? 'unknown')));
                        $mediaKey = isset($mediaMeta[$mediaRaw]) ? $mediaRaw : 'unknown';
                        $media = $mediaMeta[$mediaKey];
                        $connRaw = Cast::toString($path['connection_config_key'] ?? '');
                        $connId = ViewEscape::escape($connRaw);
                        $connType = strtolower(explode('_', $connRaw, 2)[0]);
                        $connName = Cast::toString($connectionNames[$connRaw] ?? $connRaw);
                        $titleDepth = Cast::toInt($path['title_depth'] ?? 1);
                        $inotify = (bool) ($path['inotify_enabled'] ?? false);
                        // Config-only, like the flag above, and carried on the row
                        // because the edit dialog is filled from this dataset.
                        $pathReadOnly = (bool) ($path['read_only'] ?? false);
                        $pathReadNfo = (bool) ($path['read_nfo'] ?? false);
                        $pathMetadata = [];
                        foreach (['metadata_source', 'episode_order', 'provider_language', 'certification_country'] as $metadataKey) {
                            $pathMetadata[$metadataKey] = Cast::toString($path[$metadataKey] ?? '');
                        }
                        $pathMetadata['use_original_title'] = isset($path['use_original_title']) ? ($path['use_original_title'] ? 'yes' : 'no') : '';
                        $pathMetadata['read_nfo'] = $pathReadNfo ? '1' : '';
                        $readsNfo = $pathReadNfo && MediaKind::fromPathType(Cast::toString($mediaKey)) !== null;
                        // Config-only too, as the JSON list the dialog posts back.
                        $titleFolderExceptions = is_array($path['title_folder_exceptions'] ?? null) ? array_values($path['title_folder_exceptions']) : [];
                        // The config keys of the media servers that serve this path. An
                        // empty list is None.
                        $mediaServerKeys = [];
                        foreach ((array) ($path['media_servers'] ?? []) as $mediaServerKey) {
                            $mediaServerKey = trim(Cast::toString($mediaServerKey));
                            if ($mediaServerKey !== '') {
                                $mediaServerKeys[] = $mediaServerKey;
                            }
                        }
                        $pathComboId = 'path-dropdown-' . (int) $libraryIndex . '-' . (int) $pathIndex;
                        // The row's id follows the stored path, so a patch of the list after a save
                        // keeps each row's node and the focus and the checkbox in it.
                        $pathRowId = 'library-path-' . (Cast::toString($path['id'] ?? '') !== '' ? Cast::toString($path['id'] ?? '') : $libraryIndex . '-' . $pathIndex);
                        // The watcher's last count of this path, which the dialog shows
                        // under Monitor for Changes. It is empty when nothing counted it.
                        $watchMeasure = $watchScope[PathNormalizer::normalize($pathRaw)] ?? null;
                        $watchFolders = $watchMeasure === null ? '' : (($watchMeasure['complete'] ? '' : 'at least ')
                            . CountFormatter::withNoun((int) $watchMeasure['directories'], 'folder', 'folders'));
                        $watchLimited = $inotify && ($watchMeasure['state'] ?? '') === 'limit';
                        ?>
                        <tr id="<?= ViewEscape::escape($pathRowId) ?>" class="library-path-row" data-media-type="<?= ViewEscape::escape($mediaKey) ?>"
                            data-path-library-index="<?= (int) $libraryIndex ?>"
                            data-path-library-key="<?= ViewEscape::escape($configKey) ?>"
                            data-path-index="<?= (int) $pathIndex ?>"
                            data-path-path="<?= $pathValue ?>"
                            data-path-media-type="<?= ViewEscape::escape($mediaKey) ?>"
                            data-path-connection-id="<?= $connId ?>"
                            data-path-title-depth="<?= $titleDepth ?>"
                            data-path-media-servers="<?= ViewEscape::escape(implode(',', $mediaServerKeys)) ?>"
                            data-path-inotify-enabled="<?= $inotify ? '1' : '0' ?>"
                            data-path-read-only="<?= $pathReadOnly ? '1' : '0' ?>"
                            data-path-metadata="<?= ViewEscape::jsonAttribute($pathMetadata) ?>"
                            data-path-metadata-summary="<?= ViewEscape::escape(Cast::toString($pathMetadataSummaries[PathNormalizer::normalize($pathRaw)] ?? 'Follows the defaults')) ?>"
                            data-path-watch-folders="<?= ViewEscape::escape($watchFolders) ?>"
                            data-path-title-folder-exceptions="<?= ViewEscape::jsonAttribute($titleFolderExceptions) ?>">
                            <?php
                            // The cell wraps, and each separator carries a <wbr> so a path
                            // too long for the column breaks after a folder rather than
                            // through a name. <wbr> adds nothing to the text a reader
                            // copies.
                            $shownPath = ViewEscape::escape($showPath($pathRaw));
                            /**
                             * @var string $pathHtml The display path, escaped by the line
                             *      above and then given a break opportunity after each
                             *      separator. The escaping runs first, so the only tags in
                             *      it are the ones this line puts there.
                             */
                            $pathHtml = (string) preg_replace('~[/\\\\]~', '$0<wbr>', $shownPath);
                            ?>
                            <td class="data-table__select library-col-select" hidden><input type="checkbox" data-path-select aria-label="Select <?= $shownPath ?>"></td>
                            <td class="data-table__fill data-table__wrap data-table__mono library-path-cell library-col-path"
                                data-tooltip="<?= $shownPath ?>" data-visual-nondeterministic="text">
                                <span class="library-path-text"><?= $pathHtml ?><?= $pathMark($pathReadOnly, $pathRaw) ?></span></td>
                            <td class="data-table__fit settings-col-standard data-table__icon library-col-type">
                                <span class="library-path-type"><?= $mediaTile($mediaKey, 'icon-tile--xs') ?><span
                                            class="sr-only"><?= ViewEscape::escape($media['label']) ?></span></span>
                            </td>
                            <td class="data-table__num settings-col-standard settings-col-depth library-col-depth"
                                data-tooltip="Title folders are <?= ViewEscape::escape(CountFormatter::withNoun($titleDepth, 'level', 'levels')) ?> below this path"><?= $titleDepth ?></td>
                            <?php if ($anyWatched): ?>
                                <td class="data-table__fit library-col-watch"><span class="library-path-watch">
                                    <?php if ($watchLimited): ?>
                                        <?= Badge::html('Limit reached', BadgeTone::Danger, attributes: [
                                            'data-tooltip' => 'Monitoring this path would pass the inotify watch limit, so its changes wait for the next scan. ' . SettingsPath::Status->value . ' shows how to raise the limit.',
                                        ]) ?>
                                    <?php elseif ($inotify): ?>
                                        <?= Badge::html($inotifyHostOk ? 'Live' : 'Inactive', $inotifyHostOk ? BadgeTone::Accent : BadgeTone::Muted, dot: $inotifyHostOk,
                                            attributes: ['data-tooltip' => $monitoringTitle]) ?>
                                    <?php else: ?>
                                        <?= Badge::html('Off', BadgeTone::Muted, attributes: ['data-tooltip' => 'Monitoring is off for this path, so its changes wait for the next scan.']) ?>
                                    <?php endif; ?>
                                </span></td>
                            <?php endif; ?>
                            <td class="data-table__fit data-table__center library-col-servers">
                                <?php if ($mediaServerKeys !== []): ?>
                                    <span class="library-path-servers">
                                        <?php foreach ($mediaServerKeys as $mediaServerKey):
                                            $serverName = Cast::toString($connectionNames[$mediaServerKey] ?? $mediaServerKey); ?>
                                            <span class="library-path-server" data-tooltip="<?= ViewEscape::escape($serverName) ?>"><?= $serviceMark(Cast::toString($connectionTypes[$mediaServerKey] ?? '')) ?><span
                                                        class="sr-only"><?= ViewEscape::name($serverName) ?></span></span>
                                        <?php endforeach; ?>
                                    </span>
                                <?php else: ?>
                                    <span class="data-table__none">None</span>
                                <?php endif; ?>
                            </td>
                            <td class="data-table__fit library-col-manager">
                                <?php if ($connRaw !== ''): ?>
                                    <span class="library-path-manager" data-conn-type="<?= ViewEscape::escape($connType) ?>"
                                          style="--library-path-manager-accent: var(--<?= ViewEscape::escape($connType) ?>, var(--accent-icon))"
                                          data-tooltip="Managed by <?= ViewEscape::escape($connName) ?> (<?= $connId ?>)"><i
                                                class="<?= Icon::Connection->classes() ?>"
                                                aria-hidden="true"></i> <span class="library-path-manager-name"><?= ViewEscape::name($connName) ?></span></span>
                                <?php else: ?>
                                    <span class="data-table__none">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="data-table__actions library-col-actions">
                                <div id="<?= ViewEscape::escape($pathComboId) ?>" class="path-actions-combo" data-script-filled data-menu-name="<?= $pathValue ?>"
                                     data-path-id="<?= ViewEscape::escape($path['id'] ?? '') ?>"
                                     data-path-lib-id="<?= $dbId ?>"
                                     data-tooltip="Actions for this path"
                                     data-path-combo="<?= ViewEscape::jsonAttribute([
                                             'icon' => Icon::MoreActions->classes(),
                                             'placeholder' => '',
                                             'closeOnSelect' => true,
                                             'checkmark' => false,
                                             'options' => $nestedMenu($menuOptions($deleteOptions['path'], $pathServerTypes($path), $readsNfo), [
                                             ['edit', 'metadata-settings', 'title-folder-exceptions', 'move-to-library'],
                                             ['scan', 'scan-and-update', 'get-latest', 'advanced'],
                                             ['purge', 'delete'],
                                     ], $advancedActions),
                                     ]) ?>"></div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                <?php endforeach; ?>
            </table>
        </div>
        <div class="bulk-bar" data-paths-bulk role="toolbar" aria-label="Selected paths" hidden>
            <strong data-paths-select-count></strong>
            <button type="button" class="btn" data-paths-select-clear>Clear</button>
            <span class="bulk-bar-spacer"></span>
            <button type="button" class="btn btn--primary" data-paths-edit>
                <i class="<?= Icon::EditItem->classes() ?>" aria-hidden="true"></i> Edit
            </button>
        </div>

        <?php foreach ($libraries as $library):
            $dbId = Cast::toInt($library['id'] ?? 0);
            $configKey = Cast::toString($library['config_key'] ?? (string) ($library['id'] ?? ''));
            $libraryActions = $menuOptions($deleteOptions['library'], []);
            ?>
            <?php if ($dbId > 0): ?>
                <div id="library-danger-<?= ViewEscape::escape($configKey) ?>" class="card card--flush card--danger library-detail-single library-detail-danger" data-library-key="<?= ViewEscape::escape($configKey) ?>">
                    <div class="card__head"><strong>Danger zone</strong></div>
                    <div class="card__body">
                        <div class="library-detail-buttons">
                            <?php foreach ($slice($libraryActions, $dangerActions) as $option):
                                $action = Cast::toString($option['value'] ?? ''); ?>
                                <button type="button" class="btn btn--sm btn--danger"
                                        data-library-action="<?= ViewEscape::escape($action) ?>" data-lib-id="<?= $dbId ?>">
                                    <i class="<?= ViewEscape::escape(Cast::toString($option['icon'] ?? '')) ?>"
                                       aria-hidden="true"></i> <?= ViewEscape::escape(Cast::toString($option['label'] ?? '')) ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                        <p class="settings-detail-note">Purging deletes this library's file records with their metadata and history. Deleting
                            removes the library and its paths, marks its files removed, and deletes their MediaInfo,
                            media manager, and media server data. Neither touches a file on disk.</p>
                    </div>
                </div>
            <?php endif; ?>
        <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>
