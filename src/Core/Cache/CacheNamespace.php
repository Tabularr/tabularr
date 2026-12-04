<?php

declare(strict_types=1);

namespace App\Core\Cache;

use App\Config\SettingsRegistry;

/**
 * The per-cache namespace constants for the cache versioning system.
 *
 * Each cache has its own namespace, so a write-side bump invalidates only that cache. All
 * namespaces share the single {@link CacheVersionRepository} row.
 *
 * How a namespace goes stale is declared here: by a write-side
 * {@see VersionedCache::bump()}, which is the default, by expiry through
 * {@see ttlSeconds()}, or by both, with a TTL as the backstop and a bump at a boundary
 * known to change the whole namespace at once.
 */
final class CacheNamespace
{
    /** Extension-group overrides cache in {@see \App\Library\Extensions\ExtensionGroupService}. */
    public const string EXTENSION_GROUPS = 'extension_groups';

    /** Opening-rules cache in {@see \App\Library\Extensions\OpeningRules\OpeningRulesService}. */
    public const string OPENING_RULES = 'opening_rules';

    /** Library-path rows cache in {@see \App\Library\Libraries\LibraryPathCache}. */
    public const string LIBRARY_PATHS = 'library_paths';

    /** Library name→id map cache in {@see \App\Library\Libraries\LibraryRepository}. */
    public const string LIBRARY_NAME_MAP = 'library_name_map';

    /** Style-preset config cache in {@see \App\MediaTable\Presets\StylePresetRepository}. */
    public const string STYLE_PRESETS = 'style_presets';

    /**
     * Field-population hint cache in
     * {@see \App\Web\Repositories\FieldPopulationRepository::groupFieldPopulation()}, and
     * the library's track languages and formats in
     * {@see \App\Web\Repositories\TrackValueCountRepository}.
     *
     * This namespace is never bumped per row. It carries a TTL, declared in
     * {@see ttlSeconds()}, and is bumped from one place: the end of an unscoped library
     * scan, in {@see \App\Tasks\System\LibraryScanSystemTask}, which is the event
     * that changes which columns hold data across the whole library. A path-scoped scan,
     * such as the watcher's per-folder run, does not bump it.
     */
    public const string FIELD_POPULATION = 'field_population';

    /** Normalized config.json connections in {@see \App\Connections\Registry\ConnectionRegistry}. */
    public const string CONFIG_CONNECTIONS = 'config_connections';

    /** Normalized config.json libraries in {@see \App\Config\Registry\LibraryRegistry}. */
    public const string CONFIG_LIBRARIES = 'config_libraries';

    /**
     * What the last write probe found about each directory, in
     * {@see \App\Core\Files\DirectoryWriteProbeRepository}.
     *
     * It is cached because {@see \App\Library\Access\LibraryWriteAccess} asks it once
     * per item in a batch loop, and the table is a handful of rows: a few app directories
     * and a few library roots. Bumping it stays well clear of the per-row rule above,
     * because the only writers are a boot recording its app directories, a scan recording
     * the roots it walked, and a path saved on the Libraries page.
     */
    public const string DIRECTORY_WRITE_PROBES = 'directory_write_probes';

    /**
     * The folders a write check compares a path against, in
     * {@see \App\Library\Access\LibraryWriteAccess}, which a table asks once per row.
     *
     * Nothing bumps it. Each entry's key is {@see \App\Core\Files\AppFileBoundary::writeBoundaryKey()},
     * which names every input that can change while a process runs, so a changed setting, data
     * root or program folder reads a new entry and never an older one.
     */
    public const string WRITE_BOUNDARY = 'write_boundary';

    /**
     * DB-backed settings from `app_settings`, hydrated into {@see \App\Config\Config}
     * by {@see \App\Config\Loading\ConfigSettingsHydrator}. Bumped by
     * {@see \App\Config\AppSettingsRepository} on every write so a
     * Settings save in one FrankenPHP worker refreshes every worker on its next request.
     */
    public const string APP_SETTINGS = 'app_settings';

    /**
     * config.json `global_config` runtime overlay, hydrated into {@see \App\Config\Config}
     * by {@see \App\Config\Loading\ConfigSettingsHydrator}. Bumped by
     * {@see \App\Config\Writing\ConfigJsonStore} on every successful mutate() so a
     * config.json write in one worker refreshes every worker on its next request.
     */
    public const string CONFIG_GLOBAL = 'config_global';

    /**
     * Where the temp, trash, and transcode folders lie among the library paths, in
     * {@see \App\Library\Exclusions\AppFolderPlaces}.
     *
     * Nothing bumps it. Each entry's key names the folders and the library paths, so a changed
     * setting reads a new entry, and the TTL lets a share that mounted since be found.
     */
    public const string APP_FOLDER_PLACES = 'app_folder_places';

    /**
     * The event kinds an enabled notification target subscribes to, in
     * {@see \App\Notifications\NotificationTargetRepository}. A raise reads it, so an install
     * with no target pays one cached lookup per raise.
     */
    public const string NOTIFICATION_SUBSCRIPTIONS = 'notification_subscriptions';

    /**
     * The `script_tasks` rows and the definitions of the scripts that are switched on, in
     * {@see \App\Tasks\Scripts\ScriptTaskCatalog}. {@see \App\Tasks\Scripts\ScriptTaskRepository}
     * bumps it on every state change, so a worker learns of a switch at its next request.
     */
    public const string SCRIPT_TASKS = 'script_tasks';

    /**
     * How long an entry in `$namespace` is served before {@see VersionedCache} drops it, or
     * `null` for the normal model of staying fresh until a writer bumps the version.
     *
     * {@see APP_FOLDER_PLACES} expires by age because the disk changes without a write of the
     * app's. {@see FIELD_POPULATION} does for three reasons particular to what it holds:
     *
     *  - The data barely moves. Whether a column holds a value anywhere in the library flips
     *    the first time a field is populated and then does not flip again.
     *  - The consumer is decorative. It grays out an option in a builder dropdown, and a
     *    stale marker misinforms nobody past opening the field.
     *  - The invalidation was expensive. Bumping it from the write funnels cost a
     *    `cache_versions` upsert and a read-back per committed row. The counter passed 2.1M
     *    on a 700k-file library, contended for the writer lock a scan needs, and invalidated
     *    the cache often enough during background work to pay the multi-second cold
     *    recompute repeatedly.
     *
     * The TTL is a floor on freshness rather than the only signal. A completed unscoped
     * library scan that changed something bumps the namespace, so adding a library path,
     * scanning it and opening a builder shows the new fields as soon as the scan finishes
     * rather than up to an hour later, while a scan of a library where nothing changed leaves
     * the hints as they were.
     *
     * A namespace whose staleness a user would notice, such as settings, presets or
     * connections, keeps bumping. A TTL added there to save writes would be the wrong trade,
     * because the bump is one write per user action.
     */
    public static function ttlSeconds(string $namespace): ?float
    {
        return match ($namespace) {
            self::FIELD_POPULATION  => SettingsRegistry::FIELD_POPULATION_CACHE_TTL_SECONDS,
            self::APP_FOLDER_PLACES => SettingsRegistry::APP_FOLDER_PLACE_TTL_SECONDS,
            default                 => null,
        };
    }
}
