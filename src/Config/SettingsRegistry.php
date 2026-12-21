<?php

declare(strict_types=1);

namespace App\Config;

use App\Config\Model\NamingFormat;

/**
 * The catalog of every configurable default in the app. It holds two kinds of entry.
 *
 * A setting is a {@see self::definitions()} row carrying its key, type, default, bounds
 * and owning store. A user setting is editable through its settings page.
 *
 * An app default is a plain typed `public const` on this class, such as a timeout, a TTL, a
 * page size, a batch size or a curated map. It has no store, no UI and no save route, and a
 * developer changes it by editing this file. {@see \Tests\Unit\Config\TunableConstOwnershipTest}
 * fails the build when a tunable-shaped const is declared anywhere else in src/.
 *
 * Never restate a default at a read site. Read a setting through `Config::settingString()`,
 * `Config::settingInt()` or `Config::settingBool()`, or fall back to
 * `SettingsRegistry::default*($key)` after a direct repository read. Reference an app
 * default by its const.
 *
 * Per-task option defaults are not here. They live on the task's `#[Task]` attribute. See
 * CODING_STANDARDS "Settings storage — one owner per key".
 *
 * @phpstan-type SettingDefinition array{type: string, category: string, default: string, store: string, min?: int, max?: int, auto?: bool, advanced?: bool, internal?: bool}
 */
final class SettingsRegistry
{
    /** Five recent runs bound history reads and limit the influence of one long run. */
    public const int SCHEDULE_AUTOMATIC_HISTORY_RUNS = 5;
    /** Three unchanged lab runs separate the first scan from normal work on 2026-09-30. */
    public const int SCHEDULE_AUTOMATIC_MIN_RUNS = 3;
    /** A run may occupy ten percent of its interval, bounded by the seeded ceilings. */
    public const int SCHEDULE_AUTOMATIC_RUN_SHARE_PERCENT = 10;
    /** The fresh lab scan changes 100 percent of files; unchanged runs change zero. */
    public const int SCHEDULE_AUTOMATIC_BACKLOG_CHANGED_PERCENT = 20;
    /**
     * Small lab repeat runs take under one second; large libraries keep the seeded ceilings until measured.
     * @var array<string, array{floor: int, ceiling: int, tiers: list<array{below: int, days: int}>}>
     */
    public const array SCHEDULE_AUTOMATIC_INTERVALS = [
        'scan-and-update' => ['floor' => 1, 'ceiling' => 7, 'tiers' => [
            ['below' => 50000, 'days' => 1], ['below' => 250001, 'days' => 3], ['below' => PHP_INT_MAX, 'days' => 7],
        ]],
        'deep-scan-and-update' => ['floor' => 7, 'ceiling' => 30, 'tiers' => [
            ['below' => 50000, 'days' => 14], ['below' => PHP_INT_MAX, 'days' => 30],
        ]],
    ];
    /** A deep overnight run covers the next twenty-four hours of routine scan work. */
    public const int SCHEDULE_DEEP_SUPERSEDES_WINDOW_HOURS = 24;
    /** The `ScanGates` presets of the three scheduled scan levels, which share overlap and database optimization rules. */
    public const array SCHEDULE_SCAN_PRESETS = ['scan', 'scan-and-update', 'deep-scan-and-update'];
    /** Setting keys owned by config.json's `global_config`. */
    public const string STORE_FILE = 'file';
    /** Setting keys owned by the `app_settings` table. */
    public const string STORE_DB = 'db';

    /**
     * The stored value meaning "size this for the machine". The settings page calls it
     * Automatic.
     *
     * Only a key whose row declares `auto => true` may carry it.
     * {@see \App\Config\Automatic\AutomaticSettings} is the one place it becomes a number.
     *
     * A settings bundle carries it as-is, so it re-derives on the machine it lands on. Bundle
     * and restore coercion must pass it through untouched: `Cast::toInt('auto')` is 0, and
     * the bounds clamp would then turn it into the key's minimum.
     */
    public const string AUTO = 'auto';

    /**
     * The joined rows, built on the first call of {@see self::definitions()} and kept for the
     * life of the process, because the rows are constants.
     *
     * @var array<string, SettingDefinition>|null
     */
    private static ?array $definitions = null;

    /**
     * The internal state and the General settings, the first of the three lists of setting rows
     * that {@see self::definitions()} joins. Each row maps a stored setting key onto its type,
     * category, default and store.
     *
     * `store` names the key's one owner. A `file` key lives in config.json's `global_config`
     * and is deployment config, such as directories, the log level and worker counts. A `db`
     * key lives in `app_settings` and is a preference or app-written state. A setting read before the
     * database opens must be a `file` key.
     *
     * `auto => true` marks a key that accepts {@see AUTO} in place of a number. `min` and
     * `max` bound a hand-typed number and are never checked against the sentinel.
     *
     * `advanced => true` hides the key behind the Show Advanced switch. It affects
     * visibility alone. See docs/SETTINGS_UI.md "Show Advanced".
     * `internal => true` marks a key with no settings editor: app-written state, or a switch such as
     * `security_claim_code` that is decided before the first start.
     *
     * The rows are kept in three lists of fewer than 256 rows each, because PHPStan infers a
     * constant array's shape row by row only up to 256 rows and reads a longer one as a plain
     * array of scalars, so a misused field would pass unnoticed. Each list is returned through a
     * method that declares the row type, which makes PHPStan check every row, and
     * SettingsRegistryRowTypeTest fails when a list grows past the limit.
     */
    private const array GENERAL_SETTINGS = [
        // Internal state has no settings editor.
        'config_sync.affinity_paths_hash' => ['type' => 'string', 'category' => 'config_sync', 'default' => '', 'store' => self::STORE_DB, 'internal' => true],
        'config_sync.path_choices_hash' => ['type' => 'string', 'category' => 'config_sync', 'default' => '', 'store' => self::STORE_DB, 'internal' => true],
        'libraries.affinity_owed_paths' => ['type' => 'string', 'category' => 'library', 'default' => '[]', 'store' => self::STORE_DB, 'internal' => true],
        'media_location.committed_move' => ['type' => 'string', 'category' => 'library', 'default' => '', 'store' => self::STORE_DB, 'internal' => true],
        'one_store.kept_aside_affected' => ['type' => 'int', 'category' => 'library', 'default' => '0', 'store' => self::STORE_DB, 'internal' => true],
        'one_store.kept_aside_at' => ['type' => 'string', 'category' => 'library', 'default' => '', 'store' => self::STORE_DB, 'internal' => true],
        'one_store.kept_aside_file' => ['type' => 'string', 'category' => 'library', 'default' => '', 'store' => self::STORE_DB, 'internal' => true],
        'one_store.kept_aside_live_total' => ['type' => 'int', 'category' => 'library', 'default' => '0', 'store' => self::STORE_DB, 'internal' => true],
        'restore.waiting_settings' => ['type' => 'string', 'category' => 'backups', 'default' => '', 'store' => self::STORE_DB, 'internal' => true],
        // What the bulk-deletion guard remembers about recent scans. See MissingFilesGuardState.
        'library.missing_files_guard' => ['type' => 'json', 'category' => 'library', 'default' => '{}', 'store' => self::STORE_DB, 'internal' => true],
        'extensions.groups' => ['type' => 'json', 'category' => 'extensions', 'default' => '{}', 'store' => self::STORE_DB, 'internal' => true],
        // What opening a file does, by extension group, first match wins. Its own editor is
        // the Default Apps section on Settings, Desktop, and it applies in a browser as well
        // as the desktop shell, which is why the key carries no "desktop." prefix. An empty
        // list means never configured, and OpeningRulesService::getRules() returns a built-in
        // seed rather than an empty list. See docs/DESKTOP.md "Default apps".
        'opening_rules' => ['type' => 'json', 'category' => 'desktop', 'default' => '[]', 'store' => self::STORE_DB, 'internal' => true],
        'media_table.detail_shell_visible' => ['type' => 'string', 'category' => 'ui', 'default' => '', 'store' => self::STORE_DB, 'internal' => true],
        'media_table.last_column_preset_id' => ['type' => 'string', 'category' => 'ui', 'default' => '', 'store' => self::STORE_DB, 'internal' => true],
        'media_table.last_posters_column_preset_id' => ['type' => 'string', 'category' => 'ui', 'default' => '', 'store' => self::STORE_DB, 'internal' => true],
        'media_table.last_filter_preset_id' => ['type' => 'string', 'category' => 'ui', 'default' => '', 'store' => self::STORE_DB, 'internal' => true],
        'media_table.last_library_ids' => ['type' => 'string', 'category' => 'ui', 'default' => '', 'store' => self::STORE_DB, 'internal' => true],
        'media_table.last_style_preset_ids' => ['type' => 'string', 'category' => 'ui', 'default' => '', 'store' => self::STORE_DB, 'internal' => true],
        'media_table.last_view' => ['type' => 'string', 'category' => 'ui', 'default' => '', 'store' => self::STORE_DB, 'internal' => true],
        // Set only by the fresh-database build, and cleared by the first web boot as it saves
        // the starter presets. See StarterPresetSeeder.
        'media_table.starter_presets_pending' => ['type' => 'bool', 'category' => 'ui', 'default' => '0', 'store' => self::STORE_DB, 'internal' => true],
        // The setup steps the person saved in Setup, by step name. A step's rail mark needs it.
        // See SetupSavedSteps.
        'setup.saved_steps' => ['type' => 'json', 'category' => 'ui', 'default' => '[]', 'store' => self::STORE_DB, 'internal' => true],
        // The permissions a connection added later starts with, as setup's Choices for Every
        // Connection saved them last. See ConnectionStartingPermissions.
        'connections.starting_permissions' => ['type' => 'json', 'category' => 'ui', 'default' => '{}', 'store' => self::STORE_DB, 'internal' => true],
        'path_nav_favorites' => ['type' => 'json', 'category' => 'path_nav', 'default' => '[]', 'store' => self::STORE_DB, 'internal' => true],
        'path_nav_recent_paths' => ['type' => 'json', 'category' => 'path_nav', 'default' => '[]', 'store' => self::STORE_DB, 'internal' => true],
        'path_nav_tag_pins' => ['type' => 'json', 'category' => 'path_nav', 'default' => '[]', 'store' => self::STORE_DB, 'internal' => true],
        // What Edit Subtitles remembers between openings: its three kind filters, its language
        // filter, the tree columns it shows, whether its preview column is folded, the size of
        // step 2's video, and Auto Scroll of the Edit step. Cover keeps a size of its own. Empty is
        // each action's own size.
        'subtitle_manager.auto_scroll' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB, 'internal' => true],
        'subtitle_manager.columns' => ['type' => 'string', 'category' => 'ui', 'default' => 'language,flags,format,cues,status', 'store' => self::STORE_DB, 'internal' => true],
        'subtitle_manager.cover_video_size' => ['type' => 'string', 'category' => 'ui', 'default' => '', 'store' => self::STORE_DB, 'internal' => true],
        'subtitle_manager.language' => ['type' => 'string', 'category' => 'ui', 'default' => '', 'store' => self::STORE_DB, 'internal' => true],
        'subtitle_manager.preview_collapsed' => ['type' => 'bool', 'category' => 'ui', 'default' => '0', 'store' => self::STORE_DB, 'internal' => true],
        'subtitle_manager.show_embedded' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB, 'internal' => true],
        'subtitle_manager.show_external' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB, 'internal' => true],
        'subtitle_manager.show_image_based' => ['type' => 'bool', 'category' => 'ui', 'default' => '0', 'store' => self::STORE_DB, 'internal' => true],
        'subtitle_manager.video_size' => ['type' => 'string', 'category' => 'ui', 'default' => '', 'store' => self::STORE_DB, 'internal' => true],
        'task_dashboard.page_size' => ['type' => 'int', 'category' => 'ui', 'default' => '25', 'store' => self::STORE_DB, 'internal' => true],
        // The tasks pinned in the Run Task modal and how they are ordered. See PinnedTaskService.
        'task_picker.pinned_tasks' => ['type' => 'json', 'category' => 'ui', 'default' => '{"order":"alphabetical","task_keys":[]}', 'store' => self::STORE_DB, 'internal' => true],
        // The keyboard shortcuts whose keys differ from the catalog's defaults, as a map from
        // command id to chords. See KeyboardShortcutBindings.
        'ui.keyboard_shortcuts' => ['type' => 'json', 'category' => 'ui', 'default' => '{}', 'store' => self::STORE_DB, 'internal' => true],
        // The path of the file the Tracks Preset Builder last showed a result on when it
        // opened from task presets. A path rather than an id, so a restored library still finds it.
        'track_preset_builder.sample_file' => ['type' => 'string', 'category' => 'ui', 'default' => '', 'store' => self::STORE_DB, 'internal' => true],
        // General.
        'general.theme' => ['type' => 'string', 'category' => 'general', 'default' => 'light', 'store' => self::STORE_DB],
        'general.date_format' => ['type' => 'string', 'category' => 'general', 'default' => 'relative', 'store' => self::STORE_DB],
        // Automatic is the server's own timezone, resolved by
        // {@see \App\Config\Automatic\HostTimezone}, and never the browser's. This one value
        // stamps log lines, task history and every rendered date, so two people reading the
        // same log line see the same time.
        'general.timezone' => ['type' => 'string', 'category' => 'general', 'default' => self::AUTO, 'store' => self::STORE_DB, 'auto' => true],
        // Off by default. The breakdown reads opcache statistics and queries the library
        // connection on every panel open.
        'general.memory_breakdown' => ['type' => 'bool', 'category' => 'general', 'default' => '0', 'store' => self::STORE_DB, 'advanced' => true],
        // Hand the web workers' SQLite page caches back to the OS once nobody is using the
        // app. Ordinary folder browsing grows a worker from about 130 MB to about 650 MB, and
        // it stays there until released. See docs/PROCESS_LIFECYCLE.md "Memory in a
        // long-lived process".
        'memory.auto_release_enabled' => ['type' => 'bool', 'category' => 'general', 'default' => '1', 'store' => self::STORE_DB, 'advanced' => true],
        // How long the app must be idle before that happens. A release costs a cold cache,
        // about 0.4 s on the next folder view, so the floor is 5 minutes.
        'memory.auto_release_idle_minutes' => ['type' => 'int', 'category' => 'general', 'default' => '30', 'store' => self::STORE_DB, 'min' => 5, 'max' => 480, 'advanced' => true],
        'minimum_log_level' => ['type' => 'string', 'category' => 'logging', 'default' => 'info', 'store' => self::STORE_FILE],
        // The level captured into task history in runtime.db, independent of
        // minimum_log_level so a debug log level does not bloat the task database. It is
        // store=file because the logger is built before app_settings is read.
        'task_log_level' => ['type' => 'string', 'category' => 'logging', 'default' => 'info', 'store' => self::STORE_FILE, 'advanced' => true],
        // How long event-history rows live in runtime.events. The floor of 1 keeps a 0 from
        // silently turning pruning off.
        'events.retention_days' => ['type' => 'int', 'category' => 'logging', 'default' => '30', 'store' => self::STORE_DB, 'min' => 1, 'max' => 365],
        // The version the app last booted as. A change turns the restart into an
        // "Updated to …" event. The app writes it, and it has no UI.
        'app.last_seen_version' => ['type' => 'string', 'category' => 'general', 'default' => '', 'store' => self::STORE_DB, 'internal' => true],
        // Whether an update from a version whose scans did not fetch every episode order owes
        // the library one run of Fetch Other Orders, which FetchOtherOrdersOwed marks and the run
        // settles. The app writes it, and it has no UI.
        'episode_orders.fetch_owed' => ['type' => 'bool', 'category' => 'general', 'default' => '0', 'store' => self::STORE_DB, 'internal' => true],
        // When the owed run of Fetch Other Orders asks again the series TMDB or TVDB did not answer
        // for, which the run writes and FetchOtherOrdersCatchUpDuty reads. The app writes it, and it
        // has no UI.
        'episode_orders.fetch_owed_retry_at' => ['type' => 'string', 'category' => 'general', 'default' => '', 'store' => self::STORE_DB, 'internal' => true],
        // This installation's name, which the NFO files it writes carry. InstallationId makes it
        // once, and it has no UI.
        'app.install_id' => ['type' => 'string', 'category' => 'general', 'default' => '', 'store' => self::STORE_DB, 'internal' => true],
        // When an upgrade last moved this Desktop install to this computer alone, once its
        // Events row is written. It keeps the row to one per move. The app writes it, and it
        // has no UI.
        // The combined log every component also writes to, inside the log directory. The
        // per-process logs beside it are named after their script, such as index.log and
        // task-worker.log.
        //
        // It is store=file because BootError writes here before Config exists. It is read
        // at boot alone, so a change takes effect on restart and it has no settings field.
        'main_log_filename' => ['type' => 'string', 'category' => 'logging', 'default' => 'app.log', 'store' => self::STORE_FILE],
        // The size at which a log file is rotated and compressed. It catches a runaway log.
        // Most logs rotate by age first, at {@see self::LOG_ROTATION_AGE_DAYS}. 10 MB stays
        // easy to download and open, and matches what Plex and Tdarr use. A long debug run
        // produces many archives at this size, so raise it while chasing one incident.
        //
        // Compression runs inline at a later rotation, once LOG_ARCHIVE_SETTLE_SECONDS have
        // passed, and stalls the rotating process for about 0.06 s at 10 MB. Other writers
        // are not blocked.
        'logging.max_log_file_mb' => ['type' => 'int', 'category' => 'logging', 'default' => '10', 'store' => self::STORE_DB, 'min' => 1, 'max' => 1024, 'advanced' => true],
        // How long a log line is kept before the maintenance task deletes it. Zero keeps it
        // forever. A live log becomes an archive within LOG_ROTATION_AGE_DAYS, so a line
        // lives at most this many days plus that.
        'logging.retention_days' => ['type' => 'int', 'category' => 'logging', 'default' => '30', 'store' => self::STORE_DB, 'min' => 0, 'max' => 3650, 'advanced' => true],
        'trash_dir' => ['type' => 'string', 'category' => 'general', 'default' => '', 'store' => self::STORE_FILE],
        // Whether the app may create, change, move or delete the user's files. On, every
        // task and action that would write a file is refused, while scanning, metadata,
        // playback, tags and media-server updates keep working. It overrides the access set
        // on each library path.
        //
        // A new install starts read only.
        //
        // Read it with Config::fileSettingBool(). settingBool() on a store=file key returns
        // this registry default whatever config.json says.
        // See docs/LIBRARY_ACCESS.md "The two settings".
        'library_read_only' => ['type' => 'bool', 'category' => 'general', 'default' => '1', 'store' => self::STORE_FILE],
        // Whether the browser, the external API and a webhook may launch a task on a folder
        // outside every library. An allowed folder becomes a work folder before the job
        // exists. The CLI asks for it per run with `--outside-library` and ignores this key.
        //
        // Read it with Config::fileSettingBool(). See docs/LIBRARY_ACCESS.md "Tasks outside
        // libraries".
        'tasks_outside_libraries' => ['type' => 'bool', 'category' => 'general', 'default' => '0', 'store' => self::STORE_FILE],
        // Where a task writes the output that replaces a media file. `beside` uses a hidden
        // `.tmp/` in the source's own folder, so installing it is a rename. `custom` uses
        // `temp_dir`, which is a whole-file copy when that is on a different drive.
        // {@see \App\Core\Files\TempPlacement}.
        'temp_placement' => ['type' => 'string', 'category' => 'general', 'default' => 'beside', 'store' => self::STORE_FILE],
        'temp_dir' => ['type' => 'string', 'category' => 'general', 'default' => '', 'store' => self::STORE_FILE],
        // Read the whole copy back and compare a full hash, instead of the eight sampled
        // windows checked by default. It doubles the read cost of every cross-device move,
        // so it is off. Turn it on for a share or drive you have reason to distrust.
        'transfer.verify_full_hash' => ['type' => 'bool', 'category' => 'general', 'default' => '0', 'store' => self::STORE_DB, 'advanced' => true],
        'transcode_dir' => ['type' => 'string', 'category' => 'general', 'default' => '', 'store' => self::STORE_FILE],
    ];

    /**
     * The media table, the detail panel, the video player, and path navigation.
     */
    private const array INTERFACE_SETTINGS = [
        // Media Table UI.
        // The settings pages' Show Advanced switch. It applies to every settings page at
        // once. No page form owns it, so it stays out of every save list and Reset. It is
        // never flagged `advanced` itself, or it could hide itself.
        'ui.show_advanced_settings' => ['type' => 'bool', 'category' => 'ui', 'default' => '0', 'store' => self::STORE_DB],
        // Whether Edit Tracks opens with its Bulk Select strip shown. The dialog's toggle
        // writes it. No page form owns it, so it stays out of every save list and Reset.
        'ui.edit_tracks_selector_shown' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        // Whether the help panel stays open on a click outside it. The pin in the panel's header
        // writes it. No page form owns it, so it stays out of every save list and Reset.
        'ui.help_panel_pinned' => ['type' => 'bool', 'category' => 'ui', 'default' => '0', 'store' => self::STORE_DB],
        'ui.default_view_mode' => ['type' => 'string', 'category' => 'ui', 'default' => 'last_used', 'store' => self::STORE_DB],
        'ui.default_sort_field' => ['type' => 'string', 'category' => 'ui', 'default' => 'file.filename', 'store' => self::STORE_DB],
        'ui.default_sort_direction' => ['type' => 'string', 'category' => 'ui', 'default' => 'asc', 'store' => self::STORE_DB],
        'ui.show_poster_in_detail' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        'ui.show_banner_in_detail' => ['type' => 'string', 'category' => 'ui', 'default' => 'banner', 'store' => self::STORE_DB],
        // How title tags show on the detail panel header. `fit` shows as many whole chips as
        // fit beside the title and folds the rest into a +N chip. `group` first folds each
        // app's tags into one source chip, `limited` caps the chips at
        // TITLE_TAG_DETAIL_CHIP_LIMIT, and `count` shows one chip with the tags on hover.
        'ui.title_tags_in_detail' => ['type' => 'string', 'category' => 'ui', 'default' => 'fit', 'store' => self::STORE_DB],
        // The order of the detail panel's title tags, by label. `manual_first` puts the tags a
        // user assigned ahead of rule and app tags, and `alphabetical` mixes them.
        'ui.title_tags_order_in_detail' => ['type' => 'string', 'category' => 'ui', 'default' => 'manual_first', 'store' => self::STORE_DB],
        // Drop the wand marker from an automatically assigned tag chip on the detail panel.
        // The chip's tooltip still names the rule or mapping that assigned it.
        'ui.title_tags_compact_in_detail' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        // Drop the id numbers from the detail panel's external link chips, leaving each
        // site's name as the link.
        'ui.external_ids_compact_in_detail' => ['type' => 'bool', 'category' => 'ui', 'default' => '0', 'store' => self::STORE_DB],
        // The media panel's band options, which its sliders menu writes. `full` is the 122 px
        // band and `slim` the 44 px line, for the library, detail, and selection views alike.
        // Location is `short`, the title folder and the folder under it, `full`, the whole
        // folder path, or `off`.
        'ui.media_panel_band' => ['type' => 'string', 'category' => 'ui', 'default' => 'full', 'store' => self::STORE_DB],
        'ui.media_panel_ratings' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        'ui.media_panel_title_tags' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        'ui.media_panel_location' => ['type' => 'string', 'category' => 'ui', 'default' => 'short', 'store' => self::STORE_DB],
        'ui.media_panel_tab_summaries' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        'ui.media_panel_connections' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        'ui.media_panel_ids' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        // Copy buttons show at rest rather than only under the pointer.
        'ui.media_panel_copy_buttons' => ['type' => 'bool', 'category' => 'ui', 'default' => '0', 'store' => self::STORE_DB],
        // The panel's sheet, at a band's tabs or the library band's drawer, stays open across
        // row clicks and switches of band, at the tab last used.
        'ui.media_panel_sheet_keep_open' => ['type' => 'bool', 'category' => 'ui', 'default' => '0', 'store' => self::STORE_DB],
        // The columns of the sheet's comparison tables, a comma list of MediaComparisonTable's
        // column keys, one choice for Episodes and a folder's Files and one for a selection.
        'ui.media_panel_episode_columns' => ['type' => 'string', 'category' => 'ui', 'default' => 'aired,runtime,size,video,audio,subtitles,release_group', 'store' => self::STORE_DB],
        'ui.media_panel_selection_columns' => ['type' => 'string', 'category' => 'ui', 'default' => 'size,video,audio,subtitles,release_group,modified', 'store' => self::STORE_DB],
        'ui.media_panel_folder_files_columns' => ['type' => 'string', 'category' => 'ui', 'default' => 'folder,type,extension,subtitle_files,size,modified', 'store' => self::STORE_DB],
        'ui.default_header_visibility' => ['type' => 'string', 'category' => 'ui', 'default' => 'last_used', 'store' => self::STORE_DB],
        'ui.library_stats_ttl_minutes' => ['type' => 'int', 'category' => 'ui', 'default' => '360', 'store' => self::STORE_DB, 'min' => 1, 'max' => 10080, 'advanced' => true],
        'ui.tree_double_click_navigate' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        'ui.tree_title_pre_expand_depth' => ['type' => 'int', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB, 'min' => 0, 'max' => 5],
        // The most rows Tree view's Expand All opens, one of TREE_EXPAND_ALL_ROW_LIMITS, which
        // treeExpandAllRows() snaps a stored value to. A higher limit fetches more parts of at
        // most TreeExpansionPlan::PART_ROWS rows, so no request holds more.
        'ui.tree_expand_all_rows' => ['type' => 'int', 'category' => 'ui', 'default' => '5000', 'store' => self::STORE_DB, 'min' => 5000, 'max' => 50000],
        // How a folder row stands apart from file rows, one of FOLDER_ROW_STYLES. A file row
        // never changes with it.
        'ui.folder_row_style' => ['type' => 'string', 'category' => 'ui', 'default' => 'dim', 'store' => self::STORE_DB],
        // Whether Folder view's folder rows show what their files share, with their totals. Off,
        // the default because the table looks neater without them, asks the server for none of
        // them, so a folder row shows its name alone, and a person who wants them turns it on.
        'ui.folder_values' => ['type' => 'bool', 'category' => 'ui', 'default' => '0', 'store' => self::STORE_DB],
        // A line from each open folder of Tree view down past its last row.
        'ui.tree_guide_lines' => ['type' => 'bool', 'category' => 'ui', 'default' => '0', 'store' => self::STORE_DB],
        // Styled `|` dividers between multi-track cell values. Off draws the same character
        // as plain text. Copy and paste is the same either way.
        'ui.table_styled_dividers' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        // Grow Auto and Fit Content columns to the widest value in view. Off keeps the
        // preset's configured widths.
        'ui.table_auto_expand_columns' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        // Thin scrollbars on every scrolling area in the app except the media table, which
        // follows `ui.table_thin_scrollbars`. Off uses the operating system's own, wider
        // scrollbar, which is easier to grab and see.
        'ui.thin_scrollbars' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        // The robots from {@see self::ILLUSTRATION_POOLS} in warning and danger dialogs and
        // on empty screens. Off empties every pool the page receives, so each of those
        // places falls back to its plain layout.
        'ui.illustrations' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        // How a title tag chip shows its tag's color on every page. `simple` keeps the chip
        // neutral with the color on its icon or a dot, and `colorful` fills the chip with it.
        'ui.title_tag_style' => ['type' => 'string', 'category' => 'ui', 'default' => 'simple', 'store' => self::STORE_DB],
        // The media table rules a line under every row. Off draws the rows with nothing between
        // them, and the row under the pointer and the selected rows still show.
        'ui.table_grid_lines' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        // The media table controls its scrollbar width independently of the rest of the app.
        'ui.table_thin_scrollbars' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        // The media table draws its row checkboxes and the select-all box. Off hides them
        // while they stay in the page, and Quick Select Mode shows them again.
        'ui.table_row_checkboxes' => ['type' => 'bool', 'category' => 'ui', 'default' => '0', 'store' => self::STORE_DB],
        // The media table sorts text by NaturalCollation, so a run of digits orders by its
        // value. Off by default, because it reads and sorts every row in scope rather than
        // streaming a sort index, which costs about half a second a page on a whole library.
        'ui.table_natural_sort' => ['type' => 'bool', 'category' => 'ui', 'default' => '0', 'store' => self::STORE_DB],

        // Media table rendering.
        //
        // Each key below turns off one part of the media table that costs rendering work
        // rather than showing information, so a slow machine can find the costly one. The
        // cell values stay the same either way.

        // Pinned columns. Off lets every column scroll with the rest.
        'ui.table_pinned_columns' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB, 'advanced' => true],
        'ui.defer_initial_table_load' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB, 'advanced' => true],
        'ui.check_file' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        'ui.check_file_auto_scan' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        // A bulk rename of more files than this asks for confirmation first.
        'ui.bulk_rename_confirm_threshold' => ['type' => 'int', 'category' => 'ui', 'default' => '100', 'store' => self::STORE_DB, 'min' => 1, 'max' => 10000],
        // The mode the bulk-rename dialog opens on. The dialog saves it on Apply.
        'ui.bulk_rename_last_mode' => ['type' => 'string', 'category' => 'ui', 'default' => 'current_name', 'store' => self::STORE_DB],
        // Whether the bulk-rename dialog renames each video's sidecars with it. The dialog saves it on Apply.
        'ui.bulk_rename_sidecars' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        // The Posters view's cards. The table's options menu writes it too.
        'ui.posters_card_size' => ['type' => 'string', 'category' => 'ui', 'default' => 'medium', 'store' => self::STORE_DB],
        'ui.default_filter_preset' => ['type' => 'string', 'category' => 'ui', 'default' => 'last_used', 'store' => self::STORE_DB],
        'ui.default_column_preset' => ['type' => 'string', 'category' => 'ui', 'default' => 'last_used', 'store' => self::STORE_DB],
        'ui.default_library' => ['type' => 'string', 'category' => 'ui', 'default' => 'last_used', 'store' => self::STORE_DB],
        'ui.multiple_library_selection' => ['type' => 'bool', 'category' => 'ui', 'default' => '0', 'store' => self::STORE_DB],
        'ui.default_style_presets' => ['type' => 'string', 'category' => 'ui', 'default' => 'last_used', 'store' => self::STORE_DB],
        // Which form a path is shown in. `server` is the stored form. `client` rewrites it
        // through Client Path Translation on Settings, Media Table, so it reads the way the
        // browsing machine sees it. It affects display alone, and every action still targets
        // the server path.
        'ui.path_display' => ['type' => 'string', 'category' => 'ui', 'default' => 'server', 'store' => self::STORE_DB],
        // Show the few mediainfo format names that are wrong or unusable under their common
        // names, so "UTF-8" reads as SRT and "MLP FBA" as TrueHD. It affects display alone.
        // The full list is in {@see \App\MediaInfo\Display\MediaInfoDisplayLabels}. Turn it
        // off to see mediainfo's own names.
        'ui.mediainfo_friendly_labels' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        // The types the top search box searches, such as movies, people and files, as a
        // comma-separated list. It remembers the last choice. An empty value means every
        // type is unchecked. The type names live in GeneralSearchTypeCatalog.
        // A new install leaves out episodes, tracks, and files, which add the most results.
        'ui.top_search_types' => ['type' => 'string', 'category' => 'ui', 'default' => 'movie,series,album,artist,person', 'store' => self::STORE_DB],
        // Video player.
        // What the preview player does when the browser cannot decode a file's video. See
        // docs/VIDEO_PREVIEW_PLAYBACK.md.
        //
        // `ask` offers to convert it and waits for an answer.
        // `always` converts without asking.
        // `never` never converts, and the file is reported unplayable in this browser.
        //
        // Converting is a live encode on the server for each viewer, for as long as they
        // watch, and on a NAS it can use the whole machine. That is why the default asks.
        'ui.player_video_transcode' => ['type' => 'string', 'category' => 'ui', 'default' => 'ask', 'store' => self::STORE_DB],
        // The volume the preview players open at, as a percentage. A browser that has been
        // given a volume remembers its own and ignores this.
        'ui.player_default_volume' => ['type' => 'int', 'category' => 'ui', 'default' => '50', 'store' => self::STORE_DB, 'min' => 0, 'max' => 100],
        // The largest size a converted video may be: `source`, `1080p`, `720p` or `480p`.
        // It is a cap, so a 480p file is never scaled up. A smaller size costs the server
        // far less, and on a small machine it can be the difference between smooth playback
        // and stalls.
        'ui.player_transcode_resolution' => ['type' => 'string', 'category' => 'ui', 'default' => 'source', 'store' => self::STORE_DB],
        // How a PGS or VobSub subtitle is drawn by default. `js` draws it in the browser at
        // no cost to the server. `burn_preview` at 480p and `burn_full` burn it into the
        // video on the server, which costs the same as a video conversion. Each browser can
        // switch its own, and this is where it starts.
        'ui.player_bitmap_subtitle_mode' => ['type' => 'string', 'category' => 'ui', 'default' => 'js', 'store' => self::STORE_DB],
        // Path Navigation.
        'path_nav.recent_paths_max' => ['type' => 'int', 'category' => 'path_nav', 'default' => '50', 'store' => self::STORE_DB, 'min' => 1, 'max' => 500, 'advanced' => true],
        'path_nav.favorites_max' => ['type' => 'int', 'category' => 'path_nav', 'default' => '50', 'store' => self::STORE_DB, 'min' => 1, 'max' => 500, 'advanced' => true],
        'path_nav.show_filter_chips' => ['type' => 'bool', 'category' => 'path_nav', 'default' => '1', 'store' => self::STORE_DB],
        // On by default, so the builders offer the shared presets from the start. On, the server asks presets.tabularr.com for its list and the presets a reader previews.
        'ui.online_presets' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        // Whether a preset menu draws a preset's description under its name. Automatic hides it
        // in the Style, Columns, and Filters menus of the Media page and shows it in every other
        // preset menu. App\Web\Config\PresetMenuDescriptions owns the values.
        'ui.preset_menu_descriptions' => ['type' => 'string', 'category' => 'ui', 'default' => 'automatic', 'store' => self::STORE_DB],
        // Filters. Each rule is in docs/MEDIA_CONTROL_REGISTRY.md "Places, lenses and view settings".
        // A jump to another folder or library keeps the filter preset, a lens chosen on purpose.
        'ui.jump_keeps_filter_preset' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        // A jump to another folder or library keeps the search text, a lens about one place.
        'ui.jump_keeps_search' => ['type' => 'bool', 'category' => 'ui', 'default' => '0', 'store' => self::STORE_DB],
        // A jump to another folder or library keeps the temporary filter, a lens about one place.
        'ui.jump_keeps_temp_filter' => ['type' => 'bool', 'category' => 'ui', 'default' => '0', 'store' => self::STORE_DB],
        // Opening a title keeps the filter preset. Off returns the table to No Preset.
        'ui.title_keeps_filter_preset' => ['type' => 'bool', 'category' => 'ui', 'default' => '0', 'store' => self::STORE_DB],
        // Opening a title keeps the temporary filter. Off clears it.
        'ui.title_keeps_temp_filter' => ['type' => 'bool', 'category' => 'ui', 'default' => '0', 'store' => self::STORE_DB],
        // A top search with text or a person or artist makes a jump to every library first.
        'ui.top_search_all_libraries' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
        // A tag from the path bar's Tags list makes a jump to every library first.
        'ui.tags_all_libraries' => ['type' => 'bool', 'category' => 'ui', 'default' => '1', 'store' => self::STORE_DB],
    ];

    /**
     * The tasks, scheduling, history, the trash, backups, connections, libraries, metadata,
     * security, development, script tasks, and updates.
     */
    private const array TASKS_THROUGH_UPDATES_SETTINGS = [
        // Tasks.
        // Automatic scales with the CPU count between {@see MEDIAINFO_WORKERS_AUTO_MIN} and
        // {@see MEDIAINFO_WORKERS_AUTO_MAX}.
        'mediainfo_workers' => ['type' => 'int', 'category' => 'tasks', 'default' => self::AUTO, 'store' => self::STORE_FILE, 'min' => 1, 'max' => 32, 'auto' => true, 'advanced' => true],
        // The most memory each process may use to cache the library database. Every process
        // that opens the library has its own cache. It is store=file because it is applied
        // while opening the database.
        //
        // Automatic is {@see LIBRARY_CACHE_AUTO_MB} on every machine. Raise it when the
        // database is too large for the operating system to keep in memory.
        'library_cache_size_mb' => ['type' => 'int', 'category' => 'database', 'default' => self::AUTO, 'store' => self::STORE_FILE, 'min' => 8, 'max' => 4096, 'auto' => true, 'advanced' => true],
        // How many tasks run at once, of every kind. Automatic is one per CPU core, held
        // between {@see TASK_WORKERS_AUTO_MIN} and {@see TASK_WORKERS_AUTO_MAX}, and fewer
        // when the memory holds fewer. It is store=file because an int key in app_settings
        // is cast on read and cannot hold the Automatic word.
        'tasks.max_parallel_workers' => ['type' => 'int', 'category' => 'tasks', 'default' => self::AUTO, 'store' => self::STORE_FILE, 'min' => 1, 'max' => 64, 'auto' => true, 'advanced' => true],
        'tasks.default_check_file_use' => ['type' => 'bool', 'category' => 'tasks', 'default' => '1', 'store' => self::STORE_DB],
        'tasks.file_use.mtime_enabled' => ['type' => 'bool', 'category' => 'tasks', 'default' => '1', 'store' => self::STORE_DB],
        'tasks.file_use.completeness_enabled' => ['type' => 'bool', 'category' => 'tasks', 'default' => '1', 'store' => self::STORE_DB],
        'tasks.file_use.encoder_sibling_enabled' => ['type' => 'bool', 'category' => 'tasks', 'default' => '0', 'store' => self::STORE_DB],
        'tasks.file_use.encoder_sibling_prefix' => ['type' => 'string', 'category' => 'tasks', 'default' => '.', 'store' => self::STORE_DB],
        'tasks.file_use.processing_scope' => ['type' => 'string', 'category' => 'tasks', 'default' => 'queued', 'store' => self::STORE_DB],
        'tasks.file_use.playback_enabled' => ['type' => 'bool', 'category' => 'tasks', 'default' => '1', 'store' => self::STORE_DB],
        'tasks.default_skip_processed' => ['type' => 'bool', 'category' => 'tasks', 'default' => '1', 'store' => self::STORE_DB],
        // Whether a title a task changed is then renamed to the names Sonarr or Radarr
        // suggests. Off, because a rename is a second change the user did not make. See
        // docs/MEDIA_MANAGERS.md "Rescan and rename".
        'tasks.default_rename_in_media_manager' => ['type' => 'bool', 'category' => 'tasks', 'default' => '0', 'store' => self::STORE_DB],
        // What a verified output does, a FinishedOutput value: install at once, always wait in
        // Staged Files for review, or wait only when the task is unsure of it. A task may
        // declare its own value, as Split Multi-Episode Files declares Always Wait. See
        // docs/TASK_ENGINE.md "Staged output".
        'tasks.default_finished_output' => ['type' => 'string', 'category' => 'tasks', 'default' => 'install', 'store' => self::STORE_DB],
        // The strings every clean of a subtitle keeps or removes, one per line, which the run's
        // own Strings to Keep and Strings to Remove join. See SavedCleaningStrings.
        'subtitles.strings_to_keep' => ['type' => 'string', 'category' => 'tasks', 'default' => '', 'store' => self::STORE_DB],
        'subtitles.strings_to_remove' => ['type' => 'string', 'category' => 'tasks', 'default' => '', 'store' => self::STORE_DB],
        'tasks.default_delay_seconds' => ['type' => 'int', 'category' => 'tasks', 'default' => '0', 'store' => self::STORE_DB, 'min' => 0, 'max' => 3600, 'advanced' => true],
        'tasks.default_file_time_limit_seconds' => ['type' => 'int', 'category' => 'tasks', 'default' => '3600', 'store' => self::STORE_DB, 'min' => 0, 'max' => 604800, 'advanced' => true],
        'tasks.default_run_time_limit_seconds' => ['type' => 'int', 'category' => 'tasks', 'default' => '0', 'store' => self::STORE_DB, 'min' => 0, 'max' => 604800, 'advanced' => true],
        'tasks.file_lock_timeout_seconds' => ['type' => 'int', 'category' => 'tasks', 'default' => '900', 'store' => self::STORE_DB, 'min' => 30, 'max' => 86400, 'advanced' => true],
        // What an in-place edit does to a file with other hard links, a HardLinkPolicy value:
        // edit a copy, skip the file, or edit every name. See docs/FILE_USE.md "Hard-linked files".
        'tasks.hard_link_policy' => ['type' => 'string', 'category' => 'tasks', 'default' => 'copy', 'store' => self::STORE_DB],
        // Warn in the topbar and on Settings, Status when a task fails or finishes with
        // errors and the run is unreviewed. Dismissing a warning hides it until a newer job fails.
        'tasks.alert_on_failure' => ['type' => 'bool', 'category' => 'tasks', 'default' => '1', 'store' => self::STORE_DB],
        // What dismissing that warning does to the runs it counts, a HealthDismissReview value:
        // ask in a dialog, mark them reviewed, or keep them unreviewed.
        'tasks.health_dismiss_review' => ['type' => 'string', 'category' => 'tasks', 'default' => 'ask', 'store' => self::STORE_DB],
        // Whether Metadata Matches, the Order tab, and notifications show the files a media server
        // shows as another episode, and those it matched to none. See ShownEpisodeKind.
        'episode_guard.another_episode' => ['type' => 'bool', 'category' => 'library', 'default' => '1', 'store' => self::STORE_DB],
        'episode_guard.not_matched' => ['type' => 'bool', 'category' => 'library', 'default' => '1', 'store' => self::STORE_DB],
        // Whether the guard judges a special whose match is sure as it judges a regular episode, so
        // a media server that shows it as another episode marks it. Off marks no special. See
        // EpisodeGuard::SPECIALS_SETTING.
        'episode_guard.specials' => ['type' => 'bool', 'category' => 'library', 'default' => '0', 'store' => self::STORE_DB],
        // Scheduling.
        // Whether a schedule missed while the app was down runs once after startup, so an
        // install that is off overnight still gets its backup. Off skips the missed run. The
        // make-up run waits {@see self::SCHEDULE_MISSED_CATCHUP_DELAY_SECONDS} and is
        // dropped when the next regular run is close.
        'schedules.run_missed_on_startup' => ['type' => 'bool', 'category' => 'tasks', 'default' => '1', 'store' => self::STORE_DB],
        // The shortest interval a schedule may be saved with, in minutes, so a task cannot
        // pile up behind itself. An existing schedule below it keeps running until edited.
        'schedules.minimum_interval_minutes' => ['type' => 'int', 'category' => 'tasks', 'default' => '15', 'store' => self::STORE_DB, 'min' => 1, 'max' => 1440],
        // A version tag added to the name of a file a task rewrites. Off by default, so a
        // new install renames nothing. The enable flag is the default for the task option
        // `rename` (see Config::MASTER_DEFAULT_SETTINGS). The prefix defaults to
        // {@see \App\Core\AppVersion::INITIALS}.
        'tasks.version_tag.enabled' => ['type' => 'bool', 'category' => 'tasks', 'default' => '0', 'store' => self::STORE_DB],
        'tasks.version_tag.prefix' => ['type' => 'string', 'category' => 'tasks', 'default' => \App\Core\AppVersion::INITIALS, 'store' => self::STORE_DB],
        'tasks.version_tag.wrap' => ['type' => 'string', 'category' => 'tasks', 'default' => 'automatic', 'store' => self::STORE_DB],
        'tasks.version_tag.placement' => ['type' => 'string', 'category' => 'tasks', 'default' => 'automatic', 'store' => self::STORE_DB],
        'tasks.version_tag.servarr_format_count' => ['type' => 'int', 'category' => 'tasks', 'default' => '10', 'store' => self::STORE_DB, 'min' => 1, 'max' => 20, 'advanced' => true],
        // History Retention & Pruning.
        // `tasks.prune.*` removes each run's file lists and logs from runtime.db. The
        // skipped and unchanged files go after `noop_age_days`, and everything else after
        // `age_days`, which is no shorter. `jobs.prune.*` removes the job rows themselves
        // and must keep them longer. The per-file history in media_file_events and
        // task_processed_files is never pruned.
        'tasks.prune.enabled' => ['type' => 'bool', 'category' => 'tasks', 'default' => '1', 'store' => self::STORE_DB],
        'tasks.prune.age_days' => ['type' => 'int', 'category' => 'tasks', 'default' => '30', 'store' => self::STORE_DB, 'min' => 1, 'max' => 365],
        'tasks.prune.noop_age_days' => ['type' => 'int', 'category' => 'tasks', 'default' => '30', 'store' => self::STORE_DB, 'min' => 1, 'max' => 365],
        'jobs.prune.enabled' => ['type' => 'bool', 'category' => 'tasks', 'default' => '1', 'store' => self::STORE_DB],
        'jobs.prune.age_days' => ['type' => 'int', 'category' => 'tasks', 'default' => '90', 'store' => self::STORE_DB, 'min' => 1, 'max' => 3650],
        // Trash.
        // Off by default, where zero disables it. Trash is the undo for destructive work, so
        // nothing is deleted from it unless the user asks.
        //
        // Retention deletes only files this app's own trash records name, and never walks
        // the trash directory, which Sonarr, Radarr and users may also keep files in.
        'tasks.trash.retention_days' => ['type' => 'int', 'category' => 'tasks', 'default' => '0', 'store' => self::STORE_DB, 'min' => 0, 'max' => 3650],
        // How many days a replaced version keeps its curated MediaInfo in
        // media_file_snapshots, so it can be compared after its trash copy is gone. Zero
        // keeps none, unlike trash retention, where zero keeps forever. About 0.8 KB a version.
        'history.mediainfo_retention_days' => ['type' => 'int', 'category' => 'tasks', 'default' => '90', 'store' => self::STORE_DB, 'min' => 0, 'max' => 3650],
        // Warn on the health page and in the topbar once the trash directory passes this
        // size. Clean Up Tabularr Data measures it. 0 turns it off.
        // Set once Clean Up Tabularr Data has read every trash copy `media_file_events` names, with every
        // trash root reachable. A backup of the database from before it runs the pass again.
        'trash.event_copies_adopted' => ['type' => 'bool', 'category' => 'tasks', 'default' => '0', 'store' => self::STORE_DB],
        'tasks.trash.size_warning_gb' => ['type' => 'int', 'category' => 'tasks', 'default' => '0', 'store' => self::STORE_DB, 'min' => 0, 'max' => 1000000],
        // Warn once outputs waiting in Staged Files pass this size. 0 turns it off.
        'tasks.staged.size_warning_gb' => ['type' => 'int', 'category' => 'tasks', 'default' => '0', 'store' => self::STORE_DB, 'min' => 0, 'max' => 1000000],
        // Backups.
        'db_backup_dir' => ['type' => 'string', 'category' => 'backups', 'default' => '', 'store' => self::STORE_FILE],
        'backups.retention_count' => ['type' => 'int', 'category' => 'backups', 'default' => '4', 'store' => self::STORE_DB, 'min' => 0, 'max' => 100],
        'backups.auto_backup_before_restore' => ['type' => 'bool', 'category' => 'backups', 'default' => '1', 'store' => self::STORE_DB],
        // Gzip each backup, as Sonarr and Radarr do. A restore decompresses on its own, and
        // if compression fails the plain .db is kept. Turn it off when the backup directory
        // is on a filesystem that already compresses.
        'backups.compress' => ['type' => 'bool', 'category' => 'backups', 'default' => '1', 'store' => self::STORE_DB],
        // Writes the library list right after each Back Up Database, on its schedule.
        // Off on a new install, because the export adds about 30 MB to each backup run.
        'backups.export_library_list' => ['type' => 'bool', 'category' => 'backups', 'default' => '0', 'store' => self::STORE_DB],
        // Where library lists go. Blank uses `library-lists` under the data root, which a
        // failure of the data disk takes with the database.
        'library_list_dir' => ['type' => 'string', 'category' => 'backups', 'default' => '', 'store' => self::STORE_FILE],
        // Older library lists are deleted once this many exist, the oldest first. 0 keeps every one.
        'backups.library_list_retention_count' => ['type' => 'int', 'category' => 'backups', 'default' => '14', 'store' => self::STORE_DB, 'min' => 0, 'max' => 365],
        // Connections.
        'tdarr_cache_ttl' => ['type' => 'int', 'category' => 'connections', 'default' => '3600', 'store' => self::STORE_FILE],
        // Libraries.
        // Skip a dot file below a library root and a dot folder inside a title, such as
        // `.DS_Store` or `.actors`. A dot-named title such as `.hack SIGN` is kept, as
        // {@see \App\Library\Exclusions\HiddenPathRule} says. The default must match
        // {@see \App\Config\CliOptions}.
        'skip_hidden' => ['type' => 'bool', 'category' => 'library', 'default' => '1', 'store' => self::STORE_FILE],
        // The New Subtitles section of the Scanning settings page, which decides which subtitles
        // wait on the New Subtitles page for a check of their sync. List New Subtitles is on by
        // default. Languages to List holds two-letter codes joined by commas, English by default,
        // and a subtitle that names no language is listed while List Subtitles with No Language
        // is on. List Embedded Subtitles is off by default, because the subtitle tracks inside a
        // downloaded video nearly always match it. See SubtitleChecks::settings().
        'new_subtitles.enabled' => ['type' => 'bool', 'category' => 'library', 'default' => '1', 'store' => self::STORE_DB],
        'new_subtitles.languages' => ['type' => 'string', 'category' => 'library', 'default' => 'en', 'store' => self::STORE_DB],
        'new_subtitles.list_no_language' => ['type' => 'bool', 'category' => 'library', 'default' => '1', 'store' => self::STORE_DB],
        'new_subtitles.list_embedded' => ['type' => 'bool', 'category' => 'library', 'default' => '0', 'store' => self::STORE_DB],
        // The Sync to Audio section of the Scanning settings page. Check New Subtitles Against
        // the Speech is a {@see \App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting}
        // value, For Every New Subtitle by default, which checks every subtitle New Subtitles lists,
        // whatever its timing check found, in Read Audio for Subtitle Checks and never during a
        // scan. A check only finds a change. The two Bazarr keys decide whether a
        // subtitle Bazarr downloads is checked, on by default, and whether its sync is written
        // with no person to look at it first, off by default. See SpeechChecks.
        'speech_sync.new_subtitles' => ['type' => 'string', 'category' => 'library', 'default' => 'every', 'store' => self::STORE_DB],
        'speech_sync.bazarr_check' => ['type' => 'bool', 'category' => 'library', 'default' => '1', 'store' => self::STORE_DB],
        'speech_sync.bazarr_write' => ['type' => 'bool', 'category' => 'library', 'default' => '0', 'store' => self::STORE_DB],
        // Audio Reading Retention is how many days a video's speech profile, which the settings
        // page calls its audio reading, is kept after a subtitle sync last used it, and Most Space
        // for Audio Readings is the most megabytes all of them may take in runtime.db, past which
        // the least recently used go first. A profile takes about 255 KB for each hour of
        // video and is read again when it is needed after it went. See SpeechProfileStore::prune().
        'speech_profiles.keep_days' => ['type' => 'int', 'category' => 'library', 'default' => '90', 'store' => self::STORE_DB, 'min' => 1, 'max' => 3650, 'advanced' => true],
        'speech_profiles.max_mb' => ['type' => 'int', 'category' => 'library', 'default' => '1024', 'store' => self::STORE_DB, 'min' => 16, 'max' => 102400, 'advanced' => true],
        // Whether a library scan reads the MediaInfo of the files it finds. Off, every library
        // scan, Scan & Update and the folder watcher's included, reads everything else a new
        // file needs and leaves its MediaInfo for Read Missing MediaInfo or the next scan with
        // the setting on, which is for testing and for libraries on disks that read slowly. See
        // App\Library\Scanner\ScanMediaInfoSwitch and docs/LIBRARY_SCAN_CONTRACT.md.
        'scan.read_mediainfo' => ['type' => 'bool', 'category' => 'library', 'default' => '1', 'store' => self::STORE_DB, 'advanced' => true],
        // When a file's Detailed MediaInfo is read, a {@see \App\MediaInfo\DetailedMediaInfoMode}
        // value: Automatic, by a scan that finds up to 100 new files and otherwise by the task
        // Read Detailed MediaInfo after a fast scan, never, or by every scan itself.
        'scan.detailed_mediainfo' => ['type' => 'string', 'category' => 'library', 'default' => 'auto', 'store' => self::STORE_DB],
        // Fetch Sonarr, Radarr and media-server details during a scan in parallel with
        // reading mediainfo, rather than after it. This shortens a repeat Scan and Update
        // considerably. Off runs them one after another. See
        // docs/LIBRARY_SCAN_CONTRACT.md "Running phases in parallel".
        'scan.parallel_enrichment' => ['type' => 'bool', 'category' => 'library', 'default' => '1', 'store' => self::STORE_DB, 'advanced' => true],
        // How many of those lookups run at once, each in its own process. A metadata
        // provider's lane starts beside them and is not counted. Automatic fits as many as the
        // memory available when they start allows once the provider lanes have their share,
        // from {@see SCAN_LANES_AUTO_MEMORY_PER_LANE_MB}. It is store=file because an int key
        // on Automatic cannot be database-backed.
        'scan.parallel_enrichment_processes' => ['type' => 'int', 'category' => 'library', 'default' => self::AUTO, 'store' => self::STORE_FILE, 'min' => 1, 'max' => 16, 'auto' => true, 'advanced' => true],
        // Scan exclusions.
        // Two decisions each take three keys: whether a file is indexed at all, and whether
        // it is enriched with metadata. Each has an only-extensions list, an
        // exclude-extensions list and an exclude-patterns list.
        //
        // An `ignore_*` match is never indexed. A `no_enrich_*` match is indexed and visible,
        // and never gets mediainfo, Servarr or media-server details. An extension list
        // accepts an `@group` from the extension groups on the same page. A pattern list
        // takes one glob per line, described in {@see \App\Library\Exclusions\GlobPattern}.
        //
        // An empty only-list allows every extension. A non-empty one excludes a file with no
        // extension. The stored key names keep the word `exclude` that the UI no longer
        // uses. See docs/LIBRARY_EXCLUSIONS.md.
        'library.index.only_extensions' => ['type' => 'string', 'category' => 'library', 'default' => '', 'store' => self::STORE_DB],
        'library.exclude.ignore_extensions' => ['type' => 'string', 'category' => 'library', 'default' => '', 'store' => self::STORE_DB],
        'library.exclude.ignore_patterns' => ['type' => 'string', 'category' => 'library', 'default' => '', 'store' => self::STORE_DB],
        // Only audio, video and disc image files are enriched by default, because mediainfo
        // and Servarr have nothing to say about a .nfo, a poster or a .txt. Other files are
        // still indexed. A disc image is a movie or episode file to every media manager and
        // media server. Each `@group` follows the user's own extension groups.
        'library.enrich.only_extensions' => ['type' => 'string', 'category' => 'library', 'default' => '@audio, @video, @disc', 'store' => self::STORE_DB],
        'library.exclude.no_enrich_extensions' => ['type' => 'string', 'category' => 'library', 'default' => '', 'store' => self::STORE_DB],
        'library.exclude.no_enrich_patterns' => ['type' => 'string', 'category' => 'library', 'default' => '', 'store' => self::STORE_DB],
        // How long a watched folder must stay quiet before a scan is queued. The watcher
        // re-reads it, so a change needs no restart.
        //
        // The default is concatenated onto '' because a `(string)` cast in a constant
        // expression needs PHP 8.5, and on 8.3 or 8.4 the whole app would fail to load.
        'library.watch_debounce_seconds' => ['type' => 'int', 'category' => 'library', 'default' => '' . self::WATCH_DEBOUNCE_SECONDS, 'store' => self::STORE_DB, 'min' => 1, 'max' => 300, 'advanced' => true],
        // The share of the library, in percent, that a scan or the startup config check may
        // mark as removed before it stops and asks. A wrong config.json or an unmounted
        // share can otherwise make the whole library look deleted at once. An automatic scan
        // counts what automatic scans marked missing in the last day with its own.
        //
        // 50 still allows removing one whole library, which is a routine edit. 100 turns the
        // guard off. A removal saved on the Settings page is never held.
        // See docs/LIBRARY_BULK_DELETION_GUARD.md.
        'library.bulk_delete_guard_percent' => ['type' => 'int', 'category' => 'library', 'default' => '50', 'store' => self::STORE_DB, 'min' => 1, 'max' => 100, 'advanced' => true],
        // The shortest gap between two scan requests sent to one media server, in
        // milliseconds. 0 sends them back to back. Sonarr and Radarr queue their own
        // rescans and are not affected. See docs/MEDIA_SERVERS.md "Scan requests".
        //
        // Every task notifying that server waits its turn, so the ceiling is 10 seconds.
        'library.media_server_notify_gap_ms' => ['type' => 'int', 'category' => 'library', 'default' => '1000', 'store' => self::STORE_DB, 'min' => 0, 'max' => 10000, 'advanced' => true],
        // Whether a library path added from now on reads its NFO files. Setup's Connections step
        // and the New Library Paths section of Settings → Scanning set it, and Setup's Libraries
        // step and Add Library Path start a new path from it. A
        // path keeps its own read_nfo once added, so a change here leaves every existing path alone.
        'library.new_paths_read_nfo' => ['type' => 'bool', 'category' => 'library', 'default' => '0', 'store' => self::STORE_DB],
        // Whether Tabularr may write, fill, replace, or delete an NFO file. Off, it only reads them, and
        // Write NFO Files refuses to start. Read through App\Core\Files\NfoWriteGate, which every such
        // change asks. See docs/NFO_FILES.md "The write switch".
        'library.allow_nfo_writing' => ['type' => 'bool', 'category' => 'library', 'default' => '1', 'store' => self::STORE_DB],
        // The Naming Formats on Settings, File Naming, each the twin of a Sonarr or Radarr setting
        // and named by App\Config\Model\NamingFormat, which holds each default. Each has its own
        // source, `automatic` while Tabularr copies it from Sonarr or Radarr and `manual` once a
        // person typed it, so typing one does not stop the others refreshing. An empty Standard
        // format means no layout for the version tag and Long Name Handling.
        'library.sonarr_episode_filename_layout' => ['type' => 'string', 'category' => 'library', 'default' => '', 'store' => self::STORE_DB],
        'library.radarr_movie_filename_layout' => ['type' => 'string', 'category' => 'library', 'default' => '', 'store' => self::STORE_DB],
        'library.sonarr_layout_source' => ['type' => 'string', 'category' => 'library', 'default' => 'automatic', 'store' => self::STORE_DB],
        'library.radarr_layout_source' => ['type' => 'string', 'category' => 'library', 'default' => 'automatic', 'store' => self::STORE_DB],
        'library.sonarr_daily_episode_format' => ['type' => 'string', 'category' => 'library', 'default' => NamingFormat::TRASH_DAILY, 'store' => self::STORE_DB],
        'library.sonarr_daily_episode_format_source' => ['type' => 'string', 'category' => 'library', 'default' => 'automatic', 'store' => self::STORE_DB],
        'library.sonarr_anime_episode_format' => ['type' => 'string', 'category' => 'library', 'default' => NamingFormat::TRASH_ANIME, 'store' => self::STORE_DB],
        'library.sonarr_anime_episode_format_source' => ['type' => 'string', 'category' => 'library', 'default' => 'automatic', 'store' => self::STORE_DB],
        'library.sonarr_series_folder_format' => ['type' => 'string', 'category' => 'library', 'default' => NamingFormat::TRASH_SERIES_FOLDER, 'store' => self::STORE_DB],
        'library.sonarr_series_folder_format_source' => ['type' => 'string', 'category' => 'library', 'default' => 'automatic', 'store' => self::STORE_DB],
        'library.sonarr_season_folder_format' => ['type' => 'string', 'category' => 'library', 'default' => NamingFormat::TRASH_SEASON_FOLDER, 'store' => self::STORE_DB],
        'library.sonarr_season_folder_format_source' => ['type' => 'string', 'category' => 'library', 'default' => 'automatic', 'store' => self::STORE_DB],
        'library.radarr_movie_folder_format' => ['type' => 'string', 'category' => 'library', 'default' => NamingFormat::TRASH_MOVIE_FOLDER, 'store' => self::STORE_DB],
        'library.radarr_movie_folder_format_source' => ['type' => 'string', 'category' => 'library', 'default' => 'automatic', 'store' => self::STORE_DB],
        // What a task does with a file name it produces past the name limit, or past the Windows
        // path limit under fit_windows_paths. Automatic fits Windows paths on a Windows host and
        // file names on every other host. Read through App\Core\Files\LongNamePolicy.
        'library.long_names' => ['type' => 'string', 'category' => 'library', 'default' => self::AUTO, 'store' => self::STORE_DB, 'auto' => true],
        // The client path length fit_windows_paths fits to. MAX_PATH less its terminating NUL,
        // raised for clients with long-path support.
        'library.windows_path_limit' => ['type' => 'int', 'category' => 'library', 'default' => '' . \App\Core\Process\WindowsLongPath::MAX_USABLE_LENGTH, 'store' => self::STORE_DB, 'min' => 64, 'max' => 32767],
        // Metadata.
        // The order metadata sources are trusted in, first wins. It has its own drag-to-order
        // editor and save route, so it must not appear in any settings page's key list. A fresh
        // database stores this value. A media server it omits ranks after the listed media
        // servers through MetadataSourcePrecedence::complete(), so a new type needs no edit here.
        'metadata.source_precedence' => ['type' => 'json', 'category' => 'metadata', 'default' => '["servarr","nfo","plex","jellyfin","emby","mediainfo"]', 'store' => self::STORE_DB],
        // A field's own source order, which overrides the one above for that field alone. It
        // shares the priority list's editor and save route. The metadata providers lead for
        // Original Language, because Sonarr reports English for a language it cannot map, and
        // follow every other source for the ids, so a provider never outvotes the id it was
        // found by. TMDB follows the media managers for Release Date, so a movie Radarr gives
        // no premiere takes TMDB's date before a media server's. NFO files follow the media servers
        // for the ids, so a wrong file never moves an id a server gave. Collection leaves the media
        // servers out, after the mark, because a collection there is often a list someone made, and
        // takes an NFO file's set only where Radarr and TMDB name none.
        // MetadataSourcePrecedence completes each order as it does the one above.
        'metadata.field_precedence' => ['type' => 'json', 'category' => 'metadata', 'default' => '{"release_date":["servarr","nfo","themoviedb","plex","jellyfin","emby","thetvdb","mediainfo"],"original_language":["themoviedb","thetvdb"],"tvdb_id":["servarr","plex","jellyfin","emby","nfo","mediainfo","themoviedb","thetvdb"],"tmdb_id":["servarr","plex","jellyfin","emby","nfo","mediainfo","themoviedb","thetvdb"],"imdb_id":["servarr","plex","jellyfin","emby","nfo","mediainfo","themoviedb","thetvdb"],"tvmaze_id":["servarr","plex","jellyfin","emby","nfo","themoviedb","thetvdb","mediainfo"],"collection":["servarr","themoviedb","nfo","mediainfo","-","plex","jellyfin","emby"]}', 'store' => self::STORE_DB],
        // The language a metadata provider answers titles in, as a language tag.
        'metadata.provider_language' => ['type' => 'string', 'category' => 'metadata', 'default' => 'en-US', 'store' => self::STORE_DB],
        // The country whose certification a metadata provider reports, as an ISO 3166-1 code.
        'metadata.certification_country' => ['type' => 'string', 'category' => 'metadata', 'default' => 'US', 'store' => self::STORE_DB],
        // Whether the merged title of a movie or a series is the one it was released under.
        'metadata.use_original_title' => ['type' => 'bool', 'category' => 'metadata', 'default' => '0', 'store' => self::STORE_DB],
        // The metadata providers a movie and a series must be matched on, named by the id scheme
        // each provider stands on, `tmdb` or `tvdb`, or `both`, read through RequiredProviders.
        // Metadata Matches and its top bar count ask only about these, and the Missing views list
        // every title any provider lacks.
        'metadata.required_movie_providers' => ['type' => 'string', 'category' => 'metadata', 'default' => 'tmdb', 'store' => self::STORE_DB],
        'metadata.required_series_providers' => ['type' => 'string', 'category' => 'metadata', 'default' => 'tvdb', 'store' => self::STORE_DB],
        // Whether a metadata provider pass searches TheTVDB and TMDB by a folder's name and year
        // for a title no source names an id for, read through MetadataProviderMatching. While it
        // is off no pass searches, Metadata Matches lists nothing to confirm, and the top bar and
        // its Pages menu leave Metadata Matches out.
        'metadata.match_titles' => ['type' => 'bool', 'category' => 'metadata', 'default' => '1', 'store' => self::STORE_DB],
        // Security.
        // The sign-in policy lives in config.json, so someone locked out can edit one value
        // there to get back in. The password itself lives in the `users` table, so it never
        // leaves in a settings export.
        //
        // Sign-in starts off, and the Security page prompts until it is turned on.
        'security_authentication_method' => ['type' => 'string', 'category' => 'security', 'default' => 'none', 'store' => self::STORE_FILE],
        'security_authentication_required' => ['type' => 'string', 'category' => 'security', 'default' => 'enabled', 'store' => self::STORE_FILE],
        // The comma-separated address ranges of reverse proxies whose X-Forwarded-For header
        // is trusted. Without one, a proxy in front of the app would make every visitor look
        // local. See docs/SECURITY.md.
        'security_trusted_proxies' => ['type' => 'string', 'category' => 'security', 'default' => '', 'store' => self::STORE_FILE],
        // Which networks the app serves, `local_only` or `anywhere`. Anywhere serves a browser
        // outside the local network only while a password is set. See docs/SECURITY.md
        // "Network access".
        'security_network_access' => ['type' => 'string', 'category' => 'security', 'default' => 'local_only', 'store' => self::STORE_FILE],
        // Comma-separated CIDR blocks that count as local for Network Access alone, such as a
        // Tailscale range. They never skip the password.
        'security_allowed_networks' => ['type' => 'string', 'category' => 'security', 'default' => '', 'store' => self::STORE_FILE],
        // Comma-separated web origins, such as `https://tools.example.com`, whose pages may
        // call /api/v1 from a browser with an API token. Empty allows none. See docs/SECURITY.md
        // "Browser access to the API".
        'security_api_allowed_origins' => ['type' => 'string', 'category' => 'security', 'default' => '', 'store' => self::STORE_FILE],
        // Comma-separated host names the app answers to beside its addresses, its computer's
        // names and Tabularr Address. A request under any other name is refused. See docs/SECURITY.md
        // "Host names".
        'security_allowed_host_names' => ['type' => 'string', 'category' => 'security', 'default' => '', 'store' => self::STORE_FILE],
        'security_certificate_validation' => ['type' => 'string', 'category' => 'security', 'default' => 'enabled', 'store' => self::STORE_FILE],
        // Whether a new install asks for a claim code before it serves anyone. It is off, so the
        // first person who opens a new install sets up its sign-in in Setup. It has no settings
        // editor, because it is decided before the first start, through the environment variable
        // that {@see \App\Config\Deployment\ClaimCodeSwitch} reads, and bin/provision.php stores
        // it here while a code waits to be entered.
        'security_claim_code' => ['type' => 'bool', 'category' => 'security', 'default' => '0', 'store' => self::STORE_FILE, 'internal' => true],
        // Web server (Caddyfile).
        // These configure the web server rather than the app, through
        // {@see \App\Config\Deployment\CaddyfileRenderer}. Saving one changes nothing in the
        // running server, and the next start applies it, because every supervisor renders the
        // Caddyfile before each launch, a restart from the power menu included. The Web Server
        // section of Settings, General says what the running server keeps until then, through
        // {@see \App\Config\Deployment\StartedWebServerSize}.
        //
        // Worker mode off makes each request about five times slower, and keeps nothing in
        // memory between requests.
        'server.worker_mode' => ['type' => 'bool', 'category' => 'server', 'default' => '1', 'store' => self::STORE_FILE],
        // The pages and actions the app answers at once. Each worker holds a SQLite connection
        // and page cache of its own. An environment variable wins over it and over the threads,
        // through {@see \App\Config\Deployment\WebServerSize}.
        'server.worker_count' => ['type' => 'int', 'category' => 'server', 'default' => '2', 'store' => self::STORE_FILE, 'min' => 1, 'max' => 32, 'advanced' => true],
        // The PHP threads beside the workers. They answer every page while worker mode is off,
        // and none while it is on.
        'server.php_threads' => ['type' => 'int', 'category' => 'server', 'default' => '4', 'store' => self::STORE_FILE, 'min' => 2, 'max' => 64, 'advanced' => true],
        'server.memory_limit_mb' => ['type' => 'int', 'category' => 'server', 'default' => '256', 'store' => self::STORE_FILE, 'min' => 64, 'max' => 8192],
        'server.max_execution_time' => ['type' => 'int', 'category' => 'server', 'default' => '300', 'store' => self::STORE_FILE, 'min' => 30, 'max' => 3600],
        // The port the app listens on. The Mercure hub is served by the same Caddy site, so the
        // app publishes its live updates to this port too, and changing it is the one edit.
        'server.port' => ['type' => 'int', 'category' => 'server', 'default' => '7676', 'store' => self::STORE_FILE, 'min' => 1, 'max' => 65535],
        // Which devices reach a Desktop install: `this_computer` binds loopback alone, and
        // `network` every interface. It applies to the Windows Desktop shape and the Mac
        // app's launch agent only, and bin/provision.php decides it once for an upgrade.
        // Network is refused while any visitor from the network could skip sign-in.
        // {@see \App\Config\Deployment\ListenScope} owns the values. It takes effect at
        // the next start, because it is a Caddyfile input.
        'server.listen' => ['type' => 'string', 'category' => 'server', 'default' => 'this_computer', 'store' => self::STORE_FILE],
        // The address people open the app at, which a chat notification links to. Blank
        // leaves the link out. {@see \App\Core\AppAddress} reads and checks it, and Settings →
        // General shows it under This Install.
        //
        // It is store=file because it names this install, so a settings bundle or a database
        // restore from another install never points the links there. Read it with
        // `fileSettingString()`.
        'server.app_address' => ['type' => 'string', 'category' => 'server', 'default' => '', 'store' => self::STORE_FILE],
        // The Tabularr Metadata Provider answers Plex at its address, which asks for no sign-in. It is store=file and
        // travels with no settings file and no restore, so only a person on this install turns it on.
        'plex_provider.enabled' => ['type' => 'bool', 'category' => 'connections', 'default' => '0', 'store' => self::STORE_FILE],
        // Tabularr's own address as Plex reaches it, such as http://192.168.1.10:7676, which the
        // provider's address starts with. Empty means the address the Metadata page was opened at.
        // It is store=file because it names this install, as server.app_address does, so a settings
        // file or a restore from another install never points Plex there.
        'plex_provider.host' => ['type' => 'string', 'category' => 'connections', 'default' => '', 'store' => self::STORE_FILE, 'advanced' => true],
        // Reload the app when a source file changes. It needs libwatcher-c, a separate DLL
        // on Windows that antivirus often quarantines, after which FrankenPHP fails to start
        // with no clear message. Turn it on for development only.
        'server.worker_watch' => ['type' => 'bool', 'category' => 'server', 'default' => '0', 'store' => self::STORE_FILE],
        // The path to each external tool. Empty finds it on the system PATH. Set one when a
        // Windows service cannot see a tool installed after it started, or to pick a
        // specific build, such as an ffmpeg with NVENC.
        //
        // Read them through App\Core\Process\ToolPathResolver, which quotes them correctly.
        'tools.ffmpeg_path' => ['type' => 'string', 'category' => 'server', 'default' => '', 'store' => self::STORE_FILE, 'advanced' => true],
        'tools.ffprobe_path' => ['type' => 'string', 'category' => 'server', 'default' => '', 'store' => self::STORE_FILE, 'advanced' => true],
        'tools.mediainfo_path' => ['type' => 'string', 'category' => 'server', 'default' => '', 'store' => self::STORE_FILE, 'advanced' => true],
        'tools.mkvmerge_path' => ['type' => 'string', 'category' => 'server', 'default' => '', 'store' => self::STORE_FILE, 'advanced' => true],
        'tools.mkvextract_path' => ['type' => 'string', 'category' => 'server', 'default' => '', 'store' => self::STORE_FILE, 'advanced' => true],
        'tools.mkvpropedit_path' => ['type' => 'string', 'category' => 'server', 'default' => '', 'store' => self::STORE_FILE, 'advanced' => true],
        'tools.dovi_tool_path' => ['type' => 'string', 'category' => 'server', 'default' => '', 'store' => self::STORE_FILE, 'advanced' => true],
        'tools.tesseract_path' => ['type' => 'string', 'category' => 'server', 'default' => '', 'store' => self::STORE_FILE, 'advanced' => true],
        'tools.sherpa_onnx_vad_path' => ['type' => 'string', 'category' => 'server', 'default' => '', 'store' => self::STORE_FILE, 'advanced' => true],
        'tools.sherpa_onnx_language_id_path' => ['type' => 'string', 'category' => 'server', 'default' => '', 'store' => self::STORE_FILE, 'advanced' => true],
        // The folders a person at the server trusts to hold tools, as a JSON list. No page offers it.
        'tools.trusted_folders' => ['type' => 'json', 'category' => 'server', 'default' => '[]', 'store' => self::STORE_FILE],
        // Sign out after this many idle minutes. Zero never signs out.
        'security.session_idle_minutes' => ['type' => 'int', 'category' => 'security', 'default' => '0', 'store' => self::STORE_DB, 'min' => 0, 'max' => 43200],
        'security.session_max_age_days' => ['type' => 'int', 'category' => 'security', 'default' => '0', 'store' => self::STORE_DB, 'min' => 0, 'max' => 3650],
        // How long Remember me on the sign-in page keeps a session alive. The server
        // enforces it, not the cookie.
        'security.remember_me_days' => ['type' => 'int', 'category' => 'security', 'default' => '30', 'store' => self::STORE_DB, 'min' => 1, 'max' => 365],
        // Development.
        // Show the developer pages and diagnostics: the raw settings page at
        // /settings/developer with its /ui/settings twin and sidebar entry, and the process
        // details in the topbar memory panel. Nothing it hides is needed to use the app.
        //
        // It is store=file so it stays on the machine that set it. A settings import or a
        // database restore never carries it to another install.
        //
        // Read it with Config::fileSettingBool(). settingBool() on a store=file key returns
        // this registry default whatever config.json says.
        'development_mode' => ['type' => 'bool', 'category' => 'development', 'default' => '0', 'store' => self::STORE_FILE],
        // Whether an update skips the backup it makes before its first schema step, which the
        // development tools and the lab set on data roots that hold throwaway data, because
        // copying and checking a large database takes minutes of each update they time. It
        // counts only while development_mode is on too, so a person's install never loses its
        // backup by it, and no file Tabularr ships sets it (`ShippedFilesSkipNoUpdateBackupTest`).
        //
        // Read it through {@see \App\Backup\PreUpdateBackup::skippedBecause()}.
        'skip_update_backup' => ['type' => 'bool', 'category' => 'development', 'default' => '0', 'store' => self::STORE_FILE],
        // The address TMDB's requests go to on a development install, which a lab stand-in
        // answers so a guest with no provider key can show a fetch that changes a title's text.
        // Empty is TMDB's own, and so is any value while development_mode is off. Every request
        // carries the TMDB key to it, so only a person editing config.json sets it.
        //
        // Read it through {@see \App\Connections\Tmdb\TmdbAddress::baseUrl()}.
        'development.tmdb_base_url' => ['type' => 'string', 'category' => 'development', 'default' => '', 'store' => self::STORE_FILE],

        // Script tasks.
        //
        // Whether any script task file is checked, loaded, listed or run. Off, the tasks folder
        // is not read at all. The file's own account turns it on by hand, and a restart applies
        // it, so no web login can. See docs/SCRIPT_TASKS.md "The master switch".
        //
        // Read it through {@see \App\Tasks\Scripts\ScriptTaskMasterSwitch}.
        'script_tasks_enabled' => ['type' => 'bool', 'category' => 'general', 'default' => '0', 'store' => self::STORE_FILE],

        // Updates.
        //
        // The address of the `updates.json` release feed this install follows. Empty follows
        // the website's feed in a packaged build and no feed in a source tree. `off` stops every
        // check, and Settings, Status says so. {@see \App\Updates\UpdateSettings::feedUrl()}
        // resolves it.
        //
        // It is store=file so a settings bundle from another install cannot change where
        // this one gets its updates. Read it with `fileSettingString()`. `settingString()`
        // on a store=file key returns this default whatever config.json says.
        //
        // There is no separate on/off switch. Disable the update-check schedule on
        // Settings, Schedules instead.
        'updates.feed_url' => ['type' => 'string', 'category' => 'general', 'default' => '', 'store' => self::STORE_FILE],

        // The release channel to follow. Empty follows the channel this build came from,
        // resolved by {@see \App\Updates\UpdateSettings::channel()}. Set it to switch
        // channels, as Sonarr's branch setting does.
        'updates.channel' => ['type' => 'string', 'category' => 'general', 'default' => '', 'store' => self::STORE_DB],
    ];

    /**
     * The rows of every stored setting, keyed by setting key. Every reader takes the rows from
     * here, where each one has the SettingDefinition row type the class docblock declares.
     *
     * @return array<string, SettingDefinition>
     */
    public static function definitions(): array
    {
        return self::$definitions ??= self::generalSettings() + self::interfaceSettings() + self::tasksThroughUpdatesSettings();
    }

    /** @return array<string, SettingDefinition> */
    private static function generalSettings(): array
    {
        return self::GENERAL_SETTINGS;
    }

    /** @return array<string, SettingDefinition> */
    private static function interfaceSettings(): array
    {
        return self::INTERFACE_SETTINGS;
    }

    /** @return array<string, SettingDefinition> */
    private static function tasksThroughUpdatesSettings(): array
    {
        return self::TASKS_THROUGH_UPDATES_SETTINGS;
    }

    /**
     * The file settings that name a directory. Saving one refuses a folder that does not
     * exist, its field carries a Browse button, and the settings directory picker keeps the
     * directory it names navigable.
     */
    public const array DIRECTORY_SETTING_KEYS = ['db_backup_dir', 'library_list_dir', 'trash_dir', 'temp_dir', 'transcode_dir'];

    /**
     * The `global_config` keys only a person editing config.json may change. Each one decides
     * what code the install runs or trusts, so a web login must not reach it.
     * {@see \App\Config\Writing\ConfigJsonStore::mutate()} keeps each as the file has it,
     * whatever an edit asks, and no settings page, bundle or restore names one.
     *
     * @var list<string>
     */
    public const array HAND_EDITED_KEYS = ['script_tasks_enabled', 'development_mode', 'skip_update_backup', 'development.tmdb_base_url', 'updates.feed_url', 'tools.trusted_folders'];

    // App defaults. These have no store, no UI and no save route. Edit this file to change
    // one, and reference it as `SettingsRegistry::THE_CONST` rather than restating its
    // value. They are grouped by area.

    // Library scanning.

    /**
     * The streaming-service codes recognized in release filenames, each written in lowercase,
     * because a file name may spell one in any case and Sonarr keeps every tag in lowercase. A
     * name is read for the first code of this list it carries.
     */
    public const array RELEASE_STREAMING_SERVICES = [
        'nf', 'dsnp', 'amzn', 'atvp', 'hulu', 'pcok', 'hbo', 'hmax',
        'shw', 'cr', 'pmtp', 'wetv', 'viki', 'iqiyi',
        'atv', 'dcu', 'play', 'it', 'max', 'roku', 'stan', 'syfy', 'cpng', 'htsr', 'dmm-tv',
        'friday', 'fod', 'hami', 'iqiy', 'kktv', 'kcw', 'linetv', 'mytvsuper', 'tving', 'tver',
        'u-next', 'viu', 'wavve', 'youku', 'nlz', 'vdl', 'aubc', 'cnlp', 'cbc', 'crav', 'dscp',
        'fah', 'ovid', 'qibi', 'strp', 'red', '4od', 'all4', 'ip', 'itvx', 'my5', 'now', 'auvio',
        'mycanal', 'salto', 'abema', 'adn', 'b-global', 'bilibili', 'funi', 'hidive', 'vrv', 'wkn',
    ];

    /**
     * The codes of {@see RELEASE_STREAMING_SERVICES} that are also everyday words or language
     * codes, such as `it`, `now`, and `red`, which an episode title or a list of audio languages
     * carries as often as a release name carries the service. A name gives one of these services
     * only where it stands as a tag: alone or among other tags inside square brackets, as in
     * `[CMv2 MAX]`, or just before the WEB source, as in `.MAX.WEB-DL`.
     *
     * @var list<string>
     */
    public const array RELEASE_STREAMING_SERVICE_WORDS = ['atv', 'play', 'it', 'max', 'stan', 'friday', 'red', 'now', 'ip'];

    /**
     * The name of each code in {@see RELEASE_STREAMING_SERVICES}, which the streaming
     * service catalog shows beside the code.
     *
     * @var array<string, string>
     */
    public const array RELEASE_STREAMING_SERVICE_NAMES = [
        'nf'    => 'Netflix',
        'dsnp'  => 'Disney+',
        'amzn'  => 'Prime Video',
        'atvp'  => 'Apple TV+',
        'hulu'  => 'Hulu',
        'pcok'  => 'Peacock',
        'hbo'   => 'HBO',
        'hmax'  => 'HBO Max',
        'shw'   => 'Showtime',
        'cr'    => 'Crunchyroll',
        'pmtp'  => 'Paramount+',
        'wetv'  => 'WeTV',
        'viki'  => 'Viki',
        'iqiyi' => 'iQIYI',
        'atv'       => 'Apple TV',
        'dcu'       => 'DC Universe',
        'play'      => 'Google Play',
        'it'        => 'iTunes',
        'max'       => 'Max',
        'roku'      => 'ROKU',
        'stan'      => 'Stan',
        'syfy'      => 'Syfy',
        'cpng'      => 'Coupang Play',
        'htsr'      => 'Disney+ Hotstar',
        'dmm-tv'    => 'DMM TV',
        'friday'    => 'friDay Video',
        'fod'       => 'Fuji TV On Demand',
        'hami'      => 'Hami Video',
        'iqiy'      => 'iQIY',
        'kktv'      => 'KKTV',
        'kcw'       => 'KOCOWA',
        'linetv'    => 'LINE TV',
        'mytvsuper' => 'myTV SUPER',
        'tving'     => 'TVING',
        'tver'      => 'TVer',
        'u-next'    => 'U-NEXT',
        'viu'       => 'VIU',
        'wavve'     => 'Wavve',
        'youku'     => 'Youku',
        'nlz'       => 'NLZiet',
        'vdl'       => 'Videoland',
        'aubc'      => 'AUBC',
        'cnlp'      => 'Canal+',
        'cbc'       => 'CBC',
        'crav'      => 'Crave',
        'dscp'      => 'Discovery+',
        'fah'       => 'Fandango',
        'ovid'      => 'OViD',
        'qibi'      => 'Quibi',
        'strp'      => 'Star+',
        'red'       => 'Youtube Red',
        '4od'       => '4OD',
        'all4'      => 'ALL4',
        'ip'        => 'BBC iPlayer',
        'itvx'      => 'ITVX',
        'my5'       => 'MY5',
        'now'       => 'NOW',
        'auvio'     => 'AUViO',
        'mycanal'   => 'CANAL+',
        'salto'     => 'SⱯLTO',
        'abema'     => 'ABEMA',
        'adn'       => 'ADN',
        'b-global'  => 'B-Global',
        'bilibili'  => 'Bilibili',
        'funi'      => 'Funimation',
        'hidive'    => 'HIDIVE',
        'vrv'       => 'VRV',
        'wkn'       => 'Wakanim',
    ];

    /** Files parsed per keyset page by the release-facts backfill task. */
    public const int REREAD_RELEASE_FACTS_PAGE_SIZE = 500;

    /**
     * Media file ids per `IN` list when {@see \App\Library\Rename\TemplateContextLoader}
     * reads a rename plan.
     */
    public const int TEMPLATE_CONTEXT_ID_CHUNK = 500;

    /**
     * Media file ids per `IN` list when {@see \App\Web\Repositories\MediaComparisonRepository}
     * reads the tracks and release groups of a comparison's files.
     */
    public const int MEDIA_COMPARISON_ID_CHUNK = 500;

    /**
     * File ids, title ids or candidate title paths per `IN` list when
     * {@see \App\Web\Repositories\MediaTitleCommandsRepository} reads the titles behind a
     * right-click menu's rows.
     */
    public const int MEDIA_COPY_VALUES_ID_CHUNK = 500;

    /**
     * The most rows whose titles a right-click menu reads, which the menu's own
     * `ROW_TITLES_MOST` in context-menus.js matches. A selection of the whole Media table holds
     * hundreds of thousands of rows, and reading the titles of every one ran out of memory, so
     * the menu posts its first rows and says so, and
     * {@see \App\Web\Controllers\MediaDetailController::copyValues()} reads no more than these
     * of a post that holds more.
     */
    public const int MEDIA_COPY_VALUES_MAX_ROWS = 2000;

    /**
     * The selected files the selection band's Files and Totals panes read, in table order. A
     * larger selection says how many it leaves out.
     */
    public const int MEDIA_SELECTION_PANE_FILE_CAP = 500;

    /**
     * How far apart a removal and a later version's found date may be for folder history to
     * treat the later version as the replacement. A scan records both sides seconds apart,
     * and 99% of the local library's replacements fall within an hour.
     */
    public const int FOLDER_HISTORY_REPLACEMENT_WINDOW_SECONDS = 86400;

    /**
     * Item ids per `IN` list when {@see \App\Web\Repositories\FolderGrowthRepository} reads
     * the versions that may have replaced a folder's deleted rows.
     */
    public const int FOLDER_HISTORY_ITEM_ID_CHUNK = 500;

    /** Groups one view of a folder's events loads. */
    public const int FOLDER_EVENTS_PAGE_GROUPS = 50;

    /** Files one view of an expanded group of folder events loads. */
    public const int FOLDER_EVENTS_FILE_PAGE = 100;

    /**
     * How far apart two file rows may be found or ended and still read as one scan, since no
     * row names its scan. A scan stamps the rows of one title at most 5 s apart.
     */
    public const int FOLDER_EVENTS_SCAN_GAP_SECONDS = 60;

    /**
     * The episode notations a scan recognizes. Each library path picks one.
     *
     * `strict` reads `SxxExx` and the configured range pattern alone.
     *
     * `extended` also reads `1x01`, `E01`, `Ep01` and ` - 01 - `, in that order. These take
     * the season from the season folder above the file, and a file with no season folder
     * gets no episode number rather than a guess. A wrong guess would store a wrong episode
     * number, so it is opt-in.
     */
    public const string LIBRARY_EPISODE_NOTATIONS_STRICT = 'strict';

    public const string LIBRARY_EPISODE_NOTATIONS_EXTENDED = 'extended';

    /** What a library path that names no notation mode reads. */
    public const string LIBRARY_EPISODE_NOTATIONS_DEFAULT = self::LIBRARY_EPISODE_NOTATIONS_STRICT;

    /**
     * The episode orders a library path may choose, the values of
     * `App\MetadataProvider\Models\EpisodeOrder` a library may hold. A metadata provider
     * fetches a series' episodes in its path's order when no person, media manager or media
     * server names one.
     */
    public const array LIBRARY_EPISODE_ORDERS = ['aired', 'dvd', 'absolute'];

    /** The episode order of a library path that names none, which leaves the choice to the next step, Aired. */
    public const string LIBRARY_EPISODE_ORDER_DEFAULT = '';

    // Automatic settings.
    //
    // The bounds behind {@see AUTO}. Each automatic value is clamped, so it can never run
    // away to a number nobody chose.

    /**
     * Automatic `mediainfo_workers` is the CPU count divided by the divisor, held between
     * the minimum and the maximum.
     *
     * Reading mediainfo is limited by the disks rather than the CPU. On a 48-CPU server,
     * going from 4 workers to 12 cut a scan from 80 minutes to only 62, so the maximum is
     * 8. The minimum keeps a 2-core NAS from being overloaded while it also serves the
     * UI.
     */
    public const int MEDIAINFO_WORKERS_AUTO_CPU_DIVISOR = 2;
    public const int MEDIAINFO_WORKERS_AUTO_MIN = 2;
    public const int MEDIAINFO_WORKERS_AUTO_MAX = 8;

    /**
     * The memory each automatic mediainfo worker is budgeted, in MB. The available memory
     * divided by this is a second cap on the automatic worker count, alongside the CPU one.
     *
     * It matters in a container with a memory limit, which still reports every CPU on the
     * host. One mediainfo read measured up to about 21 MB. The budget is several times that,
     * because the web server, the task worker and the scan share the same memory limit.
     */
    public const int MEDIAINFO_WORKERS_AUTO_MEMORY_PER_WORKER_MB = 96;

    /**
     * The memory each automatic scan lane is planned at, in MB. The memory available when
     * the lanes start, less {@see SCAN_LANES_AUTO_RESERVE_MB}, divided by this is how many
     * run at once.
     *
     * Against production-sized catalogs the largest lane measured 360 MB PSS and 303 MB
     * anonymous memory, the Plex lane walking 47,000 titles. Radarr measured 356 MB with a
     * 39,000-movie catalog and Sonarr 318 MB with 12,000 series. A lane holds its peak until
     * it exits, because the PHP heap never shrinks.
     *
     * A metadata provider's lane is planned at the same share, because it starts beside the
     * counted lanes whatever the limit is. On the lab guest with a large library the TMDB lane
     * held up to 371 MB and the TVDB lane 324 MB, once a provider pass fetched a chunk's
     * episode lists 24 series at a time.
     */
    public const int SCAN_LANES_AUTO_MEMORY_PER_LANE_MB = 384;

    /**
     * Available memory in MB that automatic scan lanes leave for the tasks the queue starts
     * beside the scan, for the page cache, and for a small scan's own growth, before
     * {@see SCAN_LANES_AUTO_RESERVE_MB_PER_100K_FILES} adds what a larger scan grows by.
     *
     * The memory the scanning process holds when its lanes start is already gone from the
     * available figure, so the reserve covers what it grows by afterwards. Beside both lab
     * scans the queue started follow-up tasks, each in a task worker of 130 to 250 MB, and
     * this base holds one of them with room left over.
     */
    public const int SCAN_LANES_AUTO_RESERVE_MB = 384;

    /**
     * The memory in MB that automatic scan lanes leave for each 100,000 files the scan walked,
     * on top of {@see SCAN_LANES_AUTO_RESERVE_MB}, because the scanning process grows with
     * the size of the scan after its lanes start.
     *
     * On the lab guest with stand-in services, a first scan of 69,887 files held 231 MB when
     * its lanes started and 363 MB at its highest, 132 MB more, which the base holds. A first
     * scan of a large library grew by about 1.3 KB a file, most of it in the check for
     * unlisted files and the final merge, and this share is 1.31 KB a file. A machine that runs fewer lanes
     * at once than it has lanes still runs some of them in that late stage of the scan, which
     * is why the reserve covers the scan's highest point and not only its media info pass.
     */
    public const int SCAN_LANES_AUTO_RESERVE_MB_PER_100K_FILES = 128;

    /**
     * The memory in MB that automatic scan lanes plan with when Tabularr cannot read how much
     * memory is available, which is what the lab guest with 2 GB of memory had available when
     * its scan started its lanes. Starting every lane at once would be the one plan a machine
     * that small cannot hold, so a machine whose figure is unknown is planned as that small
     * one, and the Settings page says so.
     */
    public const int SCAN_LANES_AUTO_UNKNOWN_AVAILABLE_MB = 886;

    /**
     * How long, in seconds, the Windows memory figures that CIM answered stand before CIM is
     * asked again. CIM answers only where kernel32 cannot, and each answer costs a PowerShell
     * start of about 350 ms, so the four Automatic values of the Settings page and the figures
     * one scan plan reads come from one query.
     */
    public const int WINDOWS_MEMORY_CIM_SECONDS = 5;

    /**
     * How long, in seconds, what Tabularr read of a tool program's file, its size, its date, and
     * whether it may run, stands before Tabularr reads the file again. A page asks whether each
     * tool can run dozens of times, and on Windows each read costs up to a millisecond, so
     * reading once in this time rather than once per question keeps 8 to 20 milliseconds off
     * every page. A program an antivirus empties or deletes is noticed at most this long later.
     */
    public const int TOOL_FILES_CHECK_SECONDS = 2;

    /**
     * How long, in seconds, the dates of the folders Tabularr searches for tools stand before it
     * reads them again. The system's package manager installs a tool without telling Tabularr, so
     * a person who runs the command Settings, Media Tools names finds the tool ready this long
     * later at most. Reading the dates of 84 folders takes 2 milliseconds on Windows, and
     * searching them for three missing tools takes over 100.
     */
    public const int TOOL_FOLDERS_CHECK_SECONDS = 5;

    /**
     * How many times as long as reading those dates took they stand at least, so a folder on a
     * network share that does not answer takes at most one part in this many of a process's time.
     */
    public const int TOOL_FOLDERS_READ_SHARE = 100;

    /**
     * How long the CIM memory query waits for the Windows management service before it gives
     * up and the memory counts as unknown. The query answers in about 200 ms on a working
     * machine, and the reader waits for PowerShell to exit, so a service that never answers
     * would otherwise hold the Scanning page and the scan plan with it.
     */
    public const int WINDOWS_MEMORY_CIM_TIMEOUT_SECONDS = 3;

    /**
     * How long the whole CIM memory query may run, PowerShell's own start included, before
     * Tabularr stops it and keeps the figures it had. The query's own time limit,
     * {@see WINDOWS_MEMORY_CIM_TIMEOUT_SECONDS}, starts only once PowerShell is running, and
     * PowerShell's start is what grows on a busy machine. On a Windows 11 guest with 4 GB and
     * 4 cores the command took 0.8 seconds when the guest was idle, 2 seconds with every core
     * busy, and 5 to 16 seconds once its memory was full as well, and under PHP's built-in web
     * server, which asks it for every page, 4 of 5 pages then passed PHP's 30 seconds and
     * answered with a blank error page.
     */
    public const int WINDOWS_MEMORY_CIM_LIMIT_SECONDS = 5;

    /**
     * How long `reg query` may take to read the Windows version for the startup banner before
     * Tabularr stops it and names the system as PHP reads it, such as "Windows NT 10.0". It
     * answers in about 0.1 seconds, and the banner is written while the first page of a process
     * waits.
     */
    public const int WINDOWS_VERSION_READ_LIMIT_SECONDS = 5;

    /**
     * How long PowerShell may take to print when a process started, where PHP cannot reach
     * kernel32, before Tabularr stops it and reads the start as one it cannot tell. The
     * background runner's supervisor asks it while a page waits, and it costs a PowerShell start
     * as the CIM memory query does, see {@see WINDOWS_MEMORY_CIM_LIMIT_SECONDS}.
     */
    public const int PROCESS_START_READ_LIMIT_SECONDS = 5;

    /**
     * How long `tasklist` on Windows, or `ps` elsewhere, may take to say whether a process runs,
     * where the probes that start no program cannot tell, before Tabularr stops it. A page asks
     * it under `php -S` without FFI, and on a busy machine a program's start can grow past PHP's
     * 30 seconds, as PowerShell's did, see {@see WINDOWS_MEMORY_CIM_LIMIT_SECONDS}. A question
     * that gets no answer in time reads as a process that runs, which
     * {@see \App\Core\Utils\ProcessUtils::isAliveByListing()} explains.
     */
    public const int PROCESS_ALIVE_READ_LIMIT_SECONDS = 5;

    /**
     * How long `lsof` on macOS may take to list this account's sockets on the app's port,
     * before Tabularr stops it and sends nothing over the connection it was asked about. It
     * answers in under 10 ms on an idle Mac, and a request to the app's own hub waits for it.
     */
    public const int PORT_TABLE_READ_LIMIT_SECONDS = 2;

    /** The bounds on automatic scan lanes. One lane at a time is still a parallel scan. */
    public const int SCAN_LANES_AUTO_MIN = 1;
    public const int SCAN_LANES_AUTO_MAX = 8;

    /**
     * The lowest the memory cap may lower the worker count to. It is below
     * {@see MEDIAINFO_WORKERS_AUTO_MIN}, because a container that cannot hold two workers
     * must run one.
     */
    public const int MEDIAINFO_WORKERS_AUTO_MEMORY_MIN = 1;

    /**
     * What `library_cache_size_mb` resolves to while it is Automatic, in MB, on every machine.
     *
     * The ceiling costs memory and saves no time. On a large library every ceiling from 16 MB
     * to 400 MB answered the folder view in 81 to 86 ms and read the same bytes from disk, and
     * on a lab guest with a production-sized library the same walk of the Media Table
     * took 10.2 s at 16 MB and at 64 MB, while the web server held 62 MB less. Every process
     * that opens the library has its own cache, each web worker included, so the web server
     * holds one per worker.
     */
    public const int LIBRARY_CACHE_AUTO_MB = 16;

    /**
     * The library page cache the background runner holds itself to, in MB, whatever
     * `library_cache_size_mb` says, because that setting is sized for the folder view, which the
     * runner never draws.
     *
     * SQLite keeps every page a connection read until its ceiling is reached and gives none back,
     * and the episode order groups duty reads a batch of series at a time. On a large library the
     * runner filled a 64 MB ceiling within seconds of its first pass and held it for the rest of its
     * life. Its duties read the same pages again from the operating system's file cache when they
     * need them, and at 8 MB their passes took no longer.
     */
    public const int BACKGROUND_RUNNER_CACHE_MB = 8;

    /**
     * The bounds on automatic `tasks.max_parallel_workers`, which is one task per CPU core.
     * The maximum is the fixed default it replaced. Two tasks at once on a 2-core machine
     * lets a short task run beside a scan, whose own lanes and mediainfo reads are sized
     * separately.
     */
    public const int TASK_WORKERS_AUTO_MIN = 2;
    public const int TASK_WORKERS_AUTO_MAX = 4;

    /**
     * Memory in MB that automatic `tasks.max_parallel_workers` leaves for the web server,
     * the background runner and the operating system. On a 2 GB lab guest the web server
     * held 138 to 151 MB and the runner 69 to 83 MB during a scan.
     */
    public const int TASK_WORKERS_AUTO_RESERVE_MB = 512;

    /**
     * The memory each automatic task worker is planned at, in MB. The machine's memory, less
     * {@see TASK_WORKERS_AUTO_RESERVE_MB}, divided by this is a second cap beside the CPU
     * one. A scan's task worker held 118 MB on a 5,090-file library and 505 to 541 MB at the
     * end of a large one, and a task without its own limit stops at 768 MB.
     */
    public const int TASK_WORKERS_AUTO_MEMORY_PER_WORKER_MB = 384;

    /**
     * The lowest the memory cap may lower the task count to. It is below
     * {@see TASK_WORKERS_AUTO_MIN}, because a container that cannot hold two tasks must run one.
     */
    public const int TASK_WORKERS_AUTO_MEMORY_MIN = 1;

    /**
     * The memory in MB that a task worker holds before it does any work, the PHP program and the
     * classes it loads included. A worker that had just started held 115 to 131 MB on a lab guest.
     * While less than this is free, the next task's worker does not fit, so a run of a task that
     * runs beside every other one ends.
     */
    public const int TASK_WORKER_BARE_MB = 128;

    /**
     * The free memory in MB at which a task that runs beside every other one, and that waited as
     * long as it may, has its turn beside the runs at work although the memory is planned for
     * them: what its own worker holds, and as much again for those runs to grow.
     */
    public const int BACKGROUND_TASK_TURN_FREE_MB = 2 * self::TASK_WORKER_BARE_MB;

    /** How long such a task works, in seconds, before another one that waits for the same memory has its turn. */
    public const int BACKGROUND_TASK_TURN_SECONDS = 300;

    /** How long such a task waits for memory, in seconds, before it has a turn although other runs are at work. */
    public const int BACKGROUND_TASK_LONGEST_WAIT_SECONDS = 3600;

    /**
     * How long a wait for memory counts after the task last asked, in seconds. Every such task asks
     * again within 90 seconds while it has work.
     */
    public const int BACKGROUND_TASK_WAIT_FRESH_SECONDS = 120;

    /** How long a start that was given stands for the queue, in seconds, which asks again when it claims the run. */
    public const int BACKGROUND_TASK_START_KEPT_SECONDS = 10;

    /**
     * The background runner looks every 30 seconds for a queued run of such a task that starts
     * within this many seconds without memory for it, and moves its start this far ahead.
     */
    public const int BACKGROUND_TASK_POSTPONE_AHEAD_SECONDS = 45;
    public const int BACKGROUND_TASK_POSTPONE_SECONDS = 90;

    /** How long after its last ask a task that asks again still keeps the time it began to wait, in seconds, so a restart costs it no place. */
    public const int BACKGROUND_TASK_WAIT_KEPT_SECONDS = 900;

    // Core & Config.

    /**
     * Busy timeout for every SQLite connection. Long enough to wait out a library scan
     * holding the write lock.
     */
    public const int SQLITE_BUSY_TIMEOUT_MS = 30000;

    /**
     * How long the startup look at the database waits for a writer before it counts the
     * file as busy and usable. Short, because every page waits on it while the app starts.
     */
    public const int DATABASE_STARTUP_BUSY_TIMEOUT_MS = 2000;

    /**
     * The size the SQLite write-ahead log shrinks back to after a checkpoint. A large
     * transaction may grow it past this for a while.
     */
    public const int SQLITE_WAL_JOURNAL_SIZE_LIMIT_BYTES = 64 * 1024 * 1024;

    /**
     * How many times {@see \App\Core\Database\SqliteConnectionFactory::configure()} tries to
     * switch a database into WAL mode.
     *
     * SQLite's busy timeout does not cover this switch, so two processes opening a new
     * database at once collide and fail at once. A few quick retries fix it.
     */
    public const int SQLITE_WAL_MODE_ATTEMPTS = 5;

    /**
     * The base wait between {@see SQLITE_WAL_MODE_ATTEMPTS}, multiplied by the attempt
     * number, so the worst case waits 200 ms in total.
     */
    public const int SQLITE_WAL_MODE_RETRY_DELAY_US = 20000;

    /**
     * The most prepared statements each {@see \App\Core\Database\SqliteStatementRunner}
     * keeps, keyed by SQL text.
     */
    public const int SQLITE_STATEMENT_CACHE_MAX = 128;

    /**
     * The most values a statement binds for a {@see \App\Core\Database\SqliteStatementRunner}
     * to keep it, because a kept statement holds its last values, and a statement of more values,
     * such as a write of a few hundred rows, comes in a text of its own for each length of list.
     */
    public const int SQLITE_STATEMENT_CACHE_MAX_BINDINGS = 64;

    /**
     * How long a statement takes, in milliseconds, before
     * {@see \App\Core\Database\SqliteStatementRunner} logs a debug line for it by itself, so
     * a slow statement shows in the log even when its caller logs nothing. The container's
     * {@see \App\Core\Database\SqliteRunnerFactory} hands it to every runner it makes.
     */
    public const int SQLITE_SLOW_STATEMENT_MS = 100;

    /**
     * The most series owed a new episode order grouping that a read of Metadata Matches works out
     * itself, so its counts and lists are exact. While more are owed, as after a connection was
     * turned on or off, a read shows the groups stored last for the series it does not work out,
     * until {@see \App\MetadataProvider\EpisodeOrders\EpisodeOrderGroupDuty} has stored them.
     * Working out 50 series right after another connection committed took about 5 ms on the
     * reference library, and storing 250 took about 20 ms.
     */
    public const int EPISODE_ORDER_GROUPS_READ_SERIES = 50;

    /** How many owed series one transaction of {@see \App\MetadataProvider\EpisodeOrders\EpisodeOrderGroupStore::settle()} groups again. */
    public const int EPISODE_ORDER_GROUPS_SETTLE_BATCH = 250;

    /** How often the background runner looks for series owed a new episode order grouping. */
    public const int EPISODE_ORDER_GROUPS_LOOK_SECONDS = 2;

    /** How long one pass of the background runner keeps grouping owed series before it lets the other duties run. */
    public const int EPISODE_ORDER_GROUPS_PASS_MS = 300;

    /**
     * The shortest time between two reopens of a connection holding a stale read snapshot
     * ({@see \App\Core\Database\StaleReadSnapshot}). It stops a connection the reopen cannot
     * fix from reopening on every write.
     */
    public const int SQLITE_WEDGE_RECOVERY_MIN_INTERVAL_SECONDS = 10;

    /**
     * How much space a schema upgrade must free inside the database file before
     * {@see \App\Scheduling\DatabaseOptimizeExpediter} moves the weekly Optimize Databases
     * run forward.
     *
     * An upgrade that rebuilds a table can leave gigabytes of free space inside the file.
     * An ordinary upgrade frees a few pages and does not trigger it.
     */
    public const int MIGRATION_OPTIMIZE_EXPEDITE_MIN_BYTES = 512 * 1024 * 1024;

    /**
     * How many paths {@see \App\Core\Database\PathScopeCondition} puts into one statement
     * before starting another.
     *
     * SQLite refuses a statement with about a thousand of them, and a full library scan can
     * name tens of thousands of folders. 200 leaves wide headroom.
     */
    public const int PATH_SCOPE_CHUNK_MAX_ENTRIES = 200;

    /**
     * How many live files outside every library the health check counts before it stops and
     * reports "more than". It runs on every page, and its cost grows with the files it counts.
     */
    public const int OUTSIDE_LIBRARY_HEALTH_COUNT_LIMIT = 10000;

    /**
     * How long a question about a file may go unanswered before
     * {@see \App\Core\Files\UnreachableRootGuard} treats its storage root as unreachable. A
     * local disk or a working share answers in under 2 ms. A root that answered is never treated
     * so however long its answer took, because a busy disk is slow and still serves its files.
     */
    public const int UNREACHABLE_ROOT_SLOW_PROBE_MS = 250;

    /**
     * How long a storage root stays marked unreachable before it is checked again.
     *
     * It must be longer than one check of a dead root takes. With the file server stopped,
     * one check took 184 s on CIFS and 30 s on a soft NFS mount. A hard NFS mount never
     * returns, and no value here can help it.
     */
    public const int UNREACHABLE_ROOT_RETRY_SECONDS = 300;

    /**
     * How long the table's automatic scan of folders with missing or changed files leaves out a
     * folder whose last automatic scan failed, while nothing in it changes on disk. A folder the
     * scan refuses, such as one on a share that is not mounted, fails the same way on every
     * check. See {@see \App\Web\Services\ChangedFolderScan}.
     */
    public const int AUTO_SCAN_FAILED_RETRY_SECONDS = 3600;

    /**
     * How long the same scan leaves out a folder whose last automatic scan completed or was
     * canceled, while nothing in it changes on disk. A file that scan left as it was, such as a
     * link whose target is gone, stays as it was in the next one. The limit is for a change no
     * disk time shows, as on a share whose clock runs behind.
     */
    public const int AUTO_SCAN_REPEAT_SECONDS = 86_400;

    /**
     * The most time {@see \App\Core\Files\UnreachableRootGuard} spends checking roots
     * within one window before it skips the rest. It limits a page that meets several
     * unreachable roots at once.
     */
    public const int UNREACHABLE_ROOT_BUDGET_MS = 2000;

    /**
     * How long a library root or the trash directory may stay silent before the app calls
     * it not answering, in seconds. A scan then says it is waiting on its task and keeps
     * waiting, and a process start skips checking it. See
     * {@see \App\Core\Files\PathAnswerProbe}.
     */
    public const float PATH_ANSWER_PATIENCE_SECONDS = 3.0;

    /**
     * How long Check Files on Disk waits for a share's answers about the rows in view, in
     * seconds. A row the share has not answered for by then stays unmarked, and the grid asks
     * again on its next rest. Measured on Windows on 2026-11-21, 200 stats on an SMB share took
     * 1.2 to 1.5 s idle and 13 to 28 s under eight readers, and only two PHP threads serve every
     * request. See {@see \App\Web\Services\MediaDiskCheck}.
     */
    public const float MEDIA_TABLE_CHECK_PATIENCE_SECONDS = 1.0;

    /**
     * How long a share child that answered is asked again for the same share, in seconds. See
     * {@see \App\Core\Files\DiskQuestions}. It stays below {@see SHARE_CHILD_IDLE_SECONDS}, so a
     * child is never asked as it exits.
     */
    public const float SHARE_CHILD_REUSE_SECONDS = 15.0;

    /**
     * How long a kept share child waits for its next questions before it exits, in seconds.
     * A kept child costs about 31 MB of its own memory, measured on Debian 13 on 2026-11-12.
     */
    public const int SHARE_CHILD_IDLE_SECONDS = 20;

    /**
     * How long a killed child process has to end before it is reaped later instead of waited
     * for, in seconds. A child that ends when killed does so in milliseconds, and one waiting
     * in the kernel on a silent share may not end at all. See
     * {@see \App\Core\Process\AbandonedChildren}.
     */
    public const float CHILD_END_GRACE_SECONDS = 0.2;

    /**
     * Seconds `App\Core\Process\PosixStop` waits for a process to end after each signal, before it
     * sends SIGKILL or gives up. A process that ends sooner is waited for no longer. It is short,
     * because the request that closes the player waits for it.
     */
    public const float PROCESS_END_GRACE_SECONDS = 0.2;

    /**
     * How long Empty Trash waits for one copy to be deleted before it calls the trash folder
     * silent, in seconds. A delete over a share answers in milliseconds, and a large file on a
     * slow disk in a few seconds. The copies not reached stay with their records.
     */
    public const float TRASH_DELETE_STALL_SECONDS = 30.0;

    /**
     * How long a task, a scan or the background runner waits for a child that asks about paths
     * to start, in seconds. A path's patience counts only once its child has started. A Windows
     * PHP start took about 0.1 s idle and up to 25 s with three busy processes per core,
     * measured on 2026-11-12. A web request and a process's boot check give the start their
     * patience instead, and report a path whose child did not start by then as not checked.
     */
    public const float CHILD_START_SECONDS = 30.0;

    /**
     * How long a scan waits for its silent folders in all before it goes on without them, in
     * seconds. Their rows are kept and the scan says to run again once they answer. It covers a
     * NAS spinning its disks up or a share reconnecting, and not a server that has gone. See
     * {@see \App\Library\Scanner\LibraryRootWait}.
     */
    public const float SCAN_SILENT_FOLDER_LIMIT_SECONDS = 120.0;

    /**
     * The cue rate below which the subtitle manager marks a subtitle Few cues, a hint that
     * it is forced. On the reference library on 2026-09-27, 2.2% of regular text tracks and
     * 64% of forced ones fell under 3 cues per minute of runtime.
     */
    public const float SUBTITLE_FEW_CUES_PER_MINUTE = 3.0;

    /**
     * The most videos Edit Subtitles lists for one opening. A larger folder is cut at this
     * count and the modal says so.
     */
    public const int SUBTITLE_MANAGER_MAX_VIDEOS = 1_000;

    /** The window {@see self::UNREACHABLE_ROOT_BUDGET_MS} refills over. */
    public const int UNREACHABLE_ROOT_BUDGET_WINDOW_SECONDS = 5;

    /**
     * How many matching keys a media-table filter may have before
     * {@see \App\Web\Query\FilterSetMaterializer} stops collecting them into a temporary
     * table and runs the filter the ordinary way.
     *
     * Measured over all 515 filter fields on a large library:
     *
     * | cap     | at least halved | 10x or better | >20% more read | >20% slower |
     * |---------|----------------:|--------------:|---------------:|------------:|
     * | 20,000  |              77 |            39 |             14 |           1 |
     * | 100,000 |              87 |            47 |             59 |           4 |
     * | 250,000 |             100 |            46 |            126 |          47 |
     *
     * 20,000 gets most of the gain for a fraction of the cost. A filter matching just over
     * the cap pays for a wasted read, and a higher cap makes more filters pay it.
     */
    public const int FILTER_SET_MAX_KEYS = 20000;

    /**
     * How many title ids a media-table filter may collect into a temporary table before it
     * runs the ordinary way. 13,800 title ids take about 26 ms to collect.
     */
    public const int TITLE_FILTER_SET_MAX_KEYS = 100000;

    /**
     * How many file or item ids a negated media-table filter may collect into a temporary
     * table. The keys are the files it leaves out, and a count tests each file against them
     * once, so a larger set still beats joining the field's table to every file.
     */
    public const int NEGATED_FILTER_SET_MAX_KEYS = 100000;

    /**
     * How many file ids a media-table filter may collect into a temporary table when the filter's
     * own condition is a list of every file it matches, as a count of a file's audio languages is.
     * SQLite builds that list again for each statement that reads it, and a Folder view page reads
     * it in its count and in its folders, so a set within this cap costs one list and saves the
     * rest. The cap bounds what a worker keeps between requests to about 3 MB a set.
     */
    public const int LIST_FILTER_SET_MAX_KEYS = 250000;

    /** Maximum transient count entries retained by each web worker. */
    public const int TRANSIENT_COUNT_MEMO_ENTRIES = 32;

    /**
     * How many rows `cache_folder_counts` keeps, each the count of one view, filter, or search. The
     * rows stored first give way, and a row takes about 150 bytes with its key, so the table stays
     * under 1 MB however many filters and searches a person tries.
     */
    public const int CACHED_COUNT_ROWS = 5000;

    /**
     * How many filter key sets a worker's connection keeps between requests, see
     * {@see \App\Web\Query\FilterSetMaterializer}. The least recently used set no open request
     * reads is dropped when a new one would pass it. A set holds at most 20,000 file or item
     * ids, or 100,000 of a negated filter, or 100,000 title ids.
     */
    public const int FILTER_SET_KEPT_SETS = 8;

    /**
     * How many filter rules a worker's connection remembers as over their key cap, so a later
     * request leaves them correlated without reading keys it would discard. The least recently
     * asked rule is forgotten first.
     */
    public const int FILTER_SET_KEPT_OVER_CAP_RULES = 32;

    /**
     * The most rows an Also Show mode page seeks before it walks the sort index instead, see
     * {@see \App\Web\Query\FilterMembership::seeksItsRows()}. On a large copy of
     * 2026-10-20, sorted by filename, a first page of 37,000 rows cost 8 ms seeked and 213 ms
     * walked, and one of 317,000 rows cost 57 ms seeked and 11 ms walked.
     */
    public const int ADDITIONAL_FILES_SEEK_MAX_ROWS = 100000;

    /**
     * The most files a filter an index seeks may match for a flat page of the whole library to
     * read that index and sort what it finds, rather than walk the sort's index, see
     * {@see \App\Web\Query\MediaTableIndexHints::filterSeekIndex()}. On a library of about
     * 138,000 files in FrankenPHP worker mode, a page of its few MP4 files sorted by size took
     * about 120 ms walked and 32 ms sought, and one of its 4,000 JPG files about 130 ms walked
     * and 42 ms sought. A seek of its 59,000 MP3 files in the extension's index alone took about
     * 15 ms, so a page of up to this many matches costs a few tens of ms sought, where a walk
     * can read the whole library when its matches sort to the far end.
     */
    public const int FILTER_INDEX_SEEK_MAX_ROWS = 100000;

    /** Minimum skipped rows before a deep flat page reads a general-track filter as a key set. */
    public const int FLAT_INLINE_FILTER_MIN_OFFSET_ROWS = 100000;

    /**
     * How many Additional files match sets a worker's connection keeps between requests, see
     * {@see \App\Web\Query\AdditionalFilesMaterializer}. The least recently used set is dropped
     * when a new one would pass it. On the 138,000-file copy of 2026-10-20, files under five
     * minutes took about 1.2 MB of TEMP pages in Whole title and about 0.7 MB in Whole folder.
     */
    public const int ADDITIONAL_FILES_KEPT_MATCH_SETS = 4;

    /**
     * How many sets of titles a worker's connection keeps between requests for the Posters view, see
     * {@see \App\Web\Query\TitleSetMaterializer}. A set of 14,000 titles takes about 0.4 MB of TEMP pages.
     */
    public const int TITLE_SETS_KEPT = 2;

    /**
     * How many sets of titles runtime.db keeps for every web worker, see
     * {@see \App\Web\Query\SharedTitleSets}. A set of 70,000 titles takes about 1.5 MB.
     */
    public const int TITLE_SETS_SHARED = 8;

    /**
     * How many columns' sort values of the Posters view runtime.db keeps for every web worker, see
     * {@see \App\Web\Query\TitleSetMaterializer}. Each is one row for every title of the library,
     * about 1 MB for 70,000 titles.
     */
    public const int TITLE_VALUES_SHARED = 4;

    /**
     * How long, in seconds, the blocks of an open Posters view go on reading its set after the
     * database changed. A scan writes all the time, and each change would match the library again.
     */
    public const int TITLE_SET_BLOCK_SECONDS = 60;

    /**
     * How long, in seconds, a Posters view with no filter and no search reuses its set while no file
     * changed. A title that was renamed or rated meanwhile keeps its place in the order that long.
     */
    public const int TITLE_SET_STAMP_SECONDS = 300;

    /**
     * How many titles one step of a slow sort of the Posters view reads, see
     * {@see \App\Web\Query\PreparedSortFiles}. A page that ends the sort waits for a step.
     */
    public const int TITLE_VALUES_STEP = 2000;

    /** How many file ids one step of a slow sort of Folder view's folders spans. */
    public const int FOLDER_VALUES_STEP = 25000;

    /** The most folders one request asks the values of, which app/folder-values keeps to. */
    public const int FOLDER_VALUES_MAX = 100;

    /** How long, in seconds, the values such a step wrote serve the blocks of an open view. */
    public const int TITLE_VALUES_KEPT_SECONDS = 3600;

    /** The looks a folder row of the media table takes, see `ui.folder_row_style`. */
    public const array FOLDER_ROW_STYLES = ['normal', 'dim', 'shaded', 'accent'];

    /**
     * The row limits Tree view's Expand All offers, see `ui.tree_expand_all_rows`. The highest
     * is the one the browser stayed smooth at on the largest library measured, which
     * docs/VIRTUAL_SCROLL.md describes where it explains Expand All.
     */
    public const array TREE_EXPAND_ALL_ROW_LIMITS = [5000, 10000, 25000, 50000];

    /** The sizes the Posters view draws its cards at. */
    public const array POSTERS_CARD_SIZES = ['small', 'medium', 'large'];

    /**
     * The most files a run holds for its folder rows to report a task total, see
     * {@see \App\Tasks\Jobs\JobFolderProgressRepository}. The browser asks again as files
     * finish, and totaling a run of 30,000 files on the reference library of 2026-10-20 cost 34 ms in
     * Python's `sqlite3`, so a larger run reports none.
     */
    public const int FOLDER_TASK_TOTAL_MAX_JOB_FILES = 20000;

    /** The most folder rows one folder task total request names. */
    public const int FOLDER_TASK_TOTAL_MAX_FOLDERS = 2000;

    /**
     * The most files one import may bring in, counted while
     * {@see \App\Web\Services\ImportPlanBuilder} expands the dropped selection.
     *
     * The count stops the folder walk early, so dropping a whole drive by mistake costs the
     * first 5,000 files rather than a walk of the entire disk. A larger import goes in
     * batches.
     */
    public const int IMPORT_MAX_FILES = 5000;

    /**
     * The largest request body the app reads and decodes, in bytes. A streamed upload is not
     * one. The largest body a page posts is a select all, which names every file the table
     * matches by id, and the page sends those ids as JSON numbers, about 7 bytes a file. The
     * limit holds a select all over 1,000,000 files, whose body is at most 7.6 MB, which as
     * strings would be 9.5 MB.
     */
    public const int REQUEST_BODY_MAX_BYTES = 8 * 1024 * 1024;

    /**
     * The largest request body the app decodes for a caller that has not signed in and presented
     * no valid API token. The sign-in, claim, and database recovery forms post a few hundred
     * bytes, and the address the sign-in form returns to is the longest field in them.
     */
    public const int REQUEST_BODY_SIGNED_OUT_MAX_BYTES = 64 * 1024;

    /**
     * The most members one object of a request body may have, and the most fields a form the app
     * parses itself. PHP looks through the keys that share a slot one by one, so decoding an object
     * of keys chosen to share one takes time that grows with the square of their number: 0.25 s
     * for 20,000 and minutes for the 500,000 that fit in a body. A list has no keys, so a select
     * all, which is a list of ids, is not held to this. PHP holds a form it parses to
     * `max_input_vars` for the same reason.
     */
    public const int REQUEST_BODY_MAX_OBJECT_MEMBERS = 20_000;

    /** The most files one browser upload may carry. A larger selection uploads in batches. */
    public const int UPLOAD_MAX_FILES = 1000;

    /**
     * The most paths one copy, cut or drag out of the media table carries. A larger
     * selection is refused rather than cut short. `selection-paths.js` mirrors it as
     * `SELECTION_PATHS_MAX`, and `MirroredConstantsTest` keeps the two equal.
     */
    public const int SELECTION_PATHS_MAX = 10000;

    /**
     * The most files Bulk Rename opens on. The dialog draws a row of about 5 KB for each file
     * and reads each one, so 5,000 files took 5.6 s and 25 MB of markup on a large library,
     * and 10,000 ran PHP out of memory. A larger selection, or folder, is refused with
     * a sentence that says so before any file is read.
     */
    public const int BULK_RENAME_MAX_FILES = 5_000;

    /**
     * The size of one upload chunk in bytes. It stays below PHP's default `post_max_size`
     * of 8M and most reverse proxy limits.
     */
    public const int UPLOAD_CHUNK_BYTES = 4 * 1024 * 1024;

    /**
     * How long an upload task waits without receiving a byte before it gives up on the
     * files still missing. A closed tab looks like silence, and ten minutes leaves a slow
     * connection room for several retries.
     */
    public const int UPLOAD_IDLE_TIMEOUT_SECONDS = 600;

    /** How often an upload task checks its staging files for new bytes. */
    public const int UPLOAD_POLL_INTERVAL_MICROS = 500000;

    /** The most received subtitles one browser session may hold before applying them. */
    public const int SUBTITLE_RECEIVED_MAX_FILES = 100;

    /** The largest received subtitle in bytes. */
    public const int SUBTITLE_RECEIVED_MAX_BYTES = 64 * 1024 * 1024;

    /** Received subtitles expire one day after their last transfer. */
    public const int SUBTITLE_RECEIVED_MAX_AGE_SECONDS = 86400;

    /**
     * The large tables {@see \App\Core\Database\QueryPlanAuditor} watches. A full scan of
     * one, or an index lookup that skips a key column, logs a warning. Small lookup tables
     * are left out on purpose.
     *
     * @var list<string>
     */
    public const array QUERY_PLAN_SCAN_WATCHLIST = [
        'job_listed_files',
        'job_files',
        'media_files',
        'media_items',
        'media_title_details',
        'media_titles',
        'media_title_tags',
        'mediaserver_titles',
        'mediaserver_volumes',
        'mediaserver_entries',
        'mediaserver_files',
    ];

    /**
     * Column sets per table that an index lookup must use in full.
     *
     * When a statement tests every column of a set with `=`, the plan's index lookup must
     * use all of them. Using only the first, such as `job_id` alone, means SQLite skipped
     * the right index. {@see \Tests\Unit\Core\Database\PartialIndexKeySetCoverageTest}
     * requires every partial index in the schema to be listed here.
     *
     * @var array<string, list<list<string>>>
     */
    public const array QUERY_PLAN_KEY_SETS = [
        'job_listed_files' => [
            // idx_job_listed_files_media is partial on `media_file_id > 0`, so a lookup must also
            // say `AND media_file_id > 0` literally to use it.
            ['media_file_id', 'job_id'],
            // idx_job_listed_files_job_file is partial on `job_file_id IS NOT NULL`, which an `=`
            // or an `IN` on the column satisfies.
            ['job_file_id'],
        ],
        'job_files' => [
            // idx_job_files_job_media is partial on `media_file_id > 0`, so a lookup must
            // also say `AND media_file_id > 0` literally to use it.
            ['job_id', 'media_file_id'],
            // idx_job_files_job_path is partial on `media_file_id = 0`, so a lookup must also
            // say `AND media_file_id = 0` literally to use it.
            ['job_id', 'file_path'],
            // idx_job_files_new_media is partial on `new_media_file_id IS NOT NULL`, which an `=`
            // or an `IN` on the column satisfies.
            ['new_media_file_id'],
        ],
        'media_title_tags' => [
            ['media_title_id', 'tag_id'],
            ['tag_id', 'media_title_id'],
        ],
    ];

    /**
     * How many SQL statements each {@see \App\Core\Database\SqliteConnection} remembers as
     * already checked, so each is checked once.
     */
    public const int QUERY_PLAN_AUDIT_MEMO_MAX = 256;

    /**
     * The tables whose size grows with the library, with their approximate row counts on a
     * 140,000-file library.
     *
     * {@see \Tests\PHPStan\Rules\BulkReadMustBeBoundedRule} requires a read of one of these
     * to be bounded. A read can use the right index and still return a third of the library,
     * which is why this list differs from {@see QUERY_PLAN_SCAN_WATCHLIST}. The counts show
     * why each table is here.
     *
     * @var array<string, int>
     */
    public const array LIBRARY_SCALED_TABLES = [
        'mediaserver_files' => 338_000,
        'mediaserver_entries' => 320_000,
        'mediainfo_audio_tracks' => 141_800,
        'media_files' => 137_400,
        'mediainfo_general_tracks' => 137_000,
        'media_items' => 133_000,
        'mediamanager_files' => 126_200,
        'media_entry_items' => 125_800,
        'media_entries' => 125_400,
        'mediamanager_entries' => 115_000,
        'media_entry_people' => 103_000,
        'mediainfo_text_tracks' => 88_600,
        'mediainfo_video_tracks' => 73_600,
        'media_title_people' => 67_400,
        'mediainfo_music_tags' => 59_800,
    ];

    /**
     * Columns whose `=` or `IN` test limits a read to a handful of rows, because the column
     * identifies a row or a small group.
     *
     * The largest group per column on a 140,000-file library:
     *
     * | column               | distinct values | biggest group |
     * |----------------------|-----------------|---------------|
     * | `media_file_id`      | about one per row |   1 to 50   |
     * | `media_item_id`      | 134,000         |        43     |
     * | `media_entry_id`     | 126,000         |        78     |
     * | `file_path`          | 138,000         |         4     |
     * | `media_title_id`     | 13,800          |     1,400     |
     * | `title_path`         | one per title   |         1     |
     * | `directory`          | 15,400          |     1,000     |
     * | `library_id`         | 13              |    63,400     |
     * | `connection_id`      | 4               |    105,000    |
     *
     * `directory` holds one folder's files, so an `=` test on it is small. A path range over
     * a whole subtree is not.
     *
     * `title_path` names one title, as `media_title_id` does: it is unique in `media_titles`, whose
     * 69,545 rows on a 1,077,000-file library are each their own group, and a read that joins
     * from it reaches the files of that one title.
     *
     * `library_id` and `connection_id` are left out on purpose, although they end in `_id`.
     * Each selects a whole library's worth of rows.
     *
     * Measure a column's largest group before adding it here.
     *
     * @var list<string>
     */
    public const array ROW_IDENTIFYING_COLUMNS = [
        'id',
        'file_path',
        'directory',
        'media_file_id',
        'new_media_file_id',
        'media_item_id',
        'media_entry_id',
        'media_title_id',
        'title_path',
        'media_group_id',
        'preset_id',
        'schedule_id',
        'tag_id',
    ];

    /**
     * How long the app remembers which fields hold a value anywhere in the library, in
     * seconds. It drives the gray dot beside an empty field in the filter builder, so being
     * an hour out of date costs little. Each web worker keeps its own copy.
     * See {@see \App\Core\Cache\CacheNamespace::ttlSeconds()}.
     */
    public const float FIELD_POPULATION_CACHE_TTL_SECONDS = 3600.0;

    /**
     * How long the app remembers what the disk says about where its temp, trash, and transcode
     * folders lie among the library paths, in seconds. See
     * {@see \App\Library\Exclusions\AppFolderPlaces}.
     */
    public const float APP_FOLDER_PLACE_TTL_SECONDS = 300.0;

    // Logging.

    /**
     * {@see \App\Core\Logging\FileLogSink} rechecks its file's size on disk after this many
     * bytes are written, to notice other processes writing to the same file. A log can
     * run this far past its size limit before it rotates.
     */
    public const int LOG_SINK_SIZE_RECHECK_BYTES = 262144;

    /**
     * {@see \App\Core\Logging\FileLogSink} also rechecks its file after this many seconds, so
     * a quiet log notices when its file was rotated or deleted.
     */
    public const int LOG_SINK_RECHECK_SECONDS = 60;

    /** The longest line {@see \App\Core\Logging\LiveLogSink} writes to a job's live file. */
    public const int LIVE_LOG_MAX_LINE_CHARACTERS = 2000;

    /** The size at which a job's live file is moved aside and started again. */
    public const int LIVE_LOG_MAX_BYTES = 20 * 1024 * 1024;

    /** How long one touch of a job's watch file keeps its debug lines coming to the viewer. */
    public const int LIVE_LOG_WATCH_SECONDS = 10;

    /** How often a job's process looks at its watch file, because the logger asks before every line. */
    public const float LIVE_LOG_WATCH_RECHECK_SECONDS = 2.0;

    /** A live file this old with no run left to remove it is left from a crash, and the next run's end removes it. */
    public const int LIVE_LOG_STALE_SECONDS = 86400;

    /**
     * The most a job's child processes keep for its saved log, in bytes, through
     * {@see \App\Core\Logging\JobChildLog}. Their later lines reach the live log and the log
     * files only. The job's own lines are capped at 20,000.
     */
    public const int JOB_CHILD_LOG_MAX_BYTES = 8 * 1024 * 1024;

    /**
     * How long {@see \App\Core\Logging\BootError} waits for a log file's lock before it appends
     * without it. A sink holds the lock for one line, so a wait this long means the holder is
     * this process, interrupted under its own lock, or a process that is stuck.
     */
    public const float BOOT_ERROR_LOCK_WAIT_SECONDS = 2.0;

    /** How often {@see \App\Core\Logging\BootError} asks again for a lock it is waiting on. */
    public const int BOOT_ERROR_LOCK_RETRY_MICROSECONDS = 10000;

    /**
     * The most of a stopped run's live log {@see \App\Tasks\Logging\StoppedRunLog} keeps as its
     * saved log, in bytes, from the end. The live log holds up to twice
     * {@see LIVE_LOG_MAX_BYTES}, and the copy is read and merged inside the request that
     * cancels the run, under the web server's memory limit.
     */
    public const int STOPPED_RUN_LOG_MAX_BYTES = 8 * 1024 * 1024;

    /** How often a running ffmpeg or mkvmerge reports its progress to a viewer asking for detail. */
    public const int TOOL_PROGRESS_DETAIL_INTERVAL_SECONDS = 10;

    /**
     * How old the first line of a log may get before {@see \App\Core\Logging\FileLogSink}
     * rotates it, whatever its size. Only a rotated log can expire, so without this a slow
     * log would keep every line forever. A line lives at most `logging.retention_days`
     * plus this.
     */
    public const int LOG_ROTATION_AGE_DAYS = 7;

    /**
     * How long after its rotation a log archive waits before it is compressed. Another
     * process appending to the log keeps writing into the renamed file until its own sink
     * rechecks, at most {@see self::LOG_SINK_RECHECK_SECONDS} later. Compressing sooner
     * deletes the file under those lines, so this is twice that recheck.
     */
    public const int LOG_ARCHIVE_SETTLE_SECONDS = 2 * self::LOG_SINK_RECHECK_SECONDS;

    /**
     * How long {@see \App\Core\Logging\FileLogSink} stops writing after two failed writes
     * before it tries again, so a log that was briefly unwritable recovers without a
     * restart.
     */
    public const int LOG_SINK_RETRY_COOLDOWN_SECONDS = 60;

    /**
     * The bytes {@see \App\Core\Utils\GzipFile} reads or writes at a time, so compressing
     * a large log or backup never loads the whole file into memory.
     */
    public const int ARCHIVE_CHUNK_BYTES = 262144;

    /**
     * How old a `*.tmp` file in the backup directory must be before
     * {@see \App\Backup\BackupService} deletes it as abandoned. These are left behind
     * when a backup or restore is killed partway. An hour is far longer than either takes.
     */
    public const int BACKUP_SCRATCH_TTL_SECONDS = 3600;

    /** Time limit for Clean Up Tabularr Data. It checks many files but moves few. */
    public const int SYSTEM_FILE_CLEANUP_RUN_TIME_LIMIT_SECONDS = 1800;

    /**
     * Time limit for Measure Folder Sizes, the Measure again button on Settings,
     * Tasks. It walks the trash directory, which can hold a whole library's worth of files.
     */
    public const int SYSTEM_MEASURE_FOLDER_SIZES_RUN_TIME_LIMIT_SECONDS = 1800;
    /** Matcher Calibration runs without a time limit, because a whole-library run sends hundreds of thousands of requests. */
    public const int SYSTEM_MATCHER_CALIBRATION_RUN_TIME_LIMIT_SECONDS = 0;

    /**
     * Time limit for Change Media Location. None, because the move is one transaction and
     * a stop part way through rolls back everything it did.
     */
    public const int SYSTEM_CHANGE_MEDIA_LOCATION_RUN_TIME_LIMIT_SECONDS = 0;

    /**
     * Ids per DELETE statement for the trash and track edit records. The first retention run
     * after it is turned on can delete a large backlog, a purge can name every file of a
     * library, and SQLite limits a statement to 999 parameters.
     */
    public const int TRASH_RECORD_DELETE_CHUNK = 500;

    /** Maximum tracked files in a folder before its disk preview is skipped. */
    public const int TRASH_PREVIEW_DISK_CHECK_MAX_TRACKED = 2_000;
    /** Maximum disk entries inspected by one trash preview. */
    public const int TRASH_PREVIEW_DISK_CHECK_MAX_ENTRIES = 5_000;
    /** Maximum elapsed milliseconds spent walking a folder for a trash preview. */
    public const int TRASH_PREVIEW_DISK_CHECK_DEADLINE_MS = 1_500;

    /**
     * The size at which {@see \App\Tasks\Housekeeping\RuntimeLogCapper} truncates a raw runtime
     * log, such as `worker-bootstrap.log`, `background-runner.log` or `migrate.log`.
     * Nothing else rotates these files. They normally stay small.
     */
    public const int RUNTIME_LOG_MAX_BYTES = 16777216;

    /**
     * How long a Windows per-job `worker-<id>.log` is kept. Windows writes one per job, and
     * each is read when its job ends.
     */
    public const int WORKER_BOOTSTRAP_LOG_TTL_SECONDS = 604800;

    /**
     * How old an abandoned per-process temp directory must be before it is deleted.
     * {@see \App\Core\Utils\TempPathProvider} creates one per process. The process must
     * also have exited, so a long scan keeps its own.
     */
    public const int TEMP_SWEEP_MIN_AGE_SECONDS = 86400;

    /**
     * Free space a task needs on top of the source file's size before it starts, since the
     * output is about the source's size. A task on a full disk then fails at once and says
     * why, rather than after an hour of encoding. A video, an audio file, or a disc image keeps
     * it free, and a subtitle, an NFO or other text file, or a picture needs only its own size, as
     * {@see \App\Core\Files\RoomKind} says.
     */
    public const int TEMP_FREE_SPACE_MARGIN_BYTES = 268435456;

    // File Naming ({@see \App\Core\Files\FileNameShortener}).

    /** A fitted episode name keeps at least five title characters. */
    public const int FILE_NAME_EPISODE_MIN_TITLE = 5;
    /** A fitted movie name keeps at least thirty title characters. */
    public const int FILE_NAME_MOVIE_MIN_TITLE = 30;
    /** A fitted series name keeps at least twenty title characters. */
    public const int FILE_NAME_SERIES_MIN_TITLE = 20;

    // File transfers ({@see \App\Core\Files\FileTransfer}).
    //
    // How every media file move, copy, trash and install behaves. A user chooses where
    // output is written through `temp_placement`, and may turn on `transfer.verify_full_hash`.
    // See docs/FILE_TRANSFER.md "Where output temp files live".

    /**
     * How many times a failed copy between drives is restarted from the beginning. A
     * partial copy is deleted rather than resumed, so two partial files never become one
     * corrupt one. A full disk or a permission error is never retried.
     */
    public const int TRANSFER_RETRY_ATTEMPTS = 3;

    /**
     * Seconds to wait before each retry. A share reconnecting or a NAS finishing a snapshot
     * takes tens of seconds, so the waits grow.
     *
     * @var list<int>
     */
    public const array TRANSFER_RETRY_BACKOFF_SECONDS = [2, 8, 30];

    /** How much a copy reads and writes at a time. */
    public const int TRANSFER_COPY_CHUNK_BYTES = 8388608;

    /** How many bytes each sampled verification window covers. */
    public const int TRANSFER_VERIFY_WINDOW_BYTES = 1048576;

    /**
     * How many windows a copy's verification samples: the first, the last, and the rest
     * spaced evenly between. It re-reads at most 8 MiB of a file of any size. A damaged
     * byte outside every window is caught only by `transfer.verify_full_hash`.
     */
    public const int TRANSFER_VERIFY_WINDOW_COUNT = 8;

    /**
     * How long a transfer runs before it reports progress. A quick rename or copy reports
     * nothing, and a long copy over the network does not look hung.
     */
    public const int TRANSFER_PROGRESS_AFTER_SECONDS = 5;

    /** The shortest gap between two progress reports from one transfer. */
    public const int TRANSFER_PROGRESS_MIN_INTERVAL_SECONDS = 2;

    /**
     * One piece of a checksum read, 1 MiB, so a read holds about 4 MB of memory whatever the
     * file's size. On a lab guest a whole read ran at the disk's speed with pieces of 256 KiB to
     * 4 MiB, and the run asks about Stop and the speed limit between two pieces.
     */
    public const int CHECKSUM_READ_CHUNK_BYTES = 1_048_576;

    /**
     * How long a rename that changes only letter case waits for a network share to forget
     * the old name. Over CIFS from Linux, the share can report the rename as done while
     * doing nothing until its cache expires, which took one second when measured.
     */
    public const int TRANSFER_CASE_RENAME_WAIT_SECONDS = 5;

    /** How often that wait checks again. */
    public const int TRANSFER_CASE_RENAME_POLL_MICROSECONDS = 50000;

    /**
     * How long the app waits to see a rename that Sonarr or Radarr made on another host.
     * Linux holds an NFS attribute for 3 to 60 seconds by default. Opening the directory
     * shows the rename at once over NFS, so the deadline covers a client that does not ask
     * again. See {@see \App\Core\Files\RemoteRenameWait}.
     */
    public const int REMOTE_RENAME_WAIT_SECONDS = 60;

    /** How often that wait checks again. */
    public const int REMOTE_RENAME_POLL_MICROSECONDS = 250000;

    /**
     * How long a video preview's stream directory may sit unused before it is deleted. A
     * closed tab leaves it behind. A stream still playing is never deleted, and a deleted
     * one is rebuilt on demand.
     */
    public const int HLS_SESSION_SWEEP_MIN_AGE_SECONDS = 86400;

    /**
     * How much a video preview's stream directory may hold before its ffmpeg is stopped: so many
     * times the size of the video, and at least this much.
     */
    public const int HLS_OUTPUT_MAX_TIMES_SOURCE = 3;
    public const int HLS_OUTPUT_MIN_LIMIT_BYTES = 68719476736;

    /** The free space under which a running stream is stopped. */
    public const int HLS_MIN_FREE_BYTES = 1073741824;

    /** How long after its last byte a directory counts as no longer written to. */
    public const int HLS_OUTPUT_QUIET_SECONDS = 60;

    /** How often a running stream's directory is measured. */
    public const int HLS_OUTPUT_CHECK_SECONDS = 2;

    /**
     * How long a video or audio preview's session may go without a sign that its player is still
     * open before its conversion is stopped and its folder deleted. An open player says so every
     * {@see HLS_ALIVE_SECONDS}, paused or not, so only a player that went away without saying so,
     * as a crashed browser, a dropped network, or a computer that went to sleep does, is ended.
     */
    public const int HLS_IDLE_SECONDS = 300;

    /** How often an open player says that it is still open. The browser holds the same figure. */
    public const int HLS_ALIVE_SECONDS = 60;

    /** How often the sessions are checked for a player that went away. */
    public const int HLS_IDLE_CHECK_SECONDS = 30;

    // Embedded text cache ({@see \App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache}).
    //
    // Text subtitle tracks extracted from videos for the subtitle editor, kept under the
    // runtime directory. Every entry is derived, so deleting one costs one more extraction.

    /** The most disk space the cache may hold before the least recently used videos are deleted. */
    public const int EMBEDDED_TEXT_CACHE_MAX_BYTES = 268435456;

    /** How long a video's extracted tracks are kept after they were last read. */
    public const int EMBEDDED_TEXT_CACHE_MAX_AGE_SECONDS = 604800;

    /**
     * The largest PGS stream the cache keeps for the player beside its timing. A larger one
     * keeps its timing alone. 99% of the reference library's PGS tracks are under 65 MB.
     */
    public const int EMBEDDED_TEXT_CACHE_MAX_IMAGE_TRACK_BYTES = 67108864;

    /**
     * How long an extraction may run before it is stopped. One pass over a 41.5 GB remux on
     * a network share took 15 minutes when measured on 2026-09-27.
     */
    public const int EMBEDDED_TEXT_EXTRACTION_TIMEOUT_SECONDS = 3600;

    /**
     * How long the probe of one script task file may run, once the app has started in it, before
     * the file is answered as not loading. A file that only declares a class loads in well under
     * a second.
     */
    public const int SCRIPT_TASK_PROBE_TIMEOUT_SECONDS = 10;

    /**
     * How long the app may take to start in the probe of a script task file. It bounds a child
     * that hangs in its own start, and running past it says nothing about the file.
     */
    public const int SCRIPT_TASK_PROBE_START_SECONDS = 120;

    /**
     * How often the background runner compares each script task file's size and modified
     * time with what it saw before. A file hashes only when they differ.
     */
    public const int SCRIPT_TASK_WATCH_INTERVAL_SECONDS = 60;

    /**
     * The most disk space one extraction may take before it is stopped. The text of a film is
     * under 1 MB, and the subtitle pictures of a remux with thirty tracks about 2 GB.
     */
    public const int EMBEDDED_TEXT_EXTRACTION_MAX_BYTES = 4294967296;

    /** The most of one embedded track a page is sent. */
    public const int EMBEDDED_SUBTITLE_STREAM_MAX_BYTES = 268435456;

    /** How long a failed extraction is reported before the next request tries again. */
    public const int EMBEDDED_TEXT_FAILURE_RETRY_SECONDS = 300;

    /**
     * How long a started extraction counts as running before its worker holds the lock. A
     * request inside this window waits for the worker rather than starting another one.
     */
    public const int EMBEDDED_TEXT_START_GRACE_SECONDS = 30;

    /** Maximum simultaneous embedded subtitle demux workers across requests. */
    public const int EMBEDDED_TEXT_MAX_WORKERS = 2;

    /** Initial advisory track diagnosis heuristics. */
    public const int TRACK_ISSUE_MIN_REFERENCE_CUES = 100;
    public const int TRACK_ISSUE_MIN_FORCED_CUES = 50;
    public const float TRACK_ISSUE_FORCED_RATIO = 0.5;
    public const float TRACK_ISSUE_SPARSE_RATIO = 0.1;
    public const float TRACK_ISSUE_FULL_DIALOGUE_COVERAGE = 0.9;
    public const int TRACK_ISSUE_TIMING_TOLERANCE_MS = 500;
    public const int TRACK_ISSUE_VIDEO_TOLERANCE_MS = 2000;

    /** Upper bound on a cached track read for compact content analysis. */
    public const int EMBEDDED_SUBTITLE_ANALYSIS_MAX_TRACK_BYTES = 16777216;

    // Edit Subtitles preview column ({@see \App\Web\Controllers\SubtitlePreviewController}).

    /** The largest subtitle file any reader takes. Karaoke with typesetting reaches about 20 MB. */
    public const int SUBTITLE_MAX_BYTES = 33554432;

    /** The most cues one subtitle may hold. A film has about 1,500, and each takes about 1.7 KB to parse. */
    public const int SUBTITLE_MAX_CUES = 100000;

    /** The largest external subtitle file the preview column reads. */
    public const int SUBTITLE_PREVIEW_MAX_FILE_BYTES = 16777216;

    /** The most text the preview column's raw view shows, cut at a line break. */
    public const int SUBTITLE_PREVIEW_RAW_LIMIT_BYTES = 2097152;

    /**
     * How long a session file is kept after its last request. A file holding a sign-in is
     * kept longer, until its own deadline. See {@see \App\Tasks\Housekeeping\SessionFileSweeper}.
     */
    public const int SESSION_FILE_TTL_SECONDS = 604800;

    /**
     * How long a leftover file from a retired process must sit unused before
     * {@see \App\Tasks\Housekeeping\RetiredArtifactRemover} deletes it. The day covers an upgrade
     * whose old process is still running.
     */
    public const int RETIRED_ARTIFACT_MIN_AGE_SECONDS = 86400;

    /** The bytes a text setting from an imported file may hold. The longest the app writes is a few kilobytes. */
    public const int STORED_TEXT_MAX_BYTES = 65_536;

    /**
     * The gzip level {@see \App\Core\Utils\GzipFile} uses for logs and backups. At 6, a
     * 5.5 GB library database compresses to about 22 percent in about 45 seconds. Level 1
     * reaches only 29 percent.
     */
    public const int ARCHIVE_COMPRESSION_LEVEL = 6;

    /**
     * How far a backup archive may inflate in a restore: so many times its own size, and at least
     * this much. Five backups of libraries of 100,000 files inflate to 4.3 to 5.5 times, a table of
     * one repeated path to 14, and the 35 KB archive of an empty database to 45.
     */
    public const int BACKUP_INFLATE_MAX_TIMES_ARCHIVE = 30;
    public const int BACKUP_INFLATE_MIN_LIMIT_BYTES = 268435456;

    /**
     * The bytes {@see \App\Core\Logging\LogTailReader} returns per refresh of the live log
     * on Settings, Logs. A larger burst arrives over the next few refreshes.
     */
    public const int LOG_TAIL_CHUNK_BYTES = 65536;

    /**
     * How much of the end of a log file {@see \App\Core\Logging\LogTailReader} shows when
     * the live log first opens.
     */
    public const int LOG_TAIL_INITIAL_WINDOW_BYTES = 262144;

    /** The default and maximum rows per page on the file inventory in Settings, Logs, and the sizes it offers. */
    public const int LOG_FILES_PAGE_SIZE = 25;
    public const int LOG_FILES_MAX_PER_PAGE = 100;

    /** @var list<int> */
    public const array LOG_FILES_PAGE_SIZES = [25, 50, 100];

    /** The rows per page on Settings, Events, and the maximum a request value is clamped to. */
    public const int EVENTS_DEFAULT_PER_PAGE = 25;
    public const int EVENTS_MAX_PER_PAGE = 200;

    /**
     * How many results the settings search shows at once. Each result reads one stored
     * value, so this is also what each keystroke costs.
     */
    public const int SETTINGS_SEARCH_RESULT_LIMIT = 24;

    /**
     * The rows per page on Settings, Trash, and the maximum. Each trash row checks a file
     * that is often on a network share, so it is set apart from the Events pair.
     */
    public const int TRASH_DEFAULT_PER_PAGE = 25;
    public const int TRASH_MAX_PER_PAGE = 200;

    /**
     * The page sizes every paged settings table offers.
     *
     * @var list<int>
     */
    public const array SETTINGS_TABLE_PAGE_SIZES = [10, 25, 50, 100, 200];

    /**
     * The folders per page in the path dialog's title folder exceptions list. Each row draws
     * one dropdown, so a page stays short enough to open at once.
     */
    public const int TITLE_FOLDER_EXCEPTIONS_PAGE_SIZE = 50;

    /**
     * The subtitles on one page of New Subtitles when the person has not picked another size from
     * the page's menu. A small page draws quickly, and a person who works through a long series
     * picks a larger one.
     */
    public const int NEW_SUBTITLES_PAGE_SIZE = 25;

    /** The sizes the per-page menu of New Subtitles offers. */
    public const array NEW_SUBTITLES_PAGE_SIZES = [25, 50, 100];

    /**
     * The most files of one Edit Subtitles run that its Move to Trash step left where they are that
     * the dialog's sentence reads, which is more than a person selects in Edit Subtitles, so a large
     * run still says how many files waited without reading every one.
     */
    public const int SUBTITLE_TRASH_WAITS_READ_FILES = 500;

    /**
     * The most subtitles Mark as Checked marks inside the request, and above which the New
     * Subtitles page runs it as Mark New Subtitles as Checked. Measured on 2026-11-29, 2,000 track
     * rows take 0.2 seconds and 40 MB in the request, and every subtitle file is also read from
     * its drive, which takes seconds for 2,000 files on a network share.
     */
    public const int NEW_SUBTITLES_MARK_IN_A_TASK_ABOVE = 2000;

    /** Mark New Subtitles as Checked has no limit, because a stop leaves the rest waiting and a person would only start it again. */
    public const int SYSTEM_MARK_NEW_SUBTITLES_CHECKED_RUN_TIME_LIMIT_SECONDS = 0;

    /** Empty leaves Mark New Subtitles as Checked without the filters of the page and fails validation. */
    public const string SYSTEM_MARK_NEW_SUBTITLES_CHECKED_FILTER = '';

    /** Read New Subtitles has no limit, because a stop leaves the rest for its next run, which the background runner starts at once. */
    public const int SYSTEM_READ_NEW_SUBTITLES_RUN_TIME_LIMIT_SECONDS = 0;

    /**
     * How many rows of New Subtitles Read New Subtitles reads before it tells the open pages and
     * asks again whether a library scan has started. A subtitle file takes about 0.2 seconds to
     * read, so a batch takes about 2 seconds, which a scan that starts waits at most.
     */
    public const int NEW_SUBTITLES_READ_BATCH = 10;

    /**
     * How long Read New Subtitles waits at its end for the videos whose tracks its reads started
     * to extract, so it reads those tracks too. Extracting the text tracks of a video takes
     * seconds to a minute, and a track still waiting after this stays Not Read until the page reads it.
     */
    public const int NEW_SUBTITLES_READ_EXTRACTION_WAIT_SECONDS = 300;

    /** How often Read New Subtitles looks again at the extractions it waits for. */
    public const int NEW_SUBTITLES_READ_EXTRACTION_LOOK_SECONDS = 5;

    /** Read Audio for Subtitle Checks has no limit, because a stop leaves the rest asked for, which its next run reads. */
    public const int SYSTEM_READ_SPEECH_PROFILES_RUN_TIME_LIMIT_SECONDS = 0;

    /**
     * The percentile of a track's power values that a speech profile's loudest byte stands for.
     * The prototype of the method measured profiles with it, and the loudest single value would
     * let one crash or click push every other value down.
     */
    public const float SPEECH_PROFILE_LOUDEST_PERCENTILE = 99.9;

    /**
     * The zlib level a speech profile is kept at in runtime.db. Measured on 34 profiles, level 6
     * keeps 255 KB for each hour of audio against 352 KB uncompressed, and level 9 saves nothing more.
     */
    public const int SPEECH_PROFILE_COMPRESSION_LEVEL = 6;

    /**
     * How often a speech profile read asks whether a library scan started or the run was
     * canceled, which ends the read. A read of a film takes from ten seconds to a few minutes.
     */
    public const int SPEECH_PROFILE_READ_STOP_LOOK_SECONDS = 2;

    /**
     * The shortest time between two updates of how many minutes of a video's audio a speech
     * profile read has read, which a Sync to Audio step that waits on the read shows. An update
     * goes out only when a whole minute more is read, and a slow read of a long film reads a
     * minute of audio in about two seconds, so this keeps the hub to one update every few seconds.
     */
    public const int SPEECH_PROFILE_READ_PROGRESS_SECONDS = 5;

    /**
     * Words in an audio track's name, lower case, that mark it as a commentary or a description
     * for people who cannot see the picture, which a speech profile never reads, because neither
     * is the film's own speech. A name with the capital letters AD is one too.
     *
     * @var list<string>
     */
    public const array SPEECH_NARRATION_TRACK_WORDS = [
        'commentary', 'commentaries', 'comment', 'kommentar', 'commentaire', 'comentario', 'commento',
        'description', 'descriptive', 'described', 'audiodeskription', 'audiodescription', 'audiodescripción',
        'audiodescrição', 'audiodescrizione', 'narration', 'narrated', 'visually impaired',
    ];

    /**
     * Ask the Subtitle Manager has no limit of its own, because each sync it waits for has its
     * own, {@see self::SUBTITLE_RESYNC_WAIT_SECONDS}, and a stop leaves the rest unsent.
     */
    public const int SYSTEM_ASK_SUBTITLE_MANAGER_RUN_TIME_LIMIT_SECONDS = 0;

    /** Empty leaves Ask the Subtitle Manager without the requests of the page and fails validation. */
    public const string SYSTEM_ASK_SUBTITLE_MANAGER_REQUESTS = '';

    /**
     * The names under a path the exceptions list stats per request, when the index has
     * never seen them. A stat over SMB took 2.1 ms, so 200 cost about 0.4 s. A name past the
     * limit is judged by its extension instead.
     */
    public const int TITLE_FOLDER_EXCEPTIONS_STAT_LIMIT = 200;

    /**
     * How often a Sonarr, Radarr or Lidarr pass reads the connection's root folders for the
     * title folder warning. A failed read counts too, so a service that is down costs one
     * timeout per interval rather than one per pass.
     */
    public const int TITLE_FOLDER_ROOT_FOLDER_READ_SECONDS = 900;

    /** The rows a Title Tags pane shows per page until the viewer picks another size. */
    public const int TITLE_TAG_VIEW_PAGE_SIZE = 25;

    /** @var list<int> */
    public const array TITLE_TAG_VIEW_PAGE_SIZES = [10, 25, 50, 100, 250, 500];

    public const int TITLE_TAG_VIEW_MAX_PAGE_SIZE = 500;

    /**
     * How long a repeating event is counted on the same row rather than adding a new one
     * ({@see \App\Core\Events\EventFlusher}). The same condition an hour later gets a new
     * row.
     */
    public const int EVENTS_COALESCE_WINDOW_MINUTES = 15;

    /**
     * The shortest time between two landings of a running task's buffered events, in seconds
     * ({@see \App\Tasks\Execution\Support\TaskProgressReporter}). A run's first progress
     * write lands them at once.
     */
    public const float EVENTS_RUN_FLUSH_INTERVAL_SECONDS = 30.0;

    /**
     * The shortest time between two landings a warning or an error makes in a command-line
     * process, in seconds ({@see \App\Core\Events\EventFlusher::flushFault()}). A repeat inside
     * it waits in the buffer as one entry with a count.
     */
    public const float EVENTS_FAULT_FLUSH_SECONDS = 1.0;

    /**
     * The largest combined job log {@see \App\Tasks\Logging\TaskLogStitcher} shows in the
     * task detail view. It keeps the web request within its memory limit and the log small
     * enough for a browser. A file past the limit is listed as omitted, and its own log
     * still opens on its own.
     */
    public const int TASK_LOG_STITCH_MAX_BYTES = 33554432;

    /**
     * Per-file logs {@see \App\Tasks\Logging\TaskLogStitcher} reads at a time while
     * combining them.
     */
    public const int TASK_LOG_STITCH_FETCH_CHUNK = 500;

    /**
     * The lowest `memory_limit_mb` a task may set. A large library scan needs about 320 MB
     * for its file list alone, and a mistyped small value would crash the worker.
     */
    public const int TASK_WORKER_MEMORY_LIMIT_MIN_MB = 256;

    /**
     * The memory limit a task worker runs under when its task sets no `memory_limit_mb` of
     * its own, applied by {@see \App\Tasks\Execution\WorkerMemoryLimit}. Without it a
     * worker inherits PHP's default of 128M.
     *
     * A run over the whole of a large library peaked at 354 MB in the task worker.
     * 768 MB leaves about twice that for library growth. Measure a complete run again
     * before changing it.
     *
     * It is a limit rather than a reservation, so a small run uses only what it needs.
     */
    public const int TASK_WORKER_MEMORY_LIMIT_DEFAULT_MB = 768;

    // System task option defaults.
    //
    // The option defaults the built-in system tasks in
    // {@see \App\Tasks\Execution\TaskRegistry} declare. Each task has its own const even
    // where values match, so tuning one never moves another. They override the
    // `tasks.default_*` settings for their task. See CODING_STANDARDS "Task options —
    // three tiers, one owner".

    /** `memory_limit_mb` for the scan tasks, applied by {@see \App\Tasks\Execution\WorkerMemoryLimit}. */
    public const int SYSTEM_SCAN_MEMORY_LIMIT_MB = 2048;

    /** The default elapsed-time budget for one user-task file. */
    public const int TASK_FILE_TIME_LIMIT_SECONDS = 3600;
    /** User task runs have no limit unless a higher option tier declares one. */
    public const int TASK_RUN_TIME_LIMIT_SECONDS = 0;
    /** Extra time a worker gets to stop cooperatively before the backstop acts. */
    public const int TASK_TIME_LIMIT_BACKSTOP_GRACE_SECONDS = 300;
    /**
     * How far past the true deadline a stored file deadline may run. Files that start
     * within this window reuse the stored value, so a fast task writes about once per window.
     */
    public const int TASK_DEADLINE_PUBLISH_HEADROOM_SECONDS = 300;

    /** Run time grows with the library. Stall and per-command limits guard stalled work. */
    public const int SYSTEM_SCAN_RUN_TIME_LIMIT_SECONDS = 0;
    public const int SYSTEM_REREAD_RELEASE_FACTS_RUN_TIME_LIMIT_SECONDS = 1800;
    public const int SYSTEM_MUSIC_CREDIT_REBUILD_RUN_TIME_LIMIT_SECONDS = 1800;
    public const bool SYSTEM_MUSIC_CREDIT_REBUILD_ALL_MUSIC = false;
    /** Run time grows with the library. Stall and per-command limits guard stalled work. */
    public const int SYSTEM_MEDIAINFO_SYNC_RUN_TIME_LIMIT_SECONDS = 0;
    /** Run time grows with the library. Stall and per-command limits guard stalled work. */
    public const int SYSTEM_REREAD_MEDIAINFO_RUN_TIME_LIMIT_SECONDS = 0;
    /** Run time grows with the files a fast scan left. Each read has its own time limit. */
    public const int SYSTEM_READ_DETAILED_MEDIAINFO_RUN_TIME_LIMIT_SECONDS = 0;
    /**
     * How often the schedule of Read Detailed MediaInfo asks whether a file waits, in minutes,
     * which is the shortest interval a schedule may have by default. The question is answered
     * from a partial index and costs nothing while no file waits, and a run that a library scan
     * paused starts again within this long after the scan.
     */
    public const int READ_DETAILED_MEDIAINFO_INTERVAL_MINUTES = 15;
    /**
     * How many files Read Detailed MediaInfo takes before it publishes their rows to open
     * pages and asks again whether a library scan has started.
     */
    public const int READ_DETAILED_MEDIAINFO_ROW_BATCH = 200;
    /** Every media server's Sync task shares this limit. */
    public const int SYSTEM_MEDIA_SERVER_SYNC_RUN_TIME_LIMIT_SECONDS = 7200;
    /** Get Recent Changes from Managers and Servers reads what changed since its last run, so an hour covers a large import. */
    public const int SYSTEM_RECENT_CHANGES_RUN_TIME_LIMIT_SECONDS = 3600;
    /** The config key of the one connection a run of Get Recent Changes from Managers and Servers reads. Empty reads every connection. */
    public const string SYSTEM_RECENT_CHANGES_ONLY_CONNECTION = '';

    /** Finish Restores updates one file through the connections that cover it. */
    public const int SYSTEM_FINISH_RESTORES_RUN_TIME_LIMIT_SECONDS = 120;
    /** Zero leaves Finish Restores without a file identity and fails validation. */
    public const int SYSTEM_FINISH_RESTORES_MEDIA_FILE_ID = 0;
    /** A restore that crosses filesystems copies the whole file, so its time grows with the file. */
    public const int SYSTEM_FILE_RESTORE_RUN_TIME_LIMIT_SECONDS = 0;
    /** Zero leaves Restore File Version without a version to restore and fails validation. */
    public const int SYSTEM_FILE_RESTORE_MEDIA_FILE_ID = 0;
    /** Clear Connection Data has no limit, because a large media server takes minutes and a stop only starts it again. */
    public const int SYSTEM_CONNECTION_DATA_CLEAR_RUN_TIME_LIMIT_SECONDS = 0;
    /** Delete Provider Details has no limit, because a large library's details take a minute and a stop leaves the rest. */
    public const int SYSTEM_DELETE_PROVIDER_DETAILS_RUN_TIME_LIMIT_SECONDS = 0;
    /** Purge Scanned Data has no limit, because a large library takes minutes and a stop leaves the rest for the next run. */
    public const int SYSTEM_PURGE_SCANNED_DATA_RUN_TIME_LIMIT_SECONDS = 0;
    /** Zero names no library, so a run purges a path or the orphaned files instead. */
    public const int SYSTEM_PURGE_SCANNED_DATA_LIBRARY_ID = 0;
    /** Empty names no path, so a run purges a library or the orphaned files instead. */
    public const string SYSTEM_PURGE_SCANNED_DATA_PATH = '';
    /** Off, so a run purges a library or a path unless its launch asks for the orphaned files. */
    public const bool SYSTEM_PURGE_SCANNED_DATA_ORPHANED_FILES = false;
    /** Empty removes nothing after the purge. */
    public const string SYSTEM_PURGE_SCANNED_DATA_THEN_REMOVE = '';
    /** Empty names nothing to remove after the purge. */
    public const string SYSTEM_PURGE_SCANNED_DATA_REMOVE_KEY = '';
    /** Empty purges a library, a path, or the orphaned files rather than the empty titles or the albums without audio or video. */
    public const string SYSTEM_PURGE_SCANNED_DATA_TITLES = '';
    /** Empty names no checked title, so Remove Empty Titles keeps every title that holds a person's tags or choices. */
    public const string SYSTEM_PURGE_SCANNED_DATA_TITLE_IDS = '';

    /**
     * How many files one transaction of a purge deletes, with every row that hangs off them.
     *
     * Each commit writes the pages its batch changed and passes the WAL's checkpoint threshold,
     * so a commit costs about as much as the deletes before it when batches are small. On a copy
     * of a library of 317,117 files, batches of 2,000 took 132 seconds for the files, and
     * batches of 10,000 took 65 seconds, holding the write lock about 2 seconds each, far under
     * the 30 seconds {@see self::SQLITE_BUSY_TIMEOUT_MS} lets another writer wait. A batch keeps
     * about 10,000 ids in memory, whatever the size of the library.
     */
    public const int PURGE_FILE_BATCH = 10_000;

    /**
     * How many titles one transaction of a purge deletes, with their items, entries, volumes and
     * every row that hangs off them, so a purge that stops between two leaves each title whole.
     *
     * The same copy's 22,852 titles took 72 seconds in batches of 200 and 47 seconds in batches
     * of 1,000, each holding the write lock about 2 seconds.
     */
    public const int PURGE_TITLE_BATCH = 1_000;


    /** How many trash copies with no recorded volume one Clean Up Tabularr Data pass asks about. */
    public const int TRASH_VOLUME_RECORD_BATCH = 5000;
    /** How many events one read of the trash copy adoption holds in memory. */
    public const int TRASH_ADOPTION_EVENT_BATCH = 500;
    /** How many owed trash records one read of Record Trash Moves holds in memory. */
    public const int OWED_TRASH_RECORD_PAGE = 500;
    /** How often the background runner looks for owed trash records whose run ended. */
    public const int OWED_TRASH_RECORD_LOOK_SECONDS = 15;
    /** How old an owed trash record of no run is before its move is taken as over, for a web process that lives on. */
    public const int OWED_TRASH_RECORD_UNOWNED_SECONDS = 3600;
    /** How often the background runner looks for renames whose run ended before it finished them. */
    public const int STOPPED_RENAME_LOOK_SECONDS = 15;
    /** The seconds until the next attempt after the first one that could not finish a rename of a stopped run. Each wait after it is twice as long. */
    public const int STOPPED_RENAME_FIRST_RETRY_SECONDS = 30;
    /** The longest time between two such attempts, so a disk that is back or a file that was closed is noticed soon. */
    public const int STOPPED_RENAME_LONGEST_RETRY_SECONDS = 900;
    /** A file that takes its name in a folder on another disk is copied, however long that takes, so Finish Stopped Renames has no limit. */
    public const int STOPPED_RENAME_RUN_TIME_LIMIT_SECONDS = 0;
    /** How many unfinished renames of stopped runs the Status page names before it counts the rest. */
    public const int STOPPED_RENAME_HEALTH_LIMIT = 5;
    /** Record Trash Moves stats files and puts a stopped Delete Title's files back. */
    public const int OWED_TRASH_RECORD_RUN_TIME_LIMIT_SECONDS = 21600;
    /** How many expired MediaInfo snapshots one delete statement of the history sweep removes. */
    public const int MEDIAINFO_HISTORY_PRUNE_BATCH = 1000;
    /** How long a person row no credit names stays unchanged before Prune History and Logs deletes it. */
    public const int UNLINKED_PERSON_GRACE_HOURS = 24;
    /** A restore that crosses filesystems copies the whole file, so its time grows with the file. */
    public const int SYSTEM_BACKUP_COPY_RESTORE_RUN_TIME_LIMIT_SECONDS = 0;
    /** Zero leaves Restore Backup Copy without a copy to restore and fails validation. */
    public const int SYSTEM_BACKUP_COPY_RESTORE_COPY_ID = 0;
    /** Record Trash Drives gives each trash folder its own bound, so it needs no limit of its own. */
    public const int SYSTEM_FIND_TRASH_FOLDERS_RUN_TIME_LIMIT_SECONDS = 0;
    /** Empty Trash gives each trash folder its own bound, so it needs no limit of its own. */
    public const int SYSTEM_TRASH_EMPTY_RUN_TIME_LIMIT_SECONDS = 0;
    /** The Trash page's search box. Empty matches every file name and folder. */
    public const string SYSTEM_TRASH_EMPTY_SEARCH = '';
    /** The Trash page's Source filter. Empty matches every source. */
    public const string SYSTEM_TRASH_EMPTY_SOURCE = '';
    /** The Trash page's Task filter. Empty matches every task. */
    public const string SYSTEM_TRASH_EMPTY_TASK = '';
    /** The checked rows as a JSON list of row keys. Empty names no selection, so the filters decide. */
    public const string SYSTEM_TRASH_EMPTY_SELECTION = '';
    /** Upgrade cleanup checks and moves the few files one webhook names. */
    public const int SYSTEM_CLEAN_UP_AFTER_UPGRADES_RUN_TIME_LIMIT_SECONDS = 120;
    public const int SYSTEM_UPDATE_LIBRARY_STATISTICS_RUN_TIME_LIMIT_SECONDS = 300;
    /**
     * The metadata merge walks every title and entry, about 37 seconds on a large library
     * when nothing changes, so the limit is generous.
     */
    public const int SYSTEM_REBUILD_TITLE_METADATA_RUN_TIME_LIMIT_SECONDS = 1800;
    /** Rebuild Title Metadata merges every title unless a run asks for only the titles waiting for a merge. */
    public const bool SYSTEM_REBUILD_TITLE_METADATA_OWED_ONLY = false;
    /**
     * Rebuild File Added Dates took 9 to 16 seconds for a media server of 366,651 files on a library
     * of 700,000, so the limit only ends a run that something holds up, and the next run goes on.
     */
    public const int SYSTEM_REBUILD_FILE_ADDED_DATES_RUN_TIME_LIMIT_SECONDS = 1800;
    public const int SYSTEM_DATABASE_OPTIMIZE_RUN_TIME_LIMIT_SECONDS = 900;
    public const int SYSTEM_BACK_UP_DATABASE_RUN_TIME_LIMIT_SECONDS = 1800;
    /**
     * Compress Update Backups has no time limit, because a stop partway throws away the copy's
     * work so far, and a run lasts as long as its copies take to read once.
     */
    public const int SYSTEM_COMPRESS_UPDATE_BACKUPS_RUN_TIME_LIMIT_SECONDS = 0;
    /**
     * Time limit for Export Support Database, which is a backup plus a quick pass removing
     * private details, so it gets the backup's limit with some room.
     */
    public const int SYSTEM_CREATE_SUPPORT_EXPORT_RUN_TIME_LIMIT_SECONDS = 2400;
    /** It reads at most 21 MB, so two minutes is ample even on slow storage. */
    public const int SYSTEM_SUPPORT_LOGS_EXPORT_RUN_TIME_LIMIT_SECONDS = 120;
    /** Export Library List reads every file row once, about 3 s on a 138,000-file library. */
    public const int SYSTEM_LIBRARY_LIST_EXPORT_RUN_TIME_LIMIT_SECONDS = 1800;
    /** Save Watch History reads each account's marks a library at a time, about a minute an account on a large Plex server. */
    public const int WATCH_HISTORY_SAVE_RUN_TIME_LIMIT_SECONDS = 7200;
    /** Restore Watch History makes a request a play, so 40,000 marks of several plays take hours. */
    public const int WATCH_HISTORY_RESTORE_RUN_TIME_LIMIT_SECONDS = 43200;
    /** Marks of one account a restore looks up and compares together. */
    public const int WATCH_HISTORY_RESTORE_BATCH_SIZE = 400;
    /**
     * How long a restore waits, once it wrote every account's marks, before it reads the marks that
     * differ from what it wrote again. Each later read waits twice as long as the one before.
     */
    public const int WATCH_HISTORY_READ_AGAIN_AFTER_MILLISECONDS = 2000;
    /**
     * How long a restore reads again the marks that differ, in all, before it says the server did not
     * take them: reads after 2, 4, 8, 16, and 32 seconds, because a server can take a mark seconds after
     * it answered the write, and a server that keeps none costs a run this once.
     */
    public const int WATCH_HISTORY_READ_AGAIN_FOR_MILLISECONDS = 62000;
    /** Values of one `IN` list when a watch history is matched to the library. */
    public const int WATCH_HISTORY_LOOKUP_BATCH_SIZE = 500;
    /** How long Restore Watch History After Renames waits for a media server to list the files a run renamed, in seconds. */
    public const int WATCH_PUT_BACK_WAIT_SECONDS = 1800;
    /** Seconds between two looks at the media server. */
    public const int WATCH_PUT_BACK_LOOK_SECONDS = 5;
    /** Answers in a row that have to be alike, so a media server that still reads the series is not written to. */
    public const int WATCH_PUT_BACK_ALIKE_ANSWERS = 6;
    /** Seconds without the renamed files before the media server is asked to scan the series. Emby waits 90 s after the last such request. */
    public const int WATCH_PUT_BACK_ASK_AFTER_SECONDS = 150;
    /** Seconds after marks were put back before they are compared again. Jellyfin reads a series a second time a minute later and can drop them. */
    public const int WATCH_PUT_BACK_SETTLE_SECONDS = 120;
    /** Times the marks are compared again and put back where the media server dropped any. */
    public const int WATCH_PUT_BACK_PASSES = 3;
    /** Runs of Restore Watch History After Renames a rename gets before its saved history is left to a person. */
    public const int WATCH_PUT_BACK_TRIES = 3;
    /** Restore Watch History After Renames waits for a media server, and then makes as many requests as a restore does. */
    public const int WATCH_PUT_BACK_RUN_TIME_LIMIT_SECONDS = 43200;
    /** Days before its next episode airs a series' Order tab says that its number will not match. */
    public const int NEXT_EPISODE_WARNING_DAYS = 30;
    /** Saves of everything Save Watch History keeps for each media server. */
    public const int WATCH_HISTORY_SAVES_KEPT = 10;
    /** Items of a request that reads or sets their locks, and values of one `IN` list when they are looked up. */
    public const int METADATA_LOCK_BATCH_SIZE = 100;
    /** Series in a row that may fail before a lock run ends, so that a server that is down is not asked once for each. */
    public const int METADATA_LOCK_FAILED_SERIES_MAX = 3;
    /** Run cap of Set Episode Order in Media Servers, which saves and puts back the watch history of each series. A run of hundreds takes hours. */
    public const int EPISODE_ORDER_RUN_TIME_LIMIT_SECONDS = 43200;
    /**
     * The age at which the Set Episode Order in Media Servers dialog marks a kept read of a series as stale,
     * seven days. The fingerprint check at each open catches everything Plex's server changes about
     * a series: a refresh, a new episode, a new order, the order it follows, and the connection's
     * own watched episodes. What it cannot see is what Plex's metadata service lists for an order the
     * series does not follow yet, a copy of the series added to another library, and the watch marks
     * of other accounts. The first two change over weeks, and none decides what is written, because a
     * run reads every series from Plex again before it sets an order, and a kept read offers to save
     * the watch history of every series whose change can move it.
     */
    public const int EPISODE_ORDER_READ_STALE_SECONDS = 7 * 86400;
    /** The age at which a kept read of a series is removed from runtime.db when another read is kept, thirty days. */
    public const int EPISODE_ORDER_READ_KEEP_SECONDS = 30 * 86400;
    /**
     * Series on one page of the Set Episode Order in Media Servers dialog. Twenty rows fill a wide dialog at
     * 1080 lines with the toolbar and the footer, and a page of series that were never read takes
     * about half a minute on the lab's Plex.
     */
    public const int SET_EPISODE_ORDER_PAGE_SIZE = 20;
    /**
     * Series the dialog reads from Plex in one request, which share one reading of the watch
     * accounts. Plex and plex.tv took about a second to list the accounts on the lab's Plex, once per
     * series before, so five series share that second and a row still shows every few seconds.
     */
    public const int SET_EPISODE_ORDER_READ_BATCH = 5;
    /** A `.plexmatch` larger than this is someone else's, unread. The app's own of 20,000 lines is about 2 MB. */
    public const int PLEXMATCH_MAX_BYTES = 16 * 1024 * 1024;
    /** How long a run waits for Plex to show a series by its changed `.plexmatch`. An idle Plex takes about a second. */
    public const int PLEXMATCH_READ_WAIT_SECONDS = 120;
    /** How long a run goes on waiting for Plex to match the moved episodes once no more of them are. */
    public const int PLEXMATCH_MATCH_WAIT_SECONDS = 15;
    /** The gap between two questions while it waits. */
    public const int PLEXMATCH_POLL_MILLISECONDS = 1000;
    /** Saves of watch history each `.plexmatch` task keeps for each media server. */
    public const int PLEXMATCH_SAVES_KEPT = 10;
    /** How long Restore Watch History After Renames waits for a file that a server lists under neither name, once it lists no old name any more. */
    public const int WATCH_PUT_BACK_PARTIAL_SECONDS = 600;
    /** How long the Run Task panel lists folders for NFO files beside the chosen series' episodes. */
    public const int EPISODE_RENAME_NFO_COUNT_SECONDS = 5;

    /** How often the connection monitor asks a media manager whether it writes NFO files too. */
    public const int NFO_CONSUMER_ASK_SECONDS = 3600;
    /** How long before a .plexmatch was written the save of its run may be, which is as long as a run of hundreds takes. */
    public const int PLEXMATCH_OWED_SAVE_SECONDS = 43200;
    /** Export Table View as CSV renders every row of the view once, which takes minutes on a large library. */
    public const int EXPORT_AS_CSV_RUN_TIME_LIMIT_SECONDS = 3600;
    /**
     * How long Backup History shows a backup that was stopped or that failed, from when it ended,
     * so a person who comes back later sees that it did not finish and why. The row is removed
     * after that, because it has no file.
     */
    public const int ENDED_BACKUP_ROW_SECONDS = 86_400;
    /** Recent combined-log bytes kept in one support-log export. */
    public const int SUPPORT_LOG_EXPORT_APP_LIMIT_BYTES = 20 * 1024 * 1024;
    /** Boot-log bytes kept in one support-log export. */
    public const int SUPPORT_LOG_EXPORT_BOOT_LIMIT_BYTES = 1024 * 1024;
    public const int SYSTEM_PRUNE_HISTORY_AND_LOGS_RUN_TIME_LIMIT_SECONDS = 1800;
    /**
     * Install External Tools has no time limit, because how long a download takes depends on the
     * connection, and the largest package is over 200 MB. A limit would stop a download that still
     * moves. {@see \App\Tools\Provisioning\CurlToolDownloader} gives up on one that stands still
     * for a minute.
     */
    public const int SYSTEM_INSTALL_EXTERNAL_TOOLS_RUN_TIME_LIMIT_SECONDS = 0;

    /**
     * How long the part of a tool download that stopped is kept for the next install to go on with,
     * counted from its last byte. Two weeks cover a person who presses Install again on another
     * weekend, and a part can take over 200 MB of the data folder.
     */
    public const int UNFINISHED_TOOL_DOWNLOAD_KEEP_SECONDS = 1_209_600;
    /**
     * Time limit for Check for Updates, which fetches one small file. It stops a
     * server that stops answering from holding a task worker.
     */
    public const int SYSTEM_UPDATE_CHECK_RUN_TIME_LIMIT_SECONDS = 120;
    /**
     * Install Update has no time limit, because how long its download takes depends on the
     * connection, and the Mac's disk image is about 200 MB. A limit would stop a download that still
     * moves. {@see \App\Updates\UpdateInstaller} gives up on one that stands still for
     * {@see self::DOWNLOAD_STALL_SECONDS}, and every wait after the download has a limit of its own.
     */
    public const int SYSTEM_INSTALL_UPDATE_RUN_TIME_LIMIT_SECONDS = 0;
    /**
     * How long a large download, of an update or of a tool, may stand still before it is given up.
     * Such a download has no time limit as a whole, because a slow connection makes it long and it
     * still moves. Under {@see self::DOWNLOAD_STALL_BYTES_PER_SECOND} counts as standing still.
     */
    public const int DOWNLOAD_STALL_SECONDS = 60;

    public const int DOWNLOAD_STALL_BYTES_PER_SECOND = 1024;

    /**
     * How long {@see \App\Core\Database\Migration\MigrationCoordinator} waits after a failed
     * database upgrade before a page load may retry it. The failure page stays readable,
     * and a restart after a fixing upgrade recovers within a couple of minutes.
     */
    public const int MIGRATION_FAILED_RETRY_HOLD_SECONDS = 120;

    /**
     * How many times {@see \App\Core\Database\Migration\SchemaMigrator} starts the update at one
     * step before it stops and waits for a person. A try that ends without a word, as a process
     * the system killed does, counts as a try too, so a step that cannot finish is tried three
     * times, about four minutes with the holds between them, and then the page says the update
     * stopped and what the person can do.
     */
    public const int MIGRATION_TRIES = 3;

    /**
     * How long a migration runner {@see \App\Core\Database\Migration\MigrationRunnerLauncher}
     * started may take to claim the migration lock before another is started. A runner that
     * died before claiming it is replaced after this wait.
     */
    public const int MIGRATION_RUNNER_START_WINDOW_SECONDS = 15;

    /**
     * How long after a gate page started a restore in the background
     * {@see \App\Backup\Recovery\BackgroundRestore} counts it as running before its process holds
     * the restore's lock. A record still running past this wait with nothing holding the lock
     * belongs to a process that stopped, and the page says the restore stopped. A process that
     * recorded its first step gets no wait, because it held the lock and let it go when it ended.
     */
    public const int BACKGROUND_RESTORE_START_WINDOW_SECONDS = 30;

    /**
     * How long a stopping server waits for open connections after its PHP requests finish,
     * rendered as the Caddyfile's `grace_period`. A Mercure subscription never ends on its
     * own, so without it every stop with a browser tab open waits for the supervisor's
     * SIGKILL. It stays below `deploy/run-app.ps1`'s graceful stop window of 10 s, and that
     * stays below `deploy/run-app.sh`'s 30 s.
     */
    public const int SERVER_SHUTDOWN_GRACE_SECONDS = 5;

    /**
     * {@see SERVER_SHUTDOWN_GRACE_SECONDS} in a container. Docker Desktop sends SIGKILL about three
     * seconds after `docker stop` asks a container to stop, measured on Docker Desktop 4.101, and a
     * browser tab's live updates kept the server waiting for the whole grace, so the container ended
     * with exit code 137 before `deploy/run-app.sh` finished its stop.
     */
    public const int SERVER_SHUTDOWN_GRACE_SECONDS_IN_CONTAINER = 1;

    /**
     * How long {@see \App\Core\Diagnostics\AppMemoryProbe} reuses one memory reading of the
     * app's processes. Several parts of each page ask for it.
     */
    public const int APP_MEMORY_SNAPSHOT_TTL_SECONDS = 2;

    /**
     * The same on Windows, where one reading takes about 300 ms. The memory panel still
     * updates while someone watches it. {@see \App\Core\Diagnostics\AppProcessTableCache} uses
     * the same value.
     */
    public const int APP_MEMORY_SNAPSHOT_TTL_SECONDS_WINDOWS = 15;

    /**
     * The same on macOS, where one reading is a `ps` call of about 23 ms.
     * {@see \App\Core\Diagnostics\AppProcessTableCache} uses the same value there.
     */
    public const int APP_MEMORY_SNAPSHOT_TTL_SECONDS_MACOS = 5;

    /** How long a web request may take before it is logged as slow. */
    public const int SLOW_REQUEST_THRESHOLD_MS = 500;

    /**
     * The longest wait for a busy worker that {@see \App\Web\Runtime\RequestTimingPolicy::waitedMs()}
     * believes. A longer one reads as unknown, because only a clock that jumped or an arrival time
     * sent by something other than Caddy gives one, and it should make no slow page row.
     */
    public const int ARRIVAL_WAIT_LIMIT_MS = 600_000;

    /**
     * The same for the Media Table, whose main query normally takes 1.3 to 1.6 seconds
     * on a large library. Past this it shows on the Health page.
     */
    public const int SLOW_MEDIA_REQUEST_THRESHOLD_MS = 2000;

    /**
     * The same for a series of the Set Episode Order in Media Servers dialog, which waits on Plex and on Plex's
     * metadata service. One read takes 2 to 7 seconds, and a group reads one for each series.
     */
    public const int SLOW_EPISODE_ORDER_REQUEST_THRESHOLD_MS = 30000;

    /**
     * How long after a web worker starts a slow page logs at notice rather than warning. The
     * first requests compile the code and build the container, which nobody can act on.
     */
    public const int SLOW_REQUEST_WARM_UP_SECONDS = 60;

    /**
     * How many of a process's largest memory regions
     * {@see \App\Core\Diagnostics\ProcessMemoryReader} lists in its diagnostics.
     */
    public const int MEMORY_MAPPING_DIAGNOSTIC_LIMIT = 15;

    /** Default connect timeout in seconds for outgoing HTTP requests. */
    public const int HTTP_CONNECT_TIMEOUT_SECONDS = 10;
    /** Default total timeout in seconds for outgoing HTTP requests. */
    public const int HTTP_TIMEOUT_SECONDS = 120;

    /**
     * The largest answer an outgoing request reads into memory when its caller names no
     * limit. It is far above any single title, page or settings answer a service gives,
     * and its decoded form still fits a worker's memory.
     */
    public const int HTTP_RESPONSE_MAX_BYTES = 32 * 1024 * 1024;

    /**
     * The largest answer an outgoing request writes to a stream when its caller names no
     * limit. A streamed catalog goes to a temporary file, and 166 MB came from a production
     * Radarr, so this only stops a server that never ends its answer.
     */
    public const int HTTP_STREAM_MAX_BYTES = 4 * 1024 * 1024 * 1024;

    /**
     * The largest answer Sonarr, Radarr or Lidarr may give a request read into memory. A
     * list that covers a whole library, as Lidarr's albums do, is larger than one title.
     */
    public const int SERVARR_RESPONSE_MAX_BYTES = 128 * 1024 * 1024;

    /**
     * How long Sonarr, Radarr or Lidarr may take over a read of one title or one setting, such
     * as a series, its episodes and files, or its tags, so a manager that accepts the
     * connection and never answers costs a task this long for each title and not the
     * {@see HTTP_TIMEOUT_SECONDS} of any request. The slowest such read measured on the lab's
     * Sonarr 4 was 3.4 seconds: the files of a series of 243 episodes, eight reads at once while
     * a rescan ran, with Sonarr held to a quarter of one processor core. The same read took
     * 0.6 seconds alone and 0.06 seconds on a whole core, so a series of several thousand
     * episodes on a small machine still answers in time. A lookup the manager forwards to its
     * metadata service, a rename preview, a command, and a whole catalog keep the limit of any
     * request, because each does long work before it answers.
     */
    public const int SERVARR_READ_TIMEOUT_SECONDS = 30;

    /** The largest answer a webhook or notification service may give. Only its status is read. */
    public const int NOTIFICATION_RESPONSE_MAX_BYTES = 1024 * 1024;

    /**
     * Connect and total timeouts in seconds for a check made while someone waits on a
     * settings dialog, such as the Web URL check and the root-folder lookup in the path
     * mapping editor.
     *
     * A check against a host that never answers would otherwise hold a web worker for two
     * minutes, and a few of them could stall the whole app. Each check can answer
     * "unknown" when it gives up.
     */
    public const int INTERACTIVE_PROBE_CONNECT_TIMEOUT_SECONDS = 5;
    /** @see self::INTERACTIVE_PROBE_CONNECT_TIMEOUT_SECONDS */
    public const int INTERACTIVE_PROBE_TIMEOUT_SECONDS = 5;

    /**
     * How long each request of a connection's Test button waits for an answer, connecting
     * included. A person waits on the button and a web worker waits with them, so an address
     * that accepts the connection and never answers holds the worker this long and not the two
     * minutes of {@see self::HTTP_TIMEOUT_SECONDS}, which a scan's or a task's request may need.
     * A service that is up answers its status well within it.
     */
    public const int CONNECTION_TEST_TIMEOUT_SECONDS = 20;

    /**
     * The total timeout in seconds of a call that makes Sonarr, Radarr, or Lidarr send a
     * test webhook, from Setup's address check and its Save.
     *
     * The app answers only once its own call to the webhook ends, so the wait covers that
     * call too. An address that never answers still comes back as the app's own reason.
     */
    public const int SERVARR_WEBHOOK_TEST_TIMEOUT_SECONDS = 40;

    /**
     * The connect timeout in seconds of a call to Bazarr's API: the Test, the history of one
     * subtitle, the settings, and a write of the webhook. Bazarr answers each from its own
     * database, so a Bazarr that does not connect in this time is down, and a read it misses is
     * asked again later.
     */
    public const int BAZARR_API_CONNECT_TIMEOUT_SECONDS = 5;
    /** The total timeout of the same calls, which covers a Bazarr busy with a search. */
    public const int BAZARR_API_TIMEOUT_SECONDS = 20;

    /**
     * The total timeout in seconds of Bazarr's blacklist of one subtitle. Bazarr 1.5 searches every
     * subtitle provider for the next subtitle inside that request, which waits as long as the
     * slowest provider, and 1.6 answers at once. A blacklist whose answer comes later than this
     * is judged by whether the file is gone.
     */
    public const int BAZARR_BLACKLIST_TIMEOUT_SECONDS = 180;

    /**
     * How long Ask Bazarr to Sync waits for Bazarr's sync of one subtitle, in seconds. ffsubsync
     * reads the whole video's sound, which takes about a minute on an episode and several on a
     * film over a network share, and Bazarr may first finish the syncs queued before it.
     */
    public const int SUBTITLE_RESYNC_WAIT_SECONDS = 900;

    /** How often Ask Bazarr to Sync asks Bazarr whether the sync has ended, in seconds. */
    public const int SUBTITLE_RESYNC_POLL_SECONDS = 5;

    /**
     * How long Delete and Blacklist waits before it asks Bazarr a second time, in seconds, when
     * Bazarr refused the first time. Bazarr indexes a new subtitle only after the trigger's call
     * has been answered, and refuses to blacklist a subtitle it has not indexed yet.
     */
    public const int SUBTITLE_REJECTION_RETRY_SECONDS = 15;

    /** How long a request to a subtitle manager is kept with its result for New Subtitles, in days. */
    public const int SUBTITLE_MANAGER_REQUEST_KEEP_DAYS = 30;

    /**
     * How long a row of `runtime.cache_shared_counts` is kept after a count was last stored under
     * it, see {@see \App\Core\Database\Changes\SharedCounts::prune()}. A key of a connection no
     * library names any more is never read again, and a key a page still asks for is counted and
     * stored again after any write, so the rows it deletes cost at most one count each.
     */
    public const int SHARED_COUNT_KEEP_DAYS = 30;

    /**
     * How many Folder views Tabularr keeps the counts of across a scan's writes, see
     * {@see \App\Web\Query\KeptFolderViews}. A view of every library keeps a row for each of its
     * files in runtime.db, about 20 bytes, so twelve views of a library of a million files take
     * about 240 MB at most, and the view read longest ago makes room for a new one.
     */
    public const int KEPT_FOLDER_VIEWS_MAX = 12;

    /**
     * How long a page waits for runtime.db's write lock before it leaves out a write that keeps a
     * cache, such as a kept Folder view, a kept Flat view order, or a stored filter set, and answers
     * from its own query, in milliseconds, see
     * {@see \App\Core\Database\SqliteTransactionRunner::runImmediateOnUnlessBusy()}. It waits out
     * the short writes of the background runner and the task workers, and a lock held longer costs
     * a page this much for each such write rather than the whole busy timeout, which held a Folder
     * view for two minutes while another process held runtime.db.
     */
    public const int RUNTIME_CACHE_WRITE_WAIT_MS = 250;

    /**
     * How long a worker's flush between two requests, and a task's flush in the middle of its run,
     * wait for runtime.db's write lock before they keep the events in the buffer for the next
     * flush, in milliseconds, see {@see \App\Core\Events\EventFlusher::flushBetweenRequests()}.
     * Such a flush runs on the thread that answers the next page or carries on the task, and a
     * request that logged a warning while another process held runtime.db waited the whole busy
     * timeout for it and then dropped its events. The last flush of a process waits the whole busy
     * timeout, because nothing flushes after it.
     */
    public const int EVENTS_FLUSH_WAIT_MS = 250;

    /**
     * How long a flush between requests, or a task's flush in the middle of its run, leaves the
     * events in the buffer after another process held runtime.db past
     * {@see EVENTS_FLUSH_WAIT_MS}, in seconds, so a long hold costs the pages and the task that
     * short wait once in this time rather than on every request.
     */
    public const float EVENTS_BUSY_RETRY_SECONDS = 5.0;

    /**
     * How many Flat view orders Tabularr keeps across a scan's writes, see
     * {@see \App\Web\Query\KeptFlatOrders}. An order keeps a row for each file the view shows in
     * runtime.db, about 25 bytes with its index, so six orders of a library of a million files
     * take about 150 MB at most, and the order read longest ago makes room for a new one.
     */
    public const int KEPT_FLAT_ORDERS_MAX = 6;

    /**
     * How long a kept Folder view stays after a page last read it, in days, see
     * {@see \App\Web\Query\KeptFolderViews::prune()}.
     */
    public const int KEPT_FOLDER_VIEW_KEEP_DAYS = 7;

    /**
     * How many changed files a kept Folder view or a kept Flat view order takes from the journal
     * at once, counted as files, because a row of a title or a media item stands for every file
     * of it. A view further behind is built again from its filter, which reads every file once
     * and costs about as much as applying this many changes. The pruning also drops a view this
     * many rows of the journal behind, which bounds the journal's size.
     */
    public const int KEPT_FOLDER_VIEW_MAX_CHANGES = 100_000;

    /**
     * How long after a subtitle from a subtitle manager is listed on New Subtitles the background
     * duty still reads its download, in seconds. An older subtitle is read the first time the New
     * Subtitles page shows it.
     */
    public const int SUBTITLE_DOWNLOAD_READ_WINDOW_SECONDS = 3600;

    /** How many subtitles one tick of that duty reads, so a burst of downloads spreads over a few ticks. */
    public const int SUBTITLE_DOWNLOAD_READ_BATCH = 20;

    /**
     * How long that duty leaves out the subtitles that only lack a read after a look found none,
     * in seconds. That look reads every New Subtitles row, which takes a quarter of a second once
     * the list holds hundreds of thousands of read rows, so it does not run at every look. A
     * subtitle that comes in meanwhile is read at once when a page shows it or a trigger reports
     * it, and otherwise after this time.
     */
    public const int SUBTITLE_DOWNLOAD_UNREAD_IDLE_SECONDS = 300;

    /**
     * The connect timeout in seconds of the connection dialog's search for services on a host.
     *
     * A refused port answers at once, and a host that drops the packets holds the dialog this
     * long before it says nothing was found.
     */
    public const int CONNECTION_DETECTION_CONNECT_TIMEOUT_SECONDS = 2;

    /**
     * The connect timeout in seconds of the Libraries dialog's check of which media servers
     * hold a folder. The check runs on its own each time a path is found, and asks every
     * media server at once, so one server that is off sets the whole wait.
     *
     * A reachable server connects in one round trip. A lost SYN is sent again after the
     * 1 second initial retransmission timeout that Windows and Linux both use, so 2 seconds
     * still connects through one lost packet. The next retry leaves at 3 seconds. A server
     * that gives up shows as not reachable, and checking it is left to the user.
     */
    public const int MEDIA_SERVER_FOLDER_CHECK_CONNECT_TIMEOUT_SECONDS = 2;

    /**
     * How many requests {@see \App\Core\Http\HttpClient::getConcurrent()} sends to one
     * service at once during a scan. Six already hides most of the waiting. More would
     * put extra load on services that often run on modest hardware.
     */
    public const int SATELLITE_HTTP_CONCURRENCY = 6;

    /** The filesystem style of client paths when config.json names none. */
    public const string CONFIG_DEFAULT_CLIENT_FILESYSTEM = 'windows';

    // MediaInfo.

    /**
     * How often, in seconds, the mediainfo service signals it is still alive while saving
     * results, so the worker pool does not think it stalled.
     */
    public const int MEDIAINFO_APPLY_HEARTBEAT_INTERVAL_SECONDS = 5;
    /** Log a progress line after every this many saved mediainfo results. */
    public const int MEDIAINFO_PAYLOAD_PROGRESS_LOG_INTERVAL = 25;

    /**
     * How many files' MediaInfo a scan's reads write in one transaction. Beside the media server
     * steps of a Scan & Update, one transaction for each file waited for the write lock 9,851
     * times for 10,000 files, and the reads waited with it, because a write runs in the loop
     * that starts the next reads.
     */
    public const int MEDIAINFO_WRITE_BATCH_FILES = 50;

    /**
     * The longest, in seconds, a file's MediaInfo waits for {@see MEDIAINFO_WRITE_BATCH_FILES}
     * others before it is written, so a slow run still shows each file within a second or so.
     */
    public const float MEDIAINFO_WRITE_BATCH_SECONDS = 1.0;

    /**
     * The most files' MediaInfo a scan's reads keep while another connection holds the write
     * lock. Below it a write that finds the lock taken keeps what it holds and the reads go on,
     * and at it the write waits for the lock. A process killed meanwhile reads these files again
     * in the next scan, which at the 25 files a second two reads take is about 20 seconds.
     */
    public const int MEDIAINFO_WRITE_HELD_MOST_FILES = 500;

    /**
     * How often, in seconds, Read Missing MediaInfo or Re-read MediaInfo writes how many files it
     * has checked to its log. Read Missing MediaInfo's task progress moves on the same line, because
     * it reaches the task through the sync's output.
     */
    public const int MEDIAINFO_PROGRESS_LOG_INTERVAL_SECONDS = 10;

    /**
     * How many files a mediainfo run loads from the database at a time. Loading a whole
     * library at once takes about 360 MB. It stays far above any worker count, so the
     * workers are never left waiting.
     */
    public const int MEDIAINFO_POPULATE_CHUNK_SIZE = 5000;

    /**
     * How many mediainfo chunks a scan processes between its bookkeeping stops.
     *
     * Each stop lets the worker pool run dry, and stopping after every chunk cost about
     * seven minutes of an 85-minute scan. At 4 a stop holds about 3 MB of paths.
     */
    public const int MEDIAINFO_SCAN_BOOKKEEPING_CHUNKS = 4;

    /**
     * Queued media file ids per `IN` list when a scan looks up their paths to leave out the
     * files under a share it found lost.
     */
    public const int LOST_SHARE_MEDIAINFO_ID_CHUNK = 500;

    /**
     * Files per question when the media info pass asks a child about files before it stats
     * them itself. One `/bin/sh` child opens each of their folders and stats them all, so a
     * batch costs one spawn, and the pass stats each within a second of the child's answer.
     */
    public const int MEDIAINFO_STAT_ASK_BATCH = 200;

    /**
     * Files the read pool asks its producer to check at a time while reads run, which keeps a
     * batch of {@see MEDIAINFO_STAT_ASK_BATCH} checked files queued. No read starts while the
     * producer checks, so each question is kept short: a read that ends during one waits at most
     * the time a few files take to check, which on a share slowed by 1 ms each way is about
     * 25 ms against the 60 ms a read takes there.
     */
    public const int MEDIAINFO_STAT_TOP_UP_FILES = 4;

    /**
     * How long a child's answer for a file covers the media info pass's own stat of it, in
     * seconds. The child opened the file's folder, which reaches the server, so a share already
     * silent holds the child. A share cut within this time can still hold the pass's stat when
     * the file's cached attributes run out in that moment, as with attribute caching off.
     */
    public const float MEDIAINFO_STAT_ANSWER_SECONDS = 1.0;

    /**
     * The time limit in seconds for reading one file with mediainfo. With more reads at once
     * the limit grows by the per-read multiplier below, as they compete for the same disks.
     *
     * The limit exists to catch a read that never returns, such as on a dead network
     * mount. Healthy files take up to about 5.5 s, and parse time does not follow file
     * size, so the limit sits well clear of that.
     */
    public const int MEDIAINFO_COMMAND_TIMEOUT_BASE_SECONDS = 45;

    /**
     * The most a tool may write to its output before it is ended. A tool's answer is read whole
     * into memory, and the largest one a real file gives, `mkvmerge -J`, is under 1 MB.
     */
    public const int TOOL_OUTPUT_MAX_BYTES = 33554432;

    /**
     * How much of what a tool wrote to stderr is kept, its last bytes. A conversion of a damaged
     * file writes a warning for each bad packet, and that does not end it.
     */
    public const int TOOL_STDERR_KEEP_BYTES = 4194304;

    /** The most a tool may write to stderr on Windows, where it goes to a file, before it is ended. */
    public const int TOOL_STDERR_FILE_MAX_BYTES = 268435456;

    /** How long one tool may take to describe one file, such as `mkvmerge -J`. A read from a share that slept can take a minute. */
    public const int TOOL_IDENTIFY_TIMEOUT_SECONDS = 300;

    /** How long a tool may take to answer a page, which holds one of the server's few workers meanwhile. */
    public const int TOOL_PAGE_TIMEOUT_SECONDS = 45;

    /** How long a seek may wait for a keyframe lookup before it starts at the estimate. */
    public const int KEYFRAME_PROBE_TIMEOUT_SECONDS = 15;

    /**
     * How long a stream a tool writes to a page may go without a byte before the tool is ended. A
     * track with few cues is silent while the whole film is read, 10 minutes for a large remux.
     */
    public const int TOOL_STREAM_IDLE_SECONDS = 1200;

    /** The most a page's Show CLI Output reads from a tool. */
    public const int CLI_VIEWER_MAX_BYTES = 4194304;

    /** The most one mediainfo or ffprobe read of a file may write. A large real answer is about 1 MB. */
    public const int MEDIAINFO_OUTPUT_MAX_BYTES = 8388608;

    /**
     * The most address space one mediainfo read may take on Linux, and the least the limit is
     * lowered to on a machine with little memory. A read of a real file takes about 100 MB.
     */
    public const int MEDIAINFO_MEMORY_MAX_BYTES = 2147483648;
    public const int MEDIAINFO_MEMORY_MIN_BYTES = 536870912;

    /**
     * How far Linux prefers ending a media tool over the server when memory runs out, from 0,
     * which the server has, to 1000.
     */
    public const int MEDIA_TOOL_OOM_SCORE = 500;

    /**
     * How long a command under {@see \App\Core\Process\PosixTimeout}'s deadline has after
     * TERM before KILL, on Linux and on a Mac, so one that ignores TERM still ends.
     */
    public const int POSIX_TIMEOUT_KILL_GRACE_SECONDS = 5;

    /** Seconds added to the per-file limit per concurrent read. At four reads the limit is 48 s. */
    public const int MEDIAINFO_COMMAND_TIMEOUT_PER_WORKER_MULTIPLIER = 12;

    /**
     * The most seconds one file may hold a mediainfo read, whatever the concurrency. It is
     * reached at five reads at once, and without it 32 gave one file 384 s.
     *
     * A file that reaches it on two reads in a row, with its folder answering after each, is
     * recorded as unreadable and is not read again until it changes, so twice the ceiling is
     * what one bad file costs a scan, once. It stays more than ten times the slowest healthy
     * read measured, about 5.5 s.
     */
    public const int MEDIAINFO_COMMAND_TIMEOUT_MAX_SECONDS = 60;

    /** How often, in seconds, the mediainfo read pool logs how many reads are running. */
    public const int MEDIAINFO_POOL_HEARTBEAT_INTERVAL_SECONDS = 5;

    /**
     * The number of MediaInfo reads at once that Automatic starts a run with, before it has
     * measured anything. On single spinning drives 2 reads at once read 32 files a second at
     * Fast, against 11 at 1 and 13 at 4, and Tabularr cannot tell such a drive behind Samba or
     * mergerfs from a fast one, so every run starts where the slowest storage does best.
     */
    public const int MEDIAINFO_READS_AUTO_START = 2;

    /**
     * How long Automatic measures one number of reads at once before it compares it, as the
     * least seconds and the least finished files, both of which a step needs. The larger file
     * count is for a machine that cannot say how many bytes a read asked for, where a step is
     * counted in files and the files' own sizes swing it more.
     */
    public const float MEDIAINFO_READS_AUTO_STEP_SECONDS = 4.0;
    public const int MEDIAINFO_READS_AUTO_STEP_FILES = 40;
    public const int MEDIAINFO_READS_AUTO_STEP_FILES_UNMEASURED = 120;

    /**
     * The least seconds of a step while Automatic doubles its reads at the start of a run, which
     * needs as many finished files as any step. A doubled number is taken only for a gain of a
     * quarter, or of 8 percent in files and bytes alike, which a step of 40 files shows as well
     * as one of 4 seconds, so a fast disk reaches its number within the first seconds. Slow
     * storage finishes 40 files in more than a second, so its steps are as long as before.
     */
    public const float MEDIAINFO_READS_AUTO_CLIMB_STEP_SECONDS = 1.0;

    /**
     * The first guess at what each finished file adds to a step's work beside the bytes its
     * read asked for, in bytes. A read costs a drive the bytes it delivers and the seeks that
     * open the file, and about 15 ms of seeking is what a spinning drive delivers 2 MB in. The
     * run then learns the figure for its own storage, because on a lab disk held to 100 reads
     * a second it measured 0.1 MB, and with the 2 MB kept a stretch of small Fast reads passed
     * for a faster number of reads.
     */
    public const int MEDIAINFO_READS_AUTO_WORK_PER_FILE_BYTES = 2097152;

    /** The most the work of opening one file may be learned to be, in bytes of reading. */
    public const int MEDIAINFO_READS_AUTO_WORK_PER_FILE_BYTES_MOST = 67108864;

    /**
     * How much faster another number of reads at once must measure before Automatic moves to
     * it. A gain of the clear factor is measured a second time at the old number before it
     * counts, and a gain of the plain factor counts at once where bytes are measured.
     */
    public const float MEDIAINFO_READS_AUTO_CLEAR_GAIN = 1.05;
    public const float MEDIAINFO_READS_AUTO_PLAIN_GAIN = 1.25;

    /**
     * The gain in files a second and in bytes a second alike that Automatic takes at once.
     * On the lab's fast disk each read added up to the sixth gained 9 to 31 percent in both,
     * and on its disk held to 100 reads a second two steps at the same number differed by up
     * to 5 percent in bytes while their files went the other way.
     */
    public const float MEDIAINFO_READS_AUTO_BOTH_GAIN = 1.08;

    /**
     * How far two steps in a row must measure from the pace Automatic settled at before it
     * measures the numbers beside it again, as when a scan moves on to a library on another drive.
     */
    public const float MEDIAINFO_READS_AUTO_SLOWED = 0.7;
    public const float MEDIAINFO_READS_AUTO_QUICKENED = 1.5;

    /**
     * How long a read may ask for no byte before Automatic sets the step aside, and how long
     * it may run where bytes are not measured. A read that waits on a share is not the drive's pace.
     */
    public const float MEDIAINFO_READS_AUTO_STALL_SECONDS = 5.0;
    public const float MEDIAINFO_READS_AUTO_STALL_SECONDS_UNMEASURED = 15.0;

    /** How long after its last read a process keeps what Automatic measured, before the next run starts over. */
    public const float MEDIAINFO_READS_AUTO_KEEP_SECONDS = 300.0;

    /**
     * After how many measured steps at a settled number Automatic measures more reads again,
     * which doubles each time that changes nothing, up to
     * {@see self::MEDIAINFO_READS_AUTO_LOOK_AGAIN_STEPS_MOST}. A look measures one or two
     * steps that may be slower, so it takes little of a run on a single drive.
     */
    public const int MEDIAINFO_READS_AUTO_LOOK_AGAIN_STEPS = 16;

    public const int MEDIAINFO_READS_AUTO_LOOK_AGAIN_STEPS_MOST = 128;

    /**
     * After how many settled steps Automatic measures more reads again when it settled lower
     * because its steps slowed, as while another program took the storage for a while. A
     * slowdown that passes then costs a few steps rather than
     * {@see self::MEDIAINFO_READS_AUTO_LOOK_AGAIN_STEPS}, which kept 3 reads for the last 53 s
     * of a scan that had settled at 4 on lab guest 738 on 2026-12-03.
     */
    public const int MEDIAINFO_READS_AUTO_LOOK_AGAIN_AFTER_SLOWDOWN_STEPS = 4;

    // Library.

    /**
     * How many files each part of a scan's missing-file check covers. It limits how much of
     * the library that check holds in memory at once, about 50 MB rather than about 120 MB for a
     * 137,000-file library. A smaller value means more parts. See
     * docs/LIBRARY_SCAN_CONTRACT.md "A scan holds one slice at a time".
     */
    public const int SCAN_SLICE_TARGET_FILES = 50000;

    /**
     * Rows a table must hold before a scan refreshes its planner statistics. Below this a
     * table plans well from any statistics. See docs/PLANNER_STATISTICS.md "Inside a scan".
     */
    public const int SCAN_STATISTICS_MINIMUM_ROWS = 1000;

    /**
     * How many times its recorded row count a table must hold before a scan refreshes its
     * planner statistics. A table with no recorded count qualifies at the minimum above.
     */
    public const int SCAN_STATISTICS_GROWTH_FACTOR = 10;

    // Parallel scan enrichment, docs/LIBRARY_SCAN_CONTRACT.md "Running phases in parallel".

    /**
     * Files waiting for mediainfo below which that work is too small to run in parallel
     * with anything. Starting the extra processes would cost more than it saves.
     */
    public const int SCAN_PARALLEL_MIN_MEDIAINFO_FILES = 500;

    /**
     * Changed titles below which a Servarr or media-server pass is too small to run in its
     * own process. Each title costs one or more remote requests. A Force Update pass
     * always qualifies.
     */
    public const int SCAN_PARALLEL_MIN_QUICK_TITLES = 20;

    /**
     * The database cache limit in MB for each parallel scan process. They do small indexed
     * lookups, so they do not inherit a larger `library_cache_size_mb`.
     */
    public const int SCAN_LANE_CHILD_CACHE_MB = 64;

    /** How often the scan checks its parallel processes' progress while it waits for them. */
    public const int SCAN_LANE_POLL_INTERVAL_MICROSECONDS = 250000;

    /**
     * How often the scan checks its parallel processes' progress while it does its own
     * work. Without it their progress could go unshown for minutes and they would look
     * hung.
     */
    public const float SCAN_LANE_DRAIN_INTERVAL_SECONDS = 1.0;

    /**
     * The share of a library scan's progress bar a connection type gets in every scan shape
     * when its module calibrates none. The calibrated types range from 1 to 54, so an
     * uncalibrated type neither stalls the bar nor races it.
     */
    public const int SCAN_PHASE_DEFAULT_WEIGHT = 4;

    // What each step of a plain scan costs, which sizes its share of the progress bar. Each
    // is measured on one of production's two first scans of about 138,000 files, or on the
    // plain scan that followed the second. See docs/LIBRARY_SCAN_CONTRACT.md "The progress bar
    // spends time".

    /**
     * Time in microseconds the file walk takes per new audio file. Production reconciled its
     * 296,000 audio files in 92 min on 2026-11-17, 18.5 ms each.
     */
    public const int SCAN_RECONCILE_AUDIO_FILE_COST_MICROSECONDS = 17_300;

    /**
     * Time in microseconds the file walk takes per new file that is not audio. Production
     * reconciled 395,000 of them in 3 h 30 min on 2026-11-17, 32.0 ms each.
     */
    public const int SCAN_RECONCILE_OTHER_FILE_COST_MICROSECONDS = 35_600;

    /**
     * Time in microseconds the file walk takes per file the database already holds. Production's
     * plain scan after its first walked 138,000 known files in about 14.8 s.
     */
    public const int SCAN_RECONCILE_KNOWN_FILE_COST_MICROSECONDS = 107;

    /**
     * Time in microseconds media info takes per audio file with
     * {@see SCAN_MEDIA_INFO_COST_WORKERS} workers at Standard parse speed. Production read
     * 296,000 in 1 h 33 min on 2026-11-17 and in 1 h 30 min on 2026-11-20.
     */
    public const int SCAN_MEDIA_INFO_AUDIO_FILE_COST_MICROSECONDS = 18_800;

    /**
     * Time in microseconds media info takes per video or other file with
     * {@see SCAN_MEDIA_INFO_COST_WORKERS} workers at Standard parse speed. Production read
     * 373,000 in 4 h 55 min on 2026-11-20, with mediainfo run from the scan's own process.
     */
    public const int SCAN_MEDIA_INFO_VIDEO_FILE_COST_MICROSECONDS = 47_400;

    /**
     * Audio files per new music title, which prices the titles of audio files the walk has not
     * reached when it has found none yet. Production's first scan found 13.
     */
    public const int SCAN_AUDIO_FILES_PER_TITLE = 13;

    /**
     * Files that are not audio per new title of any other kind, priced the same way. Production's
     * first scan found 8.
     */
    public const int SCAN_OTHER_FILES_PER_TITLE = 8;

    /** The media info workers the two costs above were measured with. A file costs 8 / workers times as much. */
    public const int SCAN_MEDIA_INFO_COST_WORKERS = 8;

    /**
     * How many times its cost media info takes per file while the media servers' lanes run their
     * first pass beside it. Production's repeat scan of 2026-11-20 read 211 video files in 41.9 s
     * where their cost is 10.0 s, and its first scan read 27 audio files a second beside six
     * lanes against 120 once the media servers' lanes had ended.
     */
    public const int SCAN_MEDIA_INFO_BESIDE_SERVER_LANES_SLOWDOWN = 4;

    /**
     * Time in microseconds the media servers' lanes take over their first pass before any title.
     * On production's repeat scan of 2026-11-20 they took 9.7 s to 25.6 s for 70 titles.
     */
    public const int SCAN_SERVER_LANE_FIRST_PASS_FIXED_COST_MICROSECONDS = 20_000_000;

    /**
     * Time in microseconds the media servers' lanes take per title of their first pass.
     * Production's first scan of 2026-11-20 ended them 23.4 min in for 47,000 titles.
     */
    public const int SCAN_SERVER_LANE_FIRST_PASS_TITLE_COST_MICROSECONDS = 30_000;

    /**
     * How many times less media info takes per file at Fast parse speed than at Standard. The
     * lab's 5,090-file first scan read for 972 s and 987 s at Standard and 110 s at Fast.
     */
    public const int SCAN_MEDIA_INFO_FAST_SPEEDUP = 9;

    /**
     * Time in microseconds the companion check takes per changed title. Its one read took about 0.26 s
     * for production's 13,800 titles.
     */
    public const int SCAN_COMPANION_TITLE_COST_MICROSECONDS = 18;

    /**
     * Time in microseconds one NFO file takes to read and write. The lab's first read of 382,090
     * files took 2.7 ms a file over SMB and 0.5 ms on a local disk.
     */
    public const int SCAN_NFO_FILE_COST_MICROSECONDS = 3_000;

    /** NFO files whose values are written in one transaction. Their reads run outside it. */
    public const int NFO_READ_BATCH = 100;

    /** NFO files one pass names at notice because they could not be read. The rest are counted. */
    public const int NFO_READ_FAILURES_LOGGED = 20;

    /** `nfo_files` rows a scan's walk writes in one transaction. */
    public const int NFO_WALK_WRITE_CHUNK = 500;

    /** NFO file, title, or episode ids per `IN` list, to stay within SQLite's limit on statement parameters. */
    public const int NFO_ID_CHUNK = 400;

    /** Episodes whose people a merge of NFO files reads and compares at once. */
    public const int NFO_PEOPLE_ENTRY_CHUNK = 200;

    /**
     * Credits of episodes a merge of NFO files holds and writes in one transaction, or somewhat more. A
     * credit's person is anywhere in the index on people, so a small transaction writes a page for each:
     * 600,000 credits took 19.8 s in transactions of 200 and 4.0 s in ones of 18,000.
     */
    public const int NFO_PEOPLE_WRITE_CREDITS = 20_000;

    /**
     * Time in microseconds the unlisted-file check takes per changed file. It took about 7.8 s for
     * production's 138,000 files on 2026-11-20.
     */
    public const int SCAN_UNLISTED_FILE_COST_MICROSECONDS = 56;

    /**
     * Time in microseconds the unlisted-file check takes before any file for each media server the
     * scan reads, which it opens to find the files that server has not listed. Production's repeat
     * scan of 2026-11-20 read three media servers and took 3.7 s for 213 files, and guest 949's
     * check with no media server took 5 ms.
     */
    public const int SCAN_UNLISTED_SERVER_COST_MICROSECONDS = 1_230_000;

    /**
     * Time in microseconds the unlisted-file check takes for each file a media server is owed for
     * a library an earlier scan left unsettled, which it asks that server about on top of the
     * scan's changed files. SPEED-HUNT-FOLLOWUPS measured 27 µs a file on Emby's 570,989 and
     * 22 µs on Plex's 373,714 on 2026-12-05.
     */
    public const int SCAN_UNLISTED_OWED_FILE_COST_MICROSECONDS = 27;

    /** Time in microseconds the final merge takes per title. Production merged 13,800 in about 15.7 s on 2026-11-20. */
    public const int SCAN_MERGE_TITLE_COST_MICROSECONDS = 1_130;

    /**
     * Time in microseconds the final merge takes for each title a source changed this run, which it
     * writes again, besides its files, which {@see SCAN_MERGE_CHANGED_FILE_COST_MICROSECONDS} prices.
     * Guest 941's Deep Scan & Update of 2026-12-05 merged 938 series whose provider data every one
     * changed, 34,923 files, in about 5.5 s, about five times what a title no source changed costs.
     */
    public const int SCAN_MERGE_CHANGED_TITLE_COST_MICROSECONDS = 5_000;

    /** Time in microseconds the final merge takes for each file of a title a source changed this run. See the title's cost above. */
    public const int SCAN_MERGE_CHANGED_FILE_COST_MICROSECONDS = 25;

    /**
     * Time in microseconds a metadata provider's scan pass takes per title it fetches that is not
     * a series, when its module measures none. It is TheTVDB's, the slower of the two measured:
     * production's first scan of 2026-11-17 fetched every title, and its time less the series'
     * at their cost is about 63 ms a movie for TheTVDB and 45 ms for TMDB.
     */
    public const int SCAN_PROVIDER_TITLE_DEFAULT_COST_MICROSECONDS = 63_000;

    /**
     * Time in microseconds a metadata provider's scan pass takes per series it fetches, its
     * episodes with it, when its module measures none. It is TMDB's, the slower of the two:
     * production's Scan & Update of 2026-11-24 fetched about 2,170 series in about 6.3 min from
     * TMDB and about 4.5 min from TheTVDB.
     */
    public const int SCAN_PROVIDER_SERIES_TITLE_DEFAULT_COST_MICROSECONDS = 174_000;

    /**
     * Time in microseconds a metadata provider's scan pass takes per title it holds and does not
     * owe. Production's plain scan after its first passed 9,200 such titles through TheTVDB in
     * about 0.6 s and 9,200 through TMDB in about 2 s, and this is TMDB's, the slower.
     */
    public const int SCAN_PROVIDER_HELD_TITLE_COST_MICROSECONDS = 220;

    /**
     * Time in microseconds a metadata provider's scan pass takes before any title, in its opening
     * reads and searches. On production's repeat scan of 2026-11-20 TheTVDB took 4.3 s for 6
     * titles fetched and TMDB 2.7 s for none.
     */
    public const int SCAN_PROVIDER_FIXED_COST_MICROSECONDS = 3_500_000;

    /**
     * Time in microseconds a media manager's owed read pass takes per title when its module
     * measures none. It is Radarr's, 7 titles in 0.15 s on production's repeat scan of
     * 2026-11-20.
     */
    public const int SCAN_OWED_READ_DEFAULT_COST_MICROSECONDS = 21_000;

    /**
     * Time in microseconds a media manager's forced pass takes per title of its kind when its
     * module measures none. It is Sonarr's: production's Scan & Update of 2026-11-24 read about
     * 2,170 series in about 3.5 min, and an earlier one about 2,170 in about 3.6 min.
     */
    public const int SCAN_FORCED_TITLE_DEFAULT_COST_MICROSECONDS = 98_000;

    /**
     * Time in microseconds a connection type's wave-2 passes take per held album when its
     * module measures none, which sizes its share of the scan's progress bar. It is the slowest
     * measured, Emby's 7 min over 4,600 albums in production's first scan once its album
     * pages stopped asking for children, 97 ms per album.
     */
    public const int SCAN_HELD_ALBUM_DEFAULT_COST_MICROSECONDS = 97_000;

    /**
     * Seconds a wave-2 lane must have run before the scan's progress bar trusts its pace over
     * its estimate. A shorter run says more about one slow first request than about the lane.
     */
    public const int SCAN_PACE_EVIDENCE_SECONDS = 10;

    /**
     * The most times its cost media info is priced at after a walk slower than its estimate. A lab
     * guest's Samba share with 20 ms added each way walked 300 new files 4.5 times slower than
     * their estimate and read their media info 3.1 times slower than its Standard cost. A read slower still
     * is priced at its own pace once it has shown one, but an estimate too high holds the bar back
     * until the step ends, so the walk's factor is not taken past this.
     */
    public const float SCAN_SLOW_WALK_MEDIA_INFO_SLOWDOWN_CAP = 4.0;

    /**
     * How many times slower than its estimate a walk must run before media info is priced by it.
     * Production's first walk ran 1.02 to 1.19 times its estimate on its own disks, which are the
     * disks its costs were measured on, and the lab guest's slow share 4.5 times.
     */
    public const float SCAN_SLOW_WALK_FACTOR = 1.5;

    /**
     * Points of a scan's progress bar each step still to come keeps while a scan spent by time
     * runs, so a step that takes far longer than its estimate cannot carry the bar to 99 percent
     * before the steps after it have begun. See {@see \App\Library\ValueObjects\ScanPlan::timeShareCeiling()}.
     */
    public const int SCAN_STEP_RESERVE_PERCENT = 1;

    /**
     * How long a parallel scan process may go without reporting progress before it is
     * stopped. It only catches a process that is stuck.
     */
    public const int SCAN_LANE_STALL_TIMEOUT_SECONDS = 900;

    /** How long a parallel scan process gets to stop before it is killed. */
    public const int SCAN_LANE_TERMINATE_GRACE_MICROSECONDS = 500000;

    /** How often a parallel scan process checks whether it has been canceled. */
    public const float SCAN_LANE_ABORT_POLL_SECONDS = 2.0;

    /**
     * How long a metadata provider lane waits for word from the scan before it reads its titles'
     * anchors again on its own, so a title whose media manager writes its id midway through a long
     * lane is fetched before that lane ends. A lane that ended its process to wait is started again
     * this often while a source lane runs or wave 2 works, and not while only media info runs.
     */
    public const int SCAN_PROVIDER_LANE_SWEEP_SECONDS = 300;

    /**
     * The most folders one part of the missing-file check may name, so each part fits in
     * one database statement. A library of many small folders, such as music, is split by
     * this rather than by {@see self::SCAN_SLICE_TARGET_FILES}.
     */
    public const int SCAN_SLICE_MAX_DIRECTORIES = self::PATH_SCOPE_CHUNK_MAX_ENTRIES;

    /**
     * How many folder levels below a library root the scan may descend to split it into
     * parts. 6 covers root, genre, show and season. A folder still too large at this depth
     * becomes one large part.
     */
    public const int SCAN_SLICE_MAX_DEPTH = 6;

    /**
     * Files sitting directly in a folder above which the scan keeps that folder as one
     * part rather than splitting it.
     */
    public const int SCAN_SLICE_MAX_DIRECT_FILES = 5000;

    /**
     * How long a file an automatic scan marked missing counts against the automatic scans after
     * it. ({@see \App\Library\Cleanup\MissingFilesGuard})
     */
    public const int BULK_DELETE_GUARD_WINDOW_SECONDS = 86400;

    /**
     * Files automatic scans may mark missing between them whatever the library's size, so a
     * handful deleted over a day never stops a small library. One scan's own files are still
     * held to the percentage.
     */
    public const int BULK_DELETE_GUARD_SUM_MIN_FILES = 25;

    /**
     * Times a scan judges its missing files again because another scan marked files as it was
     * judged. It stops after the last.
     */
    public const int BULK_DELETE_GUARD_REJUDGES = 3;

    /**
     * Reads by person's scans kept while a refusal stands, and the folders kept of each. A scan of
     * more folders settles none of them.
     */
    public const int BULK_DELETE_GUARD_CONFIRMATIONS = 50;
    public const int BULK_DELETE_GUARD_CONFIRMED_FOLDERS = 50;

    /**
     * Refused scans kept for Settings, Status, and the folders kept of each. A scan of more
     * folders is kept by the library paths that hold its files, and a folder with more unread
     * parts by itself.
     */
    public const int BULK_DELETE_GUARD_REFUSALS = 50;
    public const int BULK_DELETE_GUARD_REFUSED_FOLDERS = 10;

    /** Missing files {@see \App\Library\Files\RecentlyMissingFileRepository} reads at once. */
    public const int RECENTLY_MISSING_FILE_CHUNK = 500;

    /**
     * Below how many live files of its size, or of its date, a missing file reads them by itself.
     * The files past it are read together, once for a chunk.
     */
    public const int RECENTLY_MISSING_FILE_FEW_ALIKE = 20;

    /**
     * How many files with identical content a scan considers when deciding which one was
     * moved or renamed. Identical content is common: the same cover art in two folders, or
     * every empty file. The largest group measured was 33. Past the limit a moved file is
     * recorded as new.
     * ({@see \App\Library\Scanner\FileChangeClassifier::selectVanishedSource()})
     */
    public const int MOVE_SOURCE_CANDIDATE_LIMIT = 64;

    /**
     * Title ids per metadata-merge pass, to stay within SQLite's limit on statement
     * parameters.
     */
    public const int METADATA_MERGE_CHUNK = 400;

    /**
     * How many file IDs one batch of {@see \App\Library\Statistics\FileAddedDatesOwed} covers,
     * so a batch holds the write lock for at most about a quarter of a second on a library of
     * 700,000 files.
     */
    public const int FILE_ADDED_DATES_IDS_PER_BATCH = 5000;

    /** The largest request body the Tabularr Metadata Provider reads. Plex sends about 500 bytes. */
    public const int PLEX_PROVIDER_BODY_MAX_BYTES = 16_384;

    /** The largest answer the Tabularr Metadata Provider sends. A season of 2,000 episodes with long summaries stays under it. */
    public const int PLEX_PROVIDER_ANSWER_MAX_BYTES = 8_388_608;

    /**
     * The most episodes one season is answered with, the lowest numbers first, which holds for each
     * season alone when several are read at once, the reads of their directors, writers, and stills
     * included. An answer of every episode of a series stops after the season that takes it past this
     * number, so it holds whole seasons, each with its text and its crew.
     */
    public const int PLEX_PROVIDER_EPISODES_PER_ANSWER = 2000;

    /** The most seasons one series is answered with. */
    public const int PLEX_PROVIDER_SEASONS_PER_ANSWER = 500;

    /** The Tabularr Metadata Provider starts no further read once an answer took this long. Plex's queue waits for it. */
    public const float PLEX_PROVIDER_ANSWER_SECONDS = 3.0;

    /**
     * Requests a second the Tabularr Metadata Provider answers once its burst is used up, for each Plex
     * that Tabularr has a connection to and for every other caller together. Plex's Refresh All
     * Metadata of 255 series on a lab server sent about 40 a second for 25 seconds, and Plex never asks
     * again for an item it was refused, so the rate stays well above that while it still stops a caller
     * that asks without end.
     */
    public const int PLEX_PROVIDER_REQUESTS_PER_SECOND = 100;

    /** Requests the Tabularr Metadata Provider answers at once before the rate above holds, which covers a refresh of about a thousand series. */
    public const int PLEX_PROVIDER_REQUEST_BURST = 2000;

    /**
     * An answer of the Tabularr Metadata Provider counts as one request more against the rate for each
     * this many episodes it was made from, because the time an answer takes grows with its episodes.
     * Every episode of a series of 1,255 episodes takes about 70 ms to answer, so callers that asked
     * for it again and again at one request each would stay far inside the rate and slow every page
     * of the app. Plex asks once for each season with its episodes, and a season of fewer episodes
     * than this counts as one request.
     */
    public const int PLEX_PROVIDER_EPISODES_A_REQUEST = 25;

    /**
     * Refusals for the rate that the Tabularr Metadata Provider keeps as rows of Recent Requests in one
     * minute. A caller that asks without end is refused far more often, and a row for each refusal
     * would make the app write to its database as fast as that caller asks.
     */
    public const int PLEX_PROVIDER_REFUSALS_KEPT_A_MINUTE = 60;

    /** Replaced addresses of the Tabularr Metadata Provider that are still told apart from any other wrong one. */
    public const int PLEX_PROVIDER_REPLACED_KEPT = 5;

    /** A Plex server that lists the provider and has not asked for this many days is named on the page. */
    public const int PLEX_PROVIDER_QUIET_DAYS = 14;

    /** The days the requests Plex made of the metadata provider are kept for the Recent Requests list. */
    public const int PLEX_PROVIDER_REQUEST_DAYS = 7;

    /**
     * The most requests kept for the Recent Requests list, the newest. On a test server with 255
     * series and 6,102 episodes, Plex made 6.3 requests a series when it first scanned them and
     * 3.7 in a Refresh All Metadata, because it asks once for a show and once for each season with
     * its episodes, not once for each episode. A row takes about 200 bytes with its indexes, so
     * this keeps at most about 10 MB and holds the first scan of 7,000 series or a refresh of
     * 13,000.
     */
    public const int PLEX_PROVIDER_REQUESTS_KEPT = 50_000;

    /** The most orders of one series a provider is asked for, its own numberings first. */
    public const int EPISODE_ORDERS_PER_TITLE = 40;

    /** How long a media server shows a file wrong before a notification names it. */
    public const int EPISODE_GUARD_ANNOUNCE_AFTER_SECONDS = 3600;

    /** Titles whose episode map is read, matched, and written at a time. */
    public const int EPISODE_MAP_TITLE_CHUNK = 25;

    /**
     * Series that Rebuild Episode Matches matches and merges again between two looks at Stop, its time
     * limit, and the library scans. A step of 10 series took about 0.17 seconds on a copy of a
     * library of 10,888 series, measured 2026-12-12, so a scan that starts waits no longer than
     * that for the run to end, and each step's writes are as short.
     */
    public const int REBUILD_EPISODE_MATCHES_SERIES_PER_STEP = 10;

    /** Run cap of Rebuild Episode Matches, which the next run goes on from. */
    public const int REBUILD_EPISODE_MATCHES_RUN_TIME_LIMIT_SECONDS = 3600;

    /** Episode ids a provider is asked to convert for one title in one pass, so one long series cannot hold it. */
    public const int EPISODE_ID_CONVERSIONS_PER_TITLE = 200;

    /**
     * Episode ids one daily refresh asks a provider to convert for the series whose links were never
     * asked, half an hour at TMDB's 20 requests a second, so an install that had its series before
     * the links were asked gets them over its first days of refreshes. A copy of a library of 10,848
     * TMDB series needed 312,460 such requests (2026-12-12), about nine refreshes.
     */
    public const int EPISODE_ID_CONVERSIONS_PER_REFRESH = 36000;

    /** File or title ids per title-tag lookup, to stay within SQLite's parameter limit. */
    public const int TITLE_TAG_SELECTION_CHUNK_SIZE = 500;

    /** Maximum characters in a title-tag label. */
    public const int TITLE_TAG_LABEL_MAX_LENGTH = 80;

    /** Maximum characters in a title-tag group name, the same as a tag label. */
    public const int TITLE_TAG_GROUP_NAME_MAX_LENGTH = 80;

    /** Maximum characters in a title-tag name filter's regular expression. */
    public const int TITLE_TAG_FILTER_PATTERN_MAX_LENGTH = 256;

    /** Maximum PCRE match steps for one title-tag name. */
    public const int TITLE_TAG_FILTER_MATCH_LIMIT = 10000;

    /** Maximum PCRE backtracking depth for one title-tag name. */
    public const int TITLE_TAG_FILTER_DEPTH_LIMIT = 100;

    /** Font Awesome recommended choices used when a new title tag gets a random icon. */
    public const array TITLE_TAG_RANDOM_ICONS = [
        'fa-tag', 'fa-star', 'fa-film', 'fa-tv', 'fa-music', 'fa-book',
        'fa-gamepad', 'fa-camera', 'fa-download', 'fa-user', 'fa-heart', 'fa-bolt',
    ];

    /**
     * The tag sync mode of a connection with no `tag_sync_connections` row. That table has
     * no column defaults, so the `TITLE_TAG_SYNC_DEFAULT_*` constants own every default.
     * Each string is a value its column's CHECK constraint allows.
     */
    public const string TITLE_TAG_SYNC_DEFAULT_MODE = 'off';

    /** Pull reads the app's tags and never writes to it. */
    public const string TITLE_TAG_SYNC_DEFAULT_DIRECTION = 'pull';

    /** The tag sync runs after the connection's own sync. */
    public const string TITLE_TAG_SYNC_DEFAULT_SCHEDULE = 'with_app';

    /** Minutes between runs once a connection's tag sync has its own schedule. */
    public const int TITLE_TAG_SYNC_DEFAULT_INTERVAL_MINUTES = 360;

    /**
     * The own-schedule intervals the sync settings dialog offers, in minutes. Those under
     * `schedules.minimum_interval_minutes` are left out, and a connection's own interval is
     * added when it is none of them.
     *
     * @var list<int>
     */
    public const array TITLE_TAG_SYNC_INTERVAL_CHOICES_MINUTES = [30, 60, 120, 180, 360, 720, 1440, 10080];

    /** Every remote tag syncs until the user writes a filter. */
    public const string TITLE_TAG_SYNC_DEFAULT_SCOPE = 'all';

    /** New tags keep the app's dashes and underscores. */
    public const bool TITLE_TAG_SYNC_DEFAULT_CLEAN_SEPARATORS = false;

    /** New tags keep the app's letter case. */
    public const bool TITLE_TAG_SYNC_DEFAULT_SMART_CASE = false;

    /** Smart case also keeps unknown short words without vowels uppercase, such as PMM. */
    public const bool TITLE_TAG_SYNC_DEFAULT_KEEP_SHORT_UPPER = true;

    /** New tags get no color. */
    public const bool TITLE_TAG_SYNC_DEFAULT_RANDOM_COLORS = false;

    /** New tags get no icon. */
    public const bool TITLE_TAG_SYNC_DEFAULT_RANDOM_ICONS = false;

    /** Newly imported tags appear in the media detail panel by default. */
    public const bool TITLE_TAG_SYNC_DEFAULT_SHOW_IN_MEDIA_PANEL = true;

    /** A new remote tag joins the tag another connection links under the same name. */
    public const bool TITLE_TAG_SYNC_DEFAULT_LINK_SAME_NAMES = true;

    /** A tag deleted in the app is archived here. */
    public const string TITLE_TAG_SYNC_DEFAULT_REMOTE_DELETE = 'archive';

    /** Maximum title-tag chips shown in a media-table cell before a +N indicator. */
    public const int TITLE_TAG_CHIP_DISPLAY_LIMIT = 4;

    /**
     * Tag chips shown on the detail panel header when `ui.title_tags_in_detail` is
     * `limited`. The header is a fixed height, so it shows fewer than the table.
     */
    public const int TITLE_TAG_DETAIL_CHIP_LIMIT = 3;

    /**
     * Automatic tags from one origin that may fold into a single chip on the detail panel
     * header when `ui.title_tags_in_detail` is `group` and the row is full. Six Plex
     * collections become one "Plex 6" chip.
     */
    public const int TITLE_TAG_DETAIL_FOLD_MIN = 2;

    /** Maximum titles listed in one tag's titles dialog. */
    public const int TITLE_TAG_TITLES_DIALOG_LIMIT = 250;

    /** Tags a user may pin to the top of the tags list in path navigation. */
    public const int PATH_NAV_TAG_PINS_MAX = 20;

    /** Maximum changed title ids carried by one realtime title-tag event. */
    public const int TITLE_TAG_EVENT_MAX_TITLE_IDS = 200;

    /** Maximum queued title evaluations drained by one rule pass. */
    public const int TITLE_TAG_RULE_RECONCILE_BATCH_SIZE = 500;

    /** Default time limit for one Sync Title Tags run. */
    public const int SYNC_TITLE_TAGS_RUN_TIME_LIMIT_SECONDS = 600;

    /** Maximum titles shown in each explainable auto-rule preview category. */
    public const int TITLE_TAG_RULE_PREVIEW_SAMPLE_SIZE = 20;

    /**
     * Titles per tag update sent to Sonarr, Radarr or Lidarr. On Radarr 6.3, 300 answered
     * at once and 925 took 10 s.
     */
    public const int TITLE_TAG_PUSH_CHUNK_SIZE = 250;

    /** The wait before retrying a failed tag update, multiplied by the attempt count. */
    public const int TITLE_TAG_PUSH_RETRY_SECONDS = 300;

    /**
     * Attempts after which a tag update stops being retried. The tag reconcile task queues
     * it again if the change is still needed.
     */
    public const int TITLE_TAG_PUSH_MAX_ATTEMPTS = 5;

    /**
     * Tag updates a web request sends itself before leaving the rest to the reconcile task,
     * so tagging a whole folder does not wait for every remote write.
     */
    public const int TITLE_TAG_PUSH_INLINE_LIMIT = 500;

    /** Tag updates the reconcile task sends per batch. */
    public const int TITLE_TAG_PUSH_TASK_BATCH_SIZE = 500;

    /**
     * Tag updates queued per database statement. Each takes three parameters, so 200 stays
     * within the 999-parameter limit of older SQLite builds.
     */
    public const int TITLE_TAG_OWED_PUSH_INSERT_ROWS = 200;

    /**
     * Rows the music-identity catch-up reads at a time, so a newly imported library does
     * not load all of them at once. Used by
     * {@see \App\Library\Identity\MusicTagIdentityRefiner} and
     * {@see \App\Library\Identity\PeopleCreditRouter}.
     */
    public const int MUSIC_IDENTITY_SWEEP_BATCH_SIZE = 500;

    /** How often, in seconds, batched scan status updates are sent to the browser. */
    public const int MERCURE_ROW_UPDATE_BATCH_FLUSH_INTERVAL_SECONDS = 5;

    /**
     * Files added or changed in one scan past which the scan stops sending one live update per file
     * and sends them in batches instead. The browser refreshes the rows either way.
     */
    public const int MERCURE_ROW_UPDATE_PER_FILE_THRESHOLD = 5000;

    /**
     * Files a scan's walk adds before it tells an open Media page about them. The walk stores each
     * file as it finds it, and a first scan of a large library walks for an hour, so the page
     * shows the files in steps of this many rather than nothing until the walk ends.
     */
    public const int SCAN_WALK_ROW_ANNOUNCE_FILES = 2000;

    /**
     * New files a library scan writes in one transaction, each with its title, volume, entry, and
     * item rows. Committing each file alone wrote the index pages of its folder again for every
     * file, which a first scan waited on, and a person's own write waits behind at most one batch.
     * See {@see \App\Library\Scanner\ScannedFilePipeline} `writeNewFiles()`.
     */
    public const int SCAN_NEW_FILES_PER_WRITE = 100;

    /**
     * New files a library scan's walk writes before it sets the index of the file names aside and
     * builds it once when the walk ends. Each new file cost the index about 1 ms, and building the
     * index of a million files takes about 20 s, so a walk that adds fewer files keeps the index's
     * triggers. See {@see \App\Library\Scanner\FileNameIndexPause}.
     */
    public const int SCAN_FILE_NAME_INDEX_ASIDE_FILES = 20_000;

    /**
     * The most files a library's affinity recompute writes in one statement, so a person's write
     * waits behind one chunk rather than behind every file of a moved path. See
     * {@see \App\Library\Libraries\LibraryRepository} `recomputeAffinity()`.
     */
    public const int LIBRARY_AFFINITY_CHUNK_FILES = 20_000;

    /**
     * The most directories one affinity write names. Moving the 317,117 files of a music path in
     * 22,952 folders on a copy of a library with 1,076,730 files, 500 folders a write made 46
     * writes, took 2.7 s, and kept a write made every 20 ms meanwhile waiting at most 0.29 s, where
     * one statement kept it waiting 2.4 s. 2,000 folders a write made 16 writes, took 3.2 to 4.8 s,
     * and let a write wait 1.2 s once, because a statement that names more folders reads more of
     * the directory index for each.
     */
    public const int LIBRARY_AFFINITY_CHUNK_DIRECTORIES = 500;

    /** Default seconds a watched folder must be idle before a scan fires. */
    public const int WATCH_DEBOUNCE_SECONDS = 15;

    /** Seconds to block for inotify output at most before servicing timers. */
    public const float WATCHER_READ_TIMEOUT_SECONDS = 1.0;

    /**
     * The longest the watcher spends counting the directories it is about to watch, in
     * seconds. A count stopped by it is a lower bound. It keeps the background runner's pass
     * well inside {@see self::BACKGROUND_STALE_SECONDS}. About 15 s for 91,500 directories
     * on the live library on 2026-08-22.
     */
    public const float WATCH_SCOPE_COUNT_BUDGET_SECONDS = 20.0;

    /**
     * How long the watcher waits for its inotifywait child to exit after each signal when it
     * stops it, in seconds. A child still running after SIGTERM gets SIGKILL, and one still
     * running after that is left rather than reaped.
     */
    public const float WATCHER_STOP_GRACE_SECONDS = 1.0;
    /** More pending folders than this under one watched path coalesce to a full scan. */
    public const int WATCHER_STORM_THRESHOLD = 25;

    /**
     * The most event paths the watcher keeps per folder for the look that follows its watch
     * scan. A folder past it keeps its latest paths.
     */
    public const int WATCHER_SETTLE_PATHS_PER_FOLDER = 64;

    /**
     * The least time between two looks at a scanned folder's files, in seconds. Each look opens
     * the files, so the floor bounds how often a share is asked.
     */
    public const int WATCHER_SETTLE_MIN_GAP_SECONDS = 15;

    /**
     * The looks that follow the first look after a rescan of settled files, each one gap twice
     * the last. Each look opens the files, so the count bounds how often a share is asked.
     */
    public const int WATCHER_SETTLE_TAIL_LOOKS = 4;

    /** Maximum distinct changed directories a scan-ledger notification may fan out. */
    public const int MEDIA_SERVER_NOTIFY_STORM_CAP = 25;

    /**
     * How old Plex's list of library folders may be, and how often a path in none of them has it
     * read. Twelve small reads an hour, and a folder moved in Plex is followed in minutes.
     */
    public const int PLEX_SECTION_LIST_SECONDS = 300;

    /** The oldest list used while Plex does not answer, long enough for a Plex that restarts. */
    public const int PLEX_SECTION_LIST_KEPT_SECONDS = 600;

    /** How long a failed read of the list is not tried again. A Plex that hangs holds it until its timeout. */
    public const int PLEX_SECTION_LIST_RETRY_SECONDS = 10;

    /** How old a Sonarr, Radarr or Lidarr tag list may be. One small read a minute while titles are tagged. */
    public const int SERVARR_TAG_LIST_SECONDS = 60;

    /** Short timeout for best-effort media-server change notifications. */
    public const int MEDIA_SERVER_NOTIFY_HTTP_TIMEOUT_SECONDS = 4;

    // Background runner.

    /**
     * How old the background runner's last check-in may be before it counts as not
     * running. It is three missed check-ins, and it covers scheduling, connection monitoring
     * and folder watching, which share one process. See
     * {@see \App\Core\Background\BackgroundRunner}.
     */
    public const int BACKGROUND_STALE_SECONDS = 90;
    /**
     * How long a runner that still runs on this host may go without checking in before a new
     * runner replaces it. A runner cannot renew its lease while Optimize Databases vacuums the
     * database, which took six minutes on a library of about a million files, so a late
     * heartbeat of a live runner is waited out this long. A runner that is replaced ends at its
     * next renewal. See {@see \App\Core\Background\BackgroundSupervisor}.
     */
    public const int BACKGROUND_UNRESPONSIVE_SECONDS = 1800;
    /**
     * How long after its launch a background runner that has ended is replaced, in seconds, when it
     * ended while it started. The wait doubles after each such start in a row, up to
     * {@see self::BACKGROUND_UNRESPONSIVE_SECONDS}. A runner that still runs is never replaced for
     * being slow to start. A runner that kept its lease for longer than this had started, and one
     * that ends after that is replaced at the next check. See
     * {@see \App\Core\Background\BackgroundSupervisor}.
     */
    public const int BACKGROUND_START_SECONDS = 60;
    /** The shortest time between two checks that the background runner is alive. */
    public const int BACKGROUND_MIN_CHECK_INTERVAL_SECONDS = 60;

    /** Target interval between reachability probes of the same configured service. */
    public const int CONNECTION_MONITOR_CYCLE_SECONDS = 300;
    /** Consecutive failed probes required before a reachable connection is declared lost. */
    public const int CONNECTION_MONITOR_FAILURE_THRESHOLD = 2;
    /**
     * How many days an outage the monitor found is kept after it ended. A run compares the outage it
     * met with these when it ends, so they are kept for longer than a run lasts.
     */
    public const int CONNECTION_OUTAGE_KEPT_DAYS = 30;
    /**
     * Connect timeout for one background reachability probe. It is longer than the two seconds
     * Windows takes to refuse a connection to a closed port, which it asks again twice before it
     * gives up, and than the 2.5 s the same refusal takes with every processor busy, so the probe
     * hears the refusal and says that nothing is accepting connections
     * there rather than that the request ran out of time. A live connection connects long
     * before it, so it costs a check of one nothing.
     */
    public const int CONNECTION_MONITOR_CONNECT_TIMEOUT_SECONDS = 3;
    /** Total timeout for one background reachability probe. */
    public const int CONNECTION_MONITOR_REQUEST_TIMEOUT_SECONDS = 5;

    /**
     * Consecutive requests a metadata provider pass may send without an answer before it ends.
     * See {@see \App\MetadataProvider\MetadataProviderPass}.
     */
    public const int METADATA_PROVIDER_NETWORK_FAILURE_LIMIT = 5;
    /** Times a metadata provider request answered 429 is sent again before it fails. */
    public const int METADATA_PROVIDER_RATE_LIMIT_RETRIES = 3;
    /** Seconds a metadata provider's 429 without a `Retry-After` header waits before its retry. */
    public const int METADATA_PROVIDER_RATE_LIMIT_WAIT_SECONDS = 10;
    /** The longest wait a metadata provider's `Retry-After` header can ask for, in seconds. */
    public const int METADATA_PROVIDER_RETRY_AFTER_CAP_SECONDS = 60;
    /**
     * The longest a metadata provider's turn tries the shared turn file's lock, in microseconds, before
     * it takes its turn from its own process's schedule. A blocking lock on an NFS share waited 30.6 s
     * once on a lab guest. See {@see \App\MetadataProvider\MetadataProviderRateLimiter}.
     */
    public const int METADATA_PROVIDER_TURN_LOCK_WAIT_MICROSECONDS = 2_000_000;
    /**
     * The most titles of a metadata provider's owed list that one scan's pass works beyond its own
     * scope when the pass does not fetch every title, as a plain Library Scan's does not, oldest first.
     * The rest stay owed for the next scans or for Get Latest, whose pass fetches every title and works
     * the whole list, because a provider turned on for a large library owes it every title, and a
     * scan that worked 46,605 of them at about 200 a minute held the scan queue for about 3.8 hours.
     * A thousand titles take about 5 minutes at that pace. See {@see \App\MetadataProvider\MetadataProviderTitleSync}.
     */
    public const int METADATA_PROVIDER_OWED_TITLES_PER_PASS = 1_000;
    /** How long a metadata provider's turn waits between two tries of the turn file's lock, in microseconds. */
    public const int METADATA_PROVIDER_TURN_LOCK_RETRY_MICROSECONDS = 2_000;
    /**
     * Requests in a row whose 429 retries all ran out before a metadata provider pass ends, so
     * the next run resumes rather than one pass waiting out the cap title after title.
     */
    public const int METADATA_PROVIDER_RATE_LIMITED_REQUEST_LIMIT = 3;
    /**
     * Answers in a row with a status of 500 or higher before a metadata provider pass ends, so a
     * provider that is down is not asked for every title of the pass. It is two batches of
     * {@see self::METADATA_PROVIDER_CONCURRENCY}, because one batch can hold a few records the
     * provider fails every time while it answers the rest.
     */
    public const int METADATA_PROVIDER_SERVER_ERROR_LIMIT = 20;
    /**
     * Metadata provider requests sent at once, each batch spaced by the provider's limiter. A
     * batch waits for its slowest answer, so the batch is sized for the limiter's window to outlast
     * a round trip: 10 at TMDB's 20 a second is 500 ms, and a 375 ms round trip bound 6. It divides
     * the limiter's 20 a second, because the limiter lets two batches go out within one second only
     * when together they fit it, so batches of 12 waited a whole second each and a pass sent 12
     * requests a second.
     */
    public const int METADATA_PROVIDER_CONCURRENCY = 10;
    /**
     * Days a metadata provider title is held before the daily refresh must have fetched it again.
     * TMDB's API terms forbid keeping its data for more than six months, and this leaves a month
     * for failures. Each refresh takes a slice of the oldest titles, so none passes this age.
     */
    public const int METADATA_PROVIDER_REFETCH_AGE_DAYS = 150;
    /**
     * Days before the age limit a metadata provider title enters the daily refresh's slice. A
     * younger title is left to the change feed, which refetches what the provider changed. A
     * library fetched in one day then comes due at most a sixtieth a day.
     */
    public const int METADATA_PROVIDER_REFETCH_SPREAD_DAYS = 60;
    /**
     * Days over which the daily refresh fetches every title again when Tabularr starts keeping
     * facts a provider already answered, so the new columns fill a slice a day rather than in one
     * burst. The schema step that adds the columns marks each fetched title due by this many days
     * after it runs.
     */
    public const int METADATA_PROVIDER_NEW_FACTS_SPREAD_DAYS = 14;
    /**
     * Days a metadata provider title's data is kept without a fetch that answers. A failed fetch of
     * an older row clears its data, which TMDB's six-month limit on keeping its data requires.
     */
    public const int METADATA_PROVIDER_KEEP_DAYS = 180;
    /**
     * The actors a metadata provider's credits keep per title, in billing order, as
     * {@see self::PLEX_CAST_LIMIT} does for Plex.
     */
    public const int METADATA_PROVIDER_CAST_LIMIT = 50;
    /** Connect and fetch timeouts in seconds for a metadata provider's images. */
    public const int METADATA_PROVIDER_IMAGE_CONNECT_TIMEOUT_SECONDS = 3;
    public const int METADATA_PROVIDER_IMAGE_FETCH_TIMEOUT_SECONDS = 8;
    /** Maximum response bytes for a metadata provider's image. A `w1280` backdrop is about 300 KB. */
    public const int METADATA_PROVIDER_IMAGE_MAX_BYTES = 5242880;
    /** Metadata provider credits one expiry or connection purge deletes per transaction. */
    public const int METADATA_PROVIDER_CREDIT_CHUNK = 2000;
    /** Titles Clear Connection Data takes a media server's cast of per transaction, which holds about 500 credits. */
    public const int CONNECTION_CLEAR_TITLE_CHUNK = 20;
    /** Media manager files Clear Connection Data deletes per transaction, with their custom formats. */
    public const int CONNECTION_CLEAR_FILE_CHUNK = 500;
    /** Rows of any other table Clear Connection Data deletes per transaction. */
    public const int CONNECTION_CLEAR_ROW_CHUNK = 1000;
    /** Titles one metadata provider pass reads, resolves and writes per chunk. */
    public const int METADATA_PROVIDER_TITLE_CHUNK = 300;
    /**
     * Series a chunk fetches and saves the episode lists of at a time. A slice is two of
     * {@see METADATA_PROVIDER_CONCURRENCY}'s batches, so the requests still go out together, and
     * a lane holds only one slice's lists, because 300 series' lists at once held 800 MB.
     */
    public const int METADATA_PROVIDER_EPISODE_SLICE = 20;
    /**
     * Hours an owed metadata provider fetch waits after the provider answered it with a failure.
     * Each further failure waits four times longer: 1, 4 and 16 hours.
     */
    public const int METADATA_PROVIDER_OWED_FETCH_RETRY_HOURS = 1;
    /**
     * Failed answers after which an owed metadata provider fetch is settled, so a fetch that fails
     * the same way every time stops costing a request on every plain scan. The failed title row
     * leaves the title to Scan & Update.
     */
    public const int METADATA_PROVIDER_OWED_FETCH_FAILURE_LIMIT = 4;
    /**
     * Seconds before a metadata provider's login token expires that it counts as expired, so no
     * request carries a token about to lapse. TheTVDB issues a token for a month.
     */
    public const int METADATA_PROVIDER_TOKEN_EXPIRY_MARGIN_SECONDS = 86400;

    /**
     * Days of a metadata provider's change feed a refresh reads, one day per read. A refresh whose
     * coverage is older refetches the titles last fetched before that window. TheTVDB keeps 90 days
     * of updates, and TMDB's day reads reach back years.
     */
    public const int METADATA_PROVIDER_CHANGE_FEED_WINDOW_DAYS = 60;
    /**
     * 429 answers in one metadata provider pass, retries counted, at which Settings, Status warns
     * that the provider throttles the app although the pass finished.
     */
    public const int METADATA_PROVIDER_THROTTLED_ANSWER_WARNING = 20;
    /**
     * Hours a metadata provider pass that was throttled or refused stays a warning on Settings,
     * Status when no later pass replaces it. Two days outlasts one missed daily refresh.
     */
    public const int METADATA_PROVIDER_PASS_WARNING_HOURS = 48;

    /**
     * The weight of each signal in a metadata provider match score, keyed by
     * {@see \App\MetadataProvider\Matching\MatchSignal} value. A score is the weighted mean of
     * the signals a candidate has a value for, so a missing signal neither helps nor hurts.
     */
    public const array METADATA_PROVIDER_MATCH_WEIGHTS = [
        'title'    => 0.45,
        'year'     => 0.20,
        'seasons'  => 0.10,
        'runtime'  => 0.10,
        'language' => 0.10,
        'rank'     => 0.05,
    ];
    /**
     * The score a metadata provider match must reach to be accepted without a person, set from
     * the blind calibration's outcome curve over every movie and series.
     */
    public const float METADATA_PROVIDER_MATCH_ACCEPT_SCORE = 0.85;
    /**
     * The lead an accepted match must hold over the second candidate's score. A single candidate's
     * lead is its own score.
     */
    public const float METADATA_PROVIDER_MATCH_MARGIN = 0.10;
    /**
     * The title signal an accepted match must reach, whatever its score, so a namesake whose year
     * and runtime fit is still shown to a person.
     */
    public const float METADATA_PROVIDER_MATCH_TITLE_FLOOR = 0.90;
    /** The words a provider's first words retry searches, set from TheTVDB's misses in calibration run 9. */
    public const int METADATA_PROVIDER_MATCH_FIRST_WORDS = 4;
    /** Candidates per searched title whose details the matcher reads, highest preliminary score first. */
    public const int METADATA_PROVIDER_MATCH_DETAIL_READS = 3;
    /** Candidates a matcher calibration result keeps per title, highest score first. */
    public const int METADATA_PROVIDER_MATCH_CANDIDATES_KEPT = 5;
    /** The year signal of a candidate one year off the folder's, against 1 for the same year. */
    public const float METADATA_PROVIDER_MATCH_YEAR_NEAR_SCORE = 0.6;
    /** The runtime difference, as a fraction of the provider's, that still scores in full. */
    public const float METADATA_PROVIDER_MATCH_RUNTIME_FULL_FRACTION = 0.05;
    /** The runtime difference, as a fraction of the provider's, at which the runtime signal reaches 0. */
    public const float METADATA_PROVIDER_MATCH_RUNTIME_ZERO_FRACTION = 0.25;
    /** Titles the matcher calibration's stratified sample takes by default. */
    public const int METADATA_PROVIDER_CALIBRATION_SAMPLE_SIZE = 2000;
    /** The matcher calibration's default level: `full` hides every id from the matcher. */
    public const string METADATA_PROVIDER_CALIBRATION_LEVEL = 'full';
    /** The name style a matcher calibration searches under by default. */
    public const string METADATA_PROVIDER_CALIBRATION_NAME_STYLE = 'as_named';
    /** The titles a matcher calibration covers by default: a stratified sample. */
    public const string METADATA_PROVIDER_CALIBRATION_SCOPE = 'sample';
    /** The seed a matcher calibration's sample is drawn with by default. */
    public const string METADATA_PROVIDER_CALIBRATION_SEED = 'calibration';
    /** The provider a matcher calibration asks by default: '' is the first one with a usable connection. */
    public const string METADATA_PROVIDER_CALIBRATION_PROVIDER = '';
    /** Titles the matcher calibration reads, searches and grades per chunk. */
    public const int METADATA_PROVIDER_CALIBRATION_CHUNK = 120;
    /** Accept scores the matcher calibration's outcome curve is drawn at. */
    public const array METADATA_PROVIDER_CALIBRATION_CURVE_SCORES = [0.5, 0.55, 0.6, 0.65, 0.7, 0.75, 0.8, 0.85, 0.9, 0.95, 1.0];
    /** Margins the matcher calibration's outcome curve is drawn at. */
    public const array METADATA_PROVIDER_CALIBRATION_CURVE_MARGINS = [0.0, 0.05, 0.1, 0.15, 0.2];
    /** Title floors the matcher calibration grades each run at, beside the registry's own. */
    public const array METADATA_PROVIDER_CALIBRATION_TITLE_FLOORS = [0.0, 0.8, 0.85, 0.9, 0.95, 1.0];
    /** Result rows one page of the matcher calibration's results lists. */
    public const int METADATA_PROVIDER_CALIBRATION_PAGE_ROWS = 50;
    /**
     * Metadata Matches page size: the default, and the sizes the page offers. An address with
     * a size not on offer opens at the default.
     */
    public const int METADATA_PROVIDER_REVIEW_PAGE_ROWS = 25;
    public const array METADATA_PROVIDER_REVIEW_PAGE_SIZES = [10, 25, 50, 100];

    // Live updates (Mercure).

    /** Connect timeout in ms for sending a live update to the Mercure hub. */
    public const int MERCURE_TRANSPORT_CONNECT_TIMEOUT_MS = 500;
    /** Total timeout in seconds for sending a live update to the Mercure hub. */
    public const int MERCURE_TRANSPORT_TIMEOUT_SECONDS = 5;
    /** Failures in a row after which the app stops sending live updates for a while. */
    public const int MERCURE_TRANSPORT_CIRCUIT_FAILURE_THRESHOLD = 5;
    /** Seconds before the app tries sending live updates again after that. */
    public const int MERCURE_TRANSPORT_CIRCUIT_COOLDOWN_SECONDS = 30;

    /** Connect timeout in ms for asking the hub whether a browser is connected. */
    public const int MERCURE_PRESENCE_CONNECT_TIMEOUT_MS = 500;
    /** Total timeout in seconds for that question. Without an answer it counts as unknown. */
    public const int MERCURE_PRESENCE_TIMEOUT_SECONDS = 2;
    /** Seconds before the app asks the hub about the same topic again after it did not answer. */
    public const int MERCURE_PRESENCE_FAILURE_WINDOW_SECONDS = 30;

    // Idle memory release.

    /**
     * Connect timeout in seconds for the background runner's call asking the web server to
     * release memory ({@see \App\Scheduling\IdleMemoryReleaser}). The call is local, so it
     * connects at once or the web server is down.
     */
    public const int IDLE_RELEASE_CONNECT_TIMEOUT_SECONDS = 2;

    /**
     * Total timeout in seconds for that call. A release normally takes about a quarter of a
     * second. The limit stops a stuck web server from holding up the background runner's
     * schedules.
     */
    public const int IDLE_RELEASE_TIMEOUT_SECONDS = 5;

    /**
     * How long the background runner stops asking, in seconds, after the web server could
     * not be reached at all. Asking every 30 seconds would only add log lines. A browser
     * connecting resumes it at once.
     */
    public const int IDLE_RELEASE_UNREACHABLE_BACKOFF_SECONDS = 300;

    /**
     * How many rounds of requests a release pass sends to find every web worker. Each round
     * sends one request per configured worker at once. A pass stops early once a round
     * finds no new worker.
     */
    public const int IDLE_RELEASE_PROBE_ROUNDS = 2;

    /**
     * The longest the idle release waits, in seconds, for the web workers that restart to answer
     * again before it reads the web server's memory a second time. Every request sent while the
     * workers restarted was answered within 0.3 s on a Debian 13 guest and 0.61 s on a Windows 11
     * guest, and within 1.3 s while FrankenPHP started two workers' threads again on a Debian 13
     * guest with 167,267 files, so the limit is reached only by a worker that does not start, and
     * the reading is then left unknown. It runs once for each idle window, on the background runner.
     */
    public const int IDLE_RELEASE_RESTART_WAIT_SECONDS = 60;

    /**
     * The pause, in milliseconds, between two rounds of requests that ask whether the web
     * workers that restart are back, so a round that met only some of them is not repeated at
     * once.
     */
    public const int IDLE_RELEASE_RESTART_POLL_MS = 250;

    /**
     * How long, in milliseconds, a web worker holds a release request before answering, so
     * the requests sent at the same moment reach different workers. It is sent only when
     * there is more than one worker and no browser is connected.
     */
    public const int IDLE_RELEASE_PROBE_HOLD_MS = 150;

    /** The longest hold the release endpoint accepts, whatever a caller asks for. */
    public const int IDLE_RELEASE_PROBE_HOLD_MAX_MS = 1000;

    /**
     * How long, in seconds, the background runner waits before asking again once every
     * web worker has released its memory. A browser connecting resumes it at once. This
     * catches activity that is not a browser, such as `/hooks/*` webhooks, and a restarted
     * web server.
     */
    public const int IDLE_RELEASE_REPROBE_SECONDS = 3600;

    /**
     * The shortest time between two writes of a web worker's last-activity time, in
     * seconds. See {@see \App\Core\Diagnostics\WebTierActivityStamp}.
     */
    public const int WEB_ACTIVITY_STAMP_THROTTLE_SECONDS = 10;

    // Plex.

    /** Connect and fetch timeouts in seconds for the Plex Media Server API. */
    public const int PLEX_API_CONNECT_TIMEOUT_SECONDS = 5;
    public const int PLEX_API_FETCH_TIMEOUT_SECONDS = 30;
    /**
     * How many accounts of a Plex server a read of watch history asks at once, such as Set Episode
     * Order in Plex saving what every account watched of a series. One after another, a server with
     * sixty-four accounts waits for sixty-four round trips, and all at once it is asked sixty-four
     * things at the same moment.
     */
    public const int PLEX_WATCH_ACCOUNTS_AT_ONCE = 4;
    /**
     * How many requests a read of Plex's metadata service has in flight at once, such as the
     * seasons of a series in an order. One after another, a series with forty seasons waits for
     * forty round trips to plex.tv. Plex publishes no limit for the service, so a few at a time
     * keeps the read short without asking the service many things at the same moment.
     */
    public const int PLEX_METADATA_SERVICE_AT_ONCE = 4;
    /** Rows of one answer of Plex's metadata service, which refused 500. */
    public const int PLEX_METADATA_SERVICE_PAGE_SIZE = 100;

    /** Connect and fetch timeouts in seconds for Plex artwork downloads. */
    public const int PLEX_ARTWORK_CONNECT_TIMEOUT_SECONDS = 3;
    public const int PLEX_ARTWORK_FETCH_TIMEOUT_SECONDS = 8;

    /** Maximum response bytes for a proxied person photo. */
    public const int PERSON_PHOTO_MAX_BYTES = 5242880;

    /**
     * The width a Jellyfin or Emby person photo is asked for, which is TMDB's `w185` profile
     * size. Jellyfin 10.11 sends its own copy at 738 KB, where the Cast pane shows 48 pixels.
     */
    public const int JELLYFIN_FAMILY_PERSON_PHOTO_WIDTH_PX = 185;

    /** Items per page when reading a Plex library. */
    public const int PLEX_SYNC_PAGE_SIZE = 300;

    /**
     * Items per request when fetching the producers, which the Plex library listing leaves
     * out.
     */
    public const int PLEX_METADATA_BATCH_SIZE = 50;

    /**
     * Items per request when a batch of full episode details is asked for again after Plex took
     * longer than {@see PLEX_API_FETCH_TIMEOUT_SECONDS} to answer it, which it does while it reads
     * files over a network share for the first time. On lab guest 688, three batches of 50 ran
     * past the limit, and their markers and file checks stayed empty until the next run.
     */
    public const int PLEX_METADATA_RETRY_BATCH_SIZE = 10;
    /**
     * A title stores the first fifty billed actors from Plex full metadata, of the up to 200
     * Plex sends. The Cast pane lists every actor stored, so this is what the pane can show; the
     * billing past fifty is mostly uncredited parts.
     */
    public const int PLEX_CAST_LIMIT = 50;
    /** The actors a title keeps from a Jellyfin or Emby item, in billing order, as {@see self::PLEX_CAST_LIMIT} does for Plex. */
    public const int JELLYFIN_FAMILY_CAST_LIMIT = 50;
    /**
     * How long a Plex pass reuses a person it resolved before it reads the row again. The
     * read stamps a row older than half of {@see self::UNLINKED_PERSON_GRACE_HOURS}, so a
     * person the pass holds stays out of the sweep of Prune History and Logs however long it runs.
     */
    public const int PLEX_PERSON_CACHE_SECONDS = 3600;

    /**
     * Actor rows the detail sheet's Cast pane lists. The pane scrolls, so it lists the whole
     * cast, and the bound only keeps one odd title from drawing thousands of rows; the largest
     * cast a sync stores is a couple of hundred.
     */
    public const int DETAIL_CAST_ROWS = 500;

    // Jellyfin and Emby.

    /**
     * Connect and fetch timeouts in seconds for the Jellyfin and Emby API
     * ({@see \App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient}). The fetch timeout is longer
     * than Plex's, because the first page of a large library can take several seconds.
     */
    public const int JELLYFIN_FAMILY_API_CONNECT_TIMEOUT_SECONDS = 5;
    public const int JELLYFIN_FAMILY_API_FETCH_TIMEOUT_SECONDS = 60;

    /** Items per page when reading a Jellyfin or Emby library. */
    public const int JELLYFIN_FAMILY_SYNC_PAGE_SIZE = 500;

    /** Items per request when fetching specific known titles from Jellyfin or Emby. */
    public const int JELLYFIN_FAMILY_TARGETED_ID_BATCH_SIZE = 50;

    /**
     * About how many seconds one batch of a media server's read by id takes, at the server's
     * measured cost of fetching one item, which is about 40 Jellyfin items or 85 Plex items. A
     * caller with a time limit, such as Get Recent Changes from Managers and Servers, is asked
     * between two batches whether the read may go on, so the read stops within about one batch
     * of its limit, while each batch costs Jellyfin and Emby one request more to find the
     * full-access user.
     */
    public const int MEDIASERVER_TARGETED_STOP_BATCH_SECONDS = 15;

    /**
     * How far back, in seconds, a Jellyfin or Emby update pass re-reads from where the last
     * one ended. The overlap catches changes made while the last pass ran, and a clock
     * difference between the two machines.
     */
    public const int MEDIASERVER_INCREMENTAL_WALK_OVERLAP_SECONDS = 300;

    /**
     * The most change keys of the items its walks read that one run of Get Recent Changes from
     * Managers and Servers keeps, each a 64-bit hash, about 20 MB in all. A key past it is not
     * kept, so its change is read again by the next run, as if no walk had read it.
     */
    public const int MEDIASERVER_READ_KEYS_LIMIT = 500_000;

    /**
     * How many seconds before the server's count a Jellyfin or Emby show must have last changed
     * for the check of each show to read it, because the server may still be reading a show
     * that changed later, so its count can move under the read. Such a show waits for the next
     * run, and the library's stored count stays, so that run checks the library again.
     */
    public const int MEDIASERVER_SHOW_SETTLE_SECONDS = 300;

    /**
     * How many artist folders a music update may look up one by one before it reads the
     * whole library instead. At this limit the lookups take about 22 s, against 30 to 60
     * minutes for a full read. It bounds the read by artist folder alone: a Plex music update
     * whose albums all carry a Plex id, from the change feed or from the last read, asks Plex
     * for those albums by id however many artists they span, and falls back to the folders
     * only for an album with no id or an answer that does not hold exactly the albums asked
     * for, see {@see \App\Connections\Plex\Services\PlexSyncService}. The cost decision of
     * {@see \App\MediaServer\Support\MediaServerScopeDispatch} does not apply, because that
     * dispatch reads movies and shows by id and never an album.
     */
    public const int MEDIASERVER_MAX_SCOPED_MUSIC_ARTISTS = 50;

    /**
     * How many albums one request of Plex's read of named albums asks for, through
     * `album.id=a,b,…` on a music section's tracks. Plex 1.43.6 answered 40 albums in 35 to
     * 47 ms, and 200 Plex ids keep the request's address near 1.5 KB.
     */
    public const int PLEX_ALBUMS_PER_REQUEST = 200;

    /**
     * The label keys one request of {@see \App\Connections\Plex\Clients\PlexApiClient::getLabeledAlbumKeys()}
     * names, because the keys travel in the address and a server can hold thousands of labels.
     * A hundred keys of six digits make an address of about 750 characters.
     */
    public const int PLEX_LABEL_FILTER_KEYS_PER_REQUEST = 100;

    /**
     * The waits, in seconds, before each read of a title whose changed file a media server
     * had not listed yet. The first follows the scan that found the file, and each later one
     * follows a read that still did not list it, so the reads come 1, 5, and 15 minutes after the
     * scan. After the last the file waits on its library's scans, and Get Recent Changes from
     * Managers and Servers, which reads each server's change feed every 15 minutes, names it once
     * the server holds it. Plex listed a renamed file in 25 s in the lab, and Jellyfin in 94 s, and
     * on a production server on 2026-12-07 Plex listed new episodes by the first read while
     * Jellyfin and Emby had not by the second of the six reads there were then.
     *
     * @var list<int>
     */
    public const array MEDIASERVER_OWED_READ_DELAYS_SECONDS = [60, 240, 600];

    /**
     * Seconds Tabularr adds to a Jellyfin or Emby server's own wait before it reads a folder a library
     * scan names, so a read that follows the request comes after the server's read rather than
     * during it. Jellyfin 10.11.11 with its LibraryMonitorDelay at 60 listed a renamed series 62.7
     * to 62.9 s after the request on the lab, see {@see \App\MediaServer\Notify\ServerFolderReadWait}.
     */
    public const int MEDIASERVER_FOLDER_READ_MARGIN_SECONDS = 30;

    /**
     * How often the connection monitor asks a Jellyfin or Emby server how long it waits before it
     * reads a changed folder, as often as it asks a media manager whether it writes NFO files.
     */
    public const int MEDIASERVER_FOLDER_READ_WAIT_ASK_SECONDS = 3600;

    /**
     * How long past the last of its own reads Set Episode Order holds the first owed read of a series
     * whose server was still applying the new order, in seconds, so Finish Media Server Reads makes
     * that read only where the run stopped first, see
     * {@see \App\MediaServer\EpisodeOrders\OrderFollowUps::readSoon()}.
     */
    public const int MEDIASERVER_ORDER_FOLLOW_UP_HOLD_SECONDS = 30;

    /**
     * When Finish Media Server Reads reads a series again between its owed reads after Set Episode
     * Order changed its order, in seconds after the change: 2, 3, and 4 minutes, between the owed
     * reads 1 and 5 minutes after it. A server that moves no file in the first minute and then moves
     * them all so has its counts on the series' card within a minute, rather than at the read 5
     * minutes after the change. Each read asks the server for the one series, and a read that finds
     * nothing new changes nothing, see {@see \App\MediaServer\EpisodeOrders\OrderFollowUps::run()}.
     *
     * @var list<int>
     */
    public const array MEDIASERVER_ORDER_FOLLOW_UP_BETWEEN_READS_SECONDS = [120, 180, 240];

    /**
     * How many days a sync of Plex goes by what it found of a new GUID Plex gave a series before it
     * reads Plex's list again, because Plex can change the list while the GUID stays. One read takes
     * about 0.2 seconds, see {@see \App\MediaServer\EpisodeOrders\SameShowCheck}.
     */
    public const int SAME_SHOW_ANSWER_DAYS = 7;

    /**
     * How many scans of its library a media server may finish without listing a waiting file
     * before the app takes that as the server's answer that it holds no such file. A file
     * waits on scans when the server neither watches its folders nor is asked to scan, or when
     * the timed reads ran out. Two scans, because a scan can start before a copy finishes.
     */
    public const int MEDIASERVER_OWED_READ_LIBRARY_SCANS = 2;

    /**
     * How many days a changed file may wait on a media server that cannot be read, or that never
     * scans its library, before the app takes the silence as the server's answer that it holds no
     * such file. The wait ends with a notice, and Scan & Update reads the file.
     */
    public const int MEDIASERVER_OWED_READ_MAX_AGE_DAYS = 14;

    /**
     * How many days the app remembers the folder a title left whole, so that a read of the media
     * server, such as Scan & Update's, that still sees a file there has the server drop it. It is
     * longer than a month, so Deep Scan & Update on its seeded schedule comes within it.
     */
    public const int MEDIASERVER_LEFT_FOLDER_DAYS = 45;

    /**
     * How much older than a server's last scan of a library a file's mtime may be and still
     * wait on that library when a scan fills it for the first time. Plex's scan time is its own
     * clock and the mtime is the writer's, so the margin covers a clock or an hour's time zone
     * slip between them, toward waiting.
     */
    public const int MEDIASERVER_FIRST_FILL_CLOCK_MARGIN_SECONDS = 3600;

    /**
     * How much newer than a Jellyfin or Emby library's stored watermark a file's mtime must be
     * before the file is taken as written after it, so it cannot be an item the server saved
     * before that watermark and sends no proven filtered walk to the full walk. The watermark
     * is the server's clock and the mtime is the writer's, so the margin covers a clock or an
     * hour's time zone slip between them, toward the full walk.
     */
    public const int MEDIASERVER_WALK_NEW_FILE_CLOCK_MARGIN_SECONDS = 3600;

    /**
     * How long after the first title falls due a follow-up read also waits for, in seconds, so
     * titles that fall due together are read by one task. Watch scans each record their own due
     * time, and the folder watcher scans the episodes of a season a minute or two apart as they
     * arrive, so without the window each would queue its own follow-up.
     */
    public const int MEDIASERVER_OWED_READ_COALESCE_SECONDS = 120;

    /**
     * Titles a scan asks a media manager to rescan, because a changed file was not listed, in
     * one Ask Connections to Rescan run. More than this queues another run, chained until every
     * such title has been asked.
     */
    public const int MEDIAMANAGER_UNLISTED_RESCAN_CAP = 25;

    /**
     * Hours an owed media manager read waits after each read that did not answer for the title,
     * one entry per read. The scan reads the title first, then once an hour later and once a
     * day after that. The read after the last wait settles the title as not listed by its
     * media manager, and an event for the title reopens it for one read.
     *
     * @var list<int>
     */
    public const array MEDIAMANAGER_OWED_READ_DELAYS_HOURS = [1, 24];

    /**
     * The longest a title with a file in use holds its own rescan back, counted from when it was
     * first held. A folder something always writes to would otherwise hold its title for good.
     */
    public const int MEDIAMANAGER_RESCAN_HOLD_LIMIT_SECONDS = 43200;

    /**
     * Minutes between runs of the seeded Get Recent Changes from Managers and Servers schedule. A run that finds no
     * change costs one request per connection, 0.3 s for six connections in the lab, so 96
     * runs a day cost about 30 s and 576 requests.
     */
    public const int RECENT_CHANGES_INTERVAL_MINUTES = 15;

    /**
     * Seconds each Get Recent Changes from Managers and Servers read reaches back before the newest change it took in,
     * so a change the service stamped earlier than it committed, or a clock the app and the
     * service disagree on, is still read. A change read twice inside it counts once.
     */
    public const int RECENT_CHANGES_OVERLAP_SECONDS = 600;

    /**
     * Seconds before this machine's clock a connection's first Get Recent Changes from Managers and Servers read starts,
     * so a Plex, Jellyfin or Emby server whose clock runs behind the app's loses no change it
     * stamps in that gap.
     */
    public const int RECENT_CHANGES_FIRST_READ_LOOKBACK_SECONDS = 3600;

    /**
     * Seconds of a Sonarr, Radarr or Lidarr history a scan reads to find a new title by the
     * record of the import that wrote its files, before it downloads the connection's whole
     * catalog. A title imported longer ago than this is looked up in the catalog, as before.
     * A day of history is a tenth of a second to a second at a busy library's import rate,
     * against 15 to 55 seconds for the catalog of a library of 11,700 series or 37,400 movies,
     * while a week of a busy Lidarr's history costs more than its artist list, measured in the
     * lab on 2026-11-29. A watch scan or Get Recent Changes from Managers and Servers scans a
     * new folder within minutes of its import.
     */
    public const int SERVARR_HISTORY_LOOKUP_SECONDS = 86400;

    /**
     * Records of a Sonarr, Radarr or Lidarr history one page of a scan's history lookup asks
     * for, newest first. On the lab's Sonarr 4, with a day of 100,349 imports, a page of 5,000
     * records arrived in about 5 seconds and 7.1 MB, while the whole day arrived only after
     * about 75 seconds, because Sonarr builds an answer whole before it sends a byte, measured
     * on 2026-11-30.
     */
    public const int SERVARR_HISTORY_LOOKUP_PAGE_SIZE = 5000;

    /**
     * The most records of a Sonarr, Radarr or Lidarr history a scan reads to find its new
     * titles, five pages of {@see SERVARR_HISTORY_LOOKUP_PAGE_SIZE}, past which it looks each
     * title the pages do not name up in the connection's catalog. Five pages arrive in about
     * 25 seconds, while the catalog of 11,700 series reads in 15 to 55 seconds, measured in the
     * lab on 2026-11-29.
     */
    public const int SERVARR_HISTORY_LOOKUP_MAX_RECORDS = 25000;

    /**
     * The largest page of a Sonarr, Radarr or Lidarr history a scan reads, past which it looks
     * the titles that page would have named up in the connection's catalog. A page of 5,000
     * records is about 7 MB, so the limit is reached only by records that carry far more than
     * an import's usual fields.
     */
    public const int SERVARR_HISTORY_LOOKUP_MAX_BYTES = 32 * 1024 * 1024;

    /** Items one request of a media server's changed items asks for. */
    public const int RECENT_CHANGES_PAGE_SIZE = 500;

    /**
     * The most changes Get Recent Changes from Managers and Servers reads from one connection before it acts on them and
     * saves that connection's cursor. A Jellyfin that saved 100,000 episodes again after a scan
     * is read in parts of this size, so a run that stops keeps every part it finished.
     */
    public const int RECENT_CHANGES_READ_PART_CHANGES = 5000;

    /**
     * The most titles the changes of one media server part may name before the part ends, so
     * the titles are read again by id rather than by walking their libraries. It is half of
     * {@see MEDIASERVER_MAX_TARGETED_ITEMS}, because a part ends only between two pages, and one
     * page of {@see RECENT_CHANGES_PAGE_SIZE} items names at most that many titles more. On
     * 2026-11-28 a part of 5,000 Jellyfin changes named about 4,100 series and walked four whole
     * libraries for 38 minutes.
     */
    public const int RECENT_CHANGES_READ_PART_TITLES = 1000;

    /**
     * Seconds one connection's read may take in one Get Recent Changes from Managers and Servers
     * run. Past it the run keeps what it read, says so, and goes on to the next connection, and
     * the next run reads that connection on from where this one stopped. It is a sixth of the
     * run's own limit, so one slow server never leaves the others unread.
     */
    public const int RECENT_CHANGES_CONNECTION_READ_LIMIT_SECONDS = 600;

    /**
     * Runs in a row in which the answer of one connection's changes began and did not arrive
     * within {@see RECENT_CHANGES_CONNECTION_READ_LIMIT_SECONDS}, after which Get Recent Changes
     * from Managers and Servers reads that connection on from an hour before the run, as a first
     * read does, and leaves the changes before it to the next library scan. A media manager can
     * answer only everything since a moment, so a history that took longer than the limit to
     * arrive takes as long on every later run and grows with every import.
     */
    public const int RECENT_CHANGES_TIMED_OUT_READS_BEFORE_MOVE = 2;

    /**
     * Seconds a scan reads one media server's changes before it reads the server. The read asks
     * for no page after this, and a part it stopped still joins the scan, which then concludes
     * nothing from the feed, because a scan of ten folders must not wait on a server that saved
     * thousands of items. Get Recent Changes from Managers and Servers reads the rest.
     */
    public const int RECENT_CHANGES_SCAN_READ_LIMIT_SECONDS = 30;

    /**
     * The seconds after a scan ends at which Get Recent Changes from Managers and Servers runs
     * again, when the scan left files waiting for a media server whose change feed it reads.
     * A server lists a new folder once its own scan of it ends, which Sonarr's trigger starts
     * at about the moment Tabularr's scan does, so the first run takes a folder the server
     * scanned within a minute and the second one it scanned within five. See
     * {@see \App\Tasks\System\ScanFeedFollowUpDuty}.
     *
     * @var list<int>
     */
    public const array SCAN_FEED_FOLLOW_UP_DELAYS_SECONDS = [60, 300];

    /**
     * Seconds after its time during which a run of {@see SCAN_FEED_FOLLOW_UP_DELAYS_SECONDS} may
     * still start. A run whose time passed while a scan or the task itself was at work is
     * skipped rather than started late, because that work read the change feeds itself.
     */
    public const int SCAN_FEED_FOLLOW_UP_WINDOW_SECONDS = 45;

    /**
     * Items a resumed read of a Jellyfin, Emby, or Plex server goes back before where the
     * last read stopped. An item the server deletes moves every later item one place earlier,
     * so a resumed read that started exactly where the last one stopped would miss one item
     * for each item deleted between the two runs.
     */
    public const int RECENT_CHANGES_RESUME_MARGIN = 100;

    /**
     * How many artist search results are checked for an exact name match. A search can
     * return many near misses before the artist itself.
     */
    public const int MEDIASERVER_ARTIST_SEARCH_LIMIT = 50;

    /**
     * Most unresolved or gone movie and series titles a plain pass locates before walking.
     * Each costs one search per overlapping library. Larger scopes keep the library walk.
     */
    public const int MEDIASERVER_MAX_LOCATED_TITLES = 25;

    /**
     * How many plain scans after the first a media server's first fill of a library stays open
     * while its pass reads no server library over that library's folders. The scan after that
     * closes the fill and warns on the Events page, so a wrong path mapping is told once and not
     * searched for at every scan. See {@see \App\MediaServer\Sync\MediaServerLibraryFills::close()}.
     */
    public const int MEDIASERVER_EMPTY_FILL_RETRIES = 3;

    /**
     * How many seconds a walk of a media server's listing waits before it asks once more for a
     * page that failed, such as one that timed out, or that came back with no items although
     * the listing counts items at its offset. A page that fails the second time too counts as
     * failed. See {@see \App\MediaServer\Sync\MediaServerSatelliteWriter::eachPage()}.
     */
    public const int MEDIASERVER_PAGE_RETRY_WAIT_SECONDS = 5;

    /**
     * The most bytes the answer of a page a media server walk grows for a run of items that share
     * one sort key may take, as the walk judges it from the page before. A page of episodes takes
     * about five times its bytes once read, and a Jellyfin stand-in whose 17,202 episodes shared
     * one sort name grew its page to 8,000 items, about 18 MB, and ran Finish Media Server Reads
     * out of its memory. See {@see \App\MediaServer\Sync\MediaServerSatelliteWriter::eachPage()}.
     */
    public const int MEDIASERVER_TIED_PAGE_MAX_BYTES = 8 * 1024 * 1024;

    /**
     * Estimated cost in microseconds of fetching one remote item by id, for a media server type
     * that declares no {@see \App\Connections\Registry\ConnectionScopeCosts}.
     * {@see \App\MediaServer\Support\MediaServerScopeDispatch} weighs it against a walk of the
     * items' libraries. The value is the slowest measured server, Jellyfin, so an uncalibrated
     * type leans toward the walk.
     */
    public const int MEDIASERVER_TARGETED_ITEM_COST_MICROSECONDS = self::JELLYFIN_TARGETED_ITEM_COST_MICROSECONDS;

    /**
     * Estimated cost in microseconds of walking one file of a media-server library, for a type
     * that declares no {@see \App\Connections\Registry\ConnectionScopeCosts}. The value is the
     * cheapest measured server, Plex, so the estimate never overstates a walk.
     */
    public const int MEDIASERVER_WALK_FILE_COST_MICROSECONDS = self::PLEX_WALK_FILE_COST_MICROSECONDS;

    /**
     * Cost in microseconds a scan's progress bar gives one walked file of a media-server library,
     * for a type that declares no {@see \App\Connections\Registry\ConnectionScopeCosts}. The
     * value is the slowest measured server, Jellyfin, so the bar never runs ahead of a walk.
     */
    public const int MEDIASERVER_SCAN_WALK_FILE_COST_MICROSECONDS = self::JELLYFIN_SCAN_WALK_FILE_COST_MICROSECONDS;

    /**
     * Cost in microseconds of fetching one Plex item by id in a scoped pass.
     *
     * Measured on a production server from 2026-10-13 to 2026-10-17, from each `scoped dispatch:
     * strategy=targeted` line to its `targeted done` line: 260.9 s over 1,492 items in 388
     * passes, a mean of 175 ms. The median pass cost 52 ms per item, and the daily means ran
     * from 84 to 281 ms. A busy server is slower, and the slowest single item took 6.7 s.
     */
    public const int PLEX_TARGETED_ITEM_COST_MICROSECONDS = 175_000;

    /**
     * Cost in microseconds of walking one file of a Plex library.
     *
     * The cheapest whole-library walk measured over the same days, so the estimate never
     * overstates a walk: 105,000 files of `plex_main` in 118.2 s on 2026-10-14, 1.13 ms per
     * file. Eight walks of 1.8 million files averaged 1.39 ms.
     */
    public const int PLEX_WALK_FILE_COST_MICROSECONDS = 1_100;

    /**
     * Cost in microseconds a scan's progress bar gives one walked file of a Plex library.
     * Production's plain scan of 2026-11-17 walked 90,000 files of three `plex_main` libraries in 174.5 s.
     */
    public const int PLEX_SCAN_WALK_FILE_COST_MICROSECONDS = 1_940;

    /**
     * Cost in microseconds of fetching one Emby item by id in a scoped pass.
     *
     * Measured as {@see PLEX_TARGETED_ITEM_COST_MICROSECONDS} is: 55.2 s over 253 items in 155
     * passes, a mean of 218 ms. The median pass cost 236 ms per item and the slowest 580 ms.
     */
    public const int EMBY_TARGETED_ITEM_COST_MICROSECONDS = 220_000;

    /**
     * Cost in microseconds of walking one file of an Emby library.
     *
     * The cheapest whole-library walk measured: 20,900 files in 28.2 s on 2026-10-14, 1.35 ms
     * per file. Twelve walks of 740,000 files averaged 2.89 ms.
     */
    public const int EMBY_WALK_FILE_COST_MICROSECONDS = 1_350;

    /**
     * Cost in microseconds a scan's progress bar gives one walked file of an Emby library.
     * Production's plain scan of 2026-11-17 walked 65,000 files of one `emby_main` library in 176.6 s.
     */
    public const int EMBY_SCAN_WALK_FILE_COST_MICROSECONDS = 2_710;

    /**
     * Cost in microseconds of fetching one Jellyfin item by id in a scoped pass.
     *
     * Measured as {@see PLEX_TARGETED_ITEM_COST_MICROSECONDS} is: 107.6 s over 282 items in
     * 156 passes, a mean of 382 ms. The median pass cost 233 ms per item and the slowest 2.2 s.
     */
    public const int JELLYFIN_TARGETED_ITEM_COST_MICROSECONDS = 380_000;

    /**
     * Cost in microseconds of walking one file of a Jellyfin library.
     *
     * The cheapest whole-library walk measured: 20,900 files in 79.0 s on 2026-10-14, 3.79 ms
     * per file. Thirteen walks of 830,000 files averaged 6.56 ms.
     */
    public const int JELLYFIN_WALK_FILE_COST_MICROSECONDS = 3_800;

    /**
     * Cost in microseconds a scan's progress bar gives one walked file of a Jellyfin library.
     * Production's plain scan of 2026-11-17 walked 65,000 files of one `jellyfin_main` library in 348.2 s.
     */
    public const int JELLYFIN_SCAN_WALK_FILE_COST_MICROSECONDS = 5_340;

    /**
     * Most remote items a scoped pass fetches by id, whatever a walk would cost. At the
     * slowest measured fetch, {@see JELLYFIN_TARGETED_ITEM_COST_MICROSECONDS}, 2,000 items take
     * 760 s, near the longest live walk measured, 654 s for 384,000 files in 16 Plex
     * libraries. 0 makes every scoped pass walk.
     */
    public const int MEDIASERVER_MAX_TARGETED_ITEMS = 2_000;

    /** Most name search candidates inspected for a movie or series folder. */
    public const int MEDIASERVER_TITLE_SEARCH_LIMIT = 50;

    /** Most show metadata requests one title's Plex locate step makes across its libraries. */
    public const int PLEX_LOCATE_SHOW_METADATA_LIMIT = 5;

    // Servarr.

    /** Connect, fetch and check timeouts in seconds for Servarr artwork. */
    public const int SERVARR_COVER_CONNECT_TIMEOUT_SECONDS = 3;
    public const int SERVARR_COVER_FETCH_TIMEOUT_SECONDS = 8;
    public const int SERVARR_COVER_PROBE_TIMEOUT_SECONDS = 5;

    /** Page size when reading the Tdarr staged-files list. */
    public const int TDARR_PAGE_SIZE = 200;

    /** Page size when reading Unmanic's pending list. A row holds a path and four short fields. */
    public const int UNMANIC_PAGE_SIZE = 500;

    /** Page size when reading FileFlows' waiting files. A waiting row is about 1.2 KB. */
    public const int FILEFLOWS_PAGE_SIZE = 250;

    // File-in-use checks.

    /**
     * How recently a file must have changed for the `check_file_use` option to treat it as
     * still being written. Anything writing a file updates its modified time, whoever and
     * wherever it is. A file that finished copying moments ago waits for the next run, which
     * is cheaper than processing a half-written file.
     */
    public const int FILE_USE_HOT_WINDOW_SECONDS = 120;

    /**
     * How long a task started by a folder webhook waits before it runs. The newest file in
     * the folder is still inside {@see FILE_USE_HOT_WINDOW_SECONDS}, so running at once
     * would skip it. The extra 15 seconds allow for clock differences.
     */
    public const int WEBHOOK_DIRECTORY_SETTLE_SECONDS = self::FILE_USE_HOT_WINDOW_SECONDS + 15;

    /**
     * The longest repeated folder webhooks may keep pushing back a waiting task. A burst of
     * downloads into one folder then runs once, after the last one settles.
     */
    public const int WEBHOOK_DIRECTORY_SETTLE_CAP_SECONDS = 4 * self::WEBHOOK_DIRECTORY_SETTLE_SECONDS;

    /** How many of its newest receipts a trigger keeps. Each new receipt prunes the oldest. */
    public const int TRIGGER_RECEIPTS_KEPT = 200;

    /** How many counted refusals of a trigger, with no accepted call between them, raise its health warning. */
    public const int TRIGGER_REFUSALS_WARN_AT = 3;

    /** How long after a counted refusal of a trigger the next one is counted, an hour. */
    public const int TRIGGER_REFUSAL_COUNT_INTERVAL_SECONDS = 3600;

    /**
     * The longest `cursor` a v1 list reads, in characters. A cursor is the sort values and the id
     * of a page's last row, so the longest a page answers holds one path and is far shorter. A
     * longer one was made by the caller, and it is refused before it is decoded.
     */
    public const int API_CURSOR_MAX_LENGTH = 16_384;

    /** How long a v1 write's answer to an `Idempotency-Key` is kept and replayed, a day. */
    public const int API_IDEMPOTENCY_KEPT_SECONDS = 86400;

    /**
     * How many `title.added` notifications one scan raises, in id order
     * ({@see \App\Tasks\System\ScanNotifier}). `scan.finished` counts the rest.
     */
    public const int NOTIFICATIONS_TITLES_PER_SCAN_LIMIT = 100;

    /** How often the background runner compares the health issues with the ones it last announced. */
    public const int NOTIFICATIONS_HEALTH_INTERVAL_SECONDS = 60;

    /**
     * How many raised notifications a process holds before a flush writes them
     * ({@see \App\Notifications\NotificationOutbox}). Past it a raise is dropped and counted.
     */
    public const int NOTIFICATIONS_OUTBOX_LIMIT = 1000;

    /**
     * How many changed files of a run the notification flusher holds before it reads their title
     * for the summary a chat or push target receives at the run's end
     * ({@see \App\Notifications\NotificationFlusher}). It keeps only the titles found, so a run
     * of any size holds at most this many file ids.
     */
    public const int NOTIFICATION_SUMMARY_TITLE_BATCH = 1000;

    /** How many deliveries may wait for one target. A flush drops and counts the rest. */
    public const int NOTIFICATIONS_PENDING_PER_TARGET_LIMIT = 1000;

    /** How many deliveries may wait across every target. A flush drops and counts the rest. */
    public const int NOTIFICATIONS_PENDING_TOTAL_LIMIT = 10000;

    /** The largest notification body a flush stores to send, 256 KB. A larger one is stored as failed. */
    public const int NOTIFICATIONS_BODY_LIMIT_BYTES = 262144;

    /** How long a webhook delivery may take to connect, in seconds. */
    public const int NOTIFICATIONS_WEBHOOK_CONNECT_TIMEOUT_SECONDS = 5;

    /** How long a webhook delivery may take in all, in seconds. Past it the attempt failed. */
    public const int NOTIFICATIONS_WEBHOOK_TIMEOUT_SECONDS = 15;

    /** How many webhook deliveries are in flight at once, each to a different target. */
    public const int NOTIFICATIONS_WEBHOOK_CONCURRENCY = 4;

    /**
     * How long one round of the sender may spend finding the posters its chat messages
     * attach, in seconds. A poster no source has given by then is left off. A chat target's
     * time limit includes it, so its claim holds while the posters are found.
     */
    public const int NOTIFICATIONS_POSTER_BUDGET_SECONDS = 20;

    /** How long a Script target's run may take when the target sets no limit, in seconds. */
    public const int NOTIFICATIONS_SCRIPT_TIMEOUT_SECONDS = 60;

    /** The longest time limit a Script target may set, ten minutes. Past its limit a run is ended. */
    public const int NOTIFICATIONS_SCRIPT_TIMEOUT_MAX_SECONDS = 600;

    /**
     * How long past its target's time limit a sender's claim on a delivery is held, in
     * seconds. A claim older than the limit and this margin is abandoned, and the next sender
     * claims the delivery again.
     */
    public const int NOTIFICATIONS_CLAIM_MARGIN_SECONDS = 60;

    /**
     * The wait before each retry of a delivery, in seconds. The first attempt runs at once, so
     * a delivery has one attempt more than this list has entries, and fails after the last.
     *
     * @var list<int>
     */
    public const array NOTIFICATIONS_RETRY_DELAYS_SECONDS = [60, 300, 1800, 7200, 21600];

    /** The longest `Retry-After` a delivery waits for, an hour. */
    public const int NOTIFICATIONS_RETRY_AFTER_CAP_SECONDS = 3600;

    /** How old a delivery may be at its next attempt, a day. An older one fails as expired. */
    public const int NOTIFICATIONS_EXPIRY_SECONDS = 86400;

    /** How long a finished delivery stays in the log, seven days. */
    public const int NOTIFICATIONS_KEPT_SECONDS = 604800;

    /** How many finished deliveries each target keeps in the log at most. */
    public const int NOTIFICATIONS_KEPT_PER_TARGET = 500;

    /** How soon a delivery must fall due for the sender to wait for it rather than exit, in seconds. */
    public const int NOTIFICATIONS_SENDER_IDLE_SECONDS = 10;

    /** How long one sender process runs before it exits and the dispatch duty starts the next, ten minutes. */
    public const int NOTIFICATIONS_SENDER_LIFETIME_SECONDS = 600;

    /** How often the background runner checks for a delivery whose retry fell due, in seconds. */
    public const int NOTIFICATIONS_DISPATCH_INTERVAL_SECONDS = 10;

    /** How often the background runner checks for finished deliveries old enough to prune, a day. */
    public const int NOTIFICATIONS_PRUNE_INTERVAL_SECONDS = 86400;

    /** How many of a target's newest finished deliveries must have failed to raise its health warning. */
    public const int NOTIFICATIONS_FAILING_STREAK = 3;

    /** How long a target's unsent delivery must have been failing to raise its health warning, an hour. */
    public const int NOTIFICATIONS_FAILING_AFTER_SECONDS = 3600;

    /**
     * How long a key whose first request never finished stays taken. A request that
     * crashed leaves its row unanswered, and the key is free again after this.
     */
    public const int API_IDEMPOTENCY_PENDING_SECONDS = 300;

    /**
     * How long the rescan for files a media manager reported missing waits after the latest
     * report. Sonarr reports a title's files one by one within a second, and a rescan that
     * starts before the last report loses to the scan still sending them.
     */
    public const int MEDIA_MANAGER_RELINK_SETTLE_SECONDS = 15;

    /**
     * How far a file's modified time may be ahead of the webhook that announced it and
     * still count as that same write ({@see \App\Library\FileUse\WriterHandoverRegistry}).
     * It allows for a NAS clock running slightly ahead.
     */
    public const int FILE_USE_HANDOVER_CLOCK_GRACE_SECONDS = 5;

    /**
     * Time limit for one check that a media file is complete
     * ({@see \App\Library\FileUse\MediaCompletenessInspector}). A healthy check takes
     * under a second, but a damaged file can make ffmpeg hang.
     */
    public const int FILE_USE_COMPLETENESS_TIMEOUT_SECONDS = 20;

    /**
     * How many completeness checks one task run may make. Each takes up to about half a
     * second. Past this, a recently changed file is judged by
     * {@see FILE_USE_HOT_WINDOW_SECONDS} alone.
     */
    public const int FILE_USE_COMPLETENESS_PROBES_PER_RUN = 50;

    /**
     * How soon a file-use check tries a remote service again after it failed to answer. It
     * is much shorter than any cache TTL, so a brief outage does not last a whole cache period.
     */
    public const int FILE_USE_REMOTE_RETRY_SECONDS = 10;

    /**
     * The longest wait between tries while a remote service stays down. The wait doubles
     * after each failure up to this, since each try holds up the task.
     */
    public const int FILE_USE_REMOTE_RETRY_MAX_SECONDS = 120;

    /**
     * How long an encoder's in-progress set is reused before it is read again. It is short
     * because the write-time recheck reads it, and the read is small.
     */
    public const int FILE_USE_ENCODER_IN_PROGRESS_TTL_SECONDS = 30;

    /**
     * How long the queue of an encoder other than Tdarr is reused before it is read again.
     * Tdarr's queue keeps `tdarr_cache_ttl`. A file queued since is still free to change,
     * because the encoder processes the changed file later.
     */
    public const int FILE_USE_ENCODER_QUEUED_TTL_SECONDS = 300;

    /**
     * How long a media server's list of playing files is reused before it is asked again.
     * One request per server per window costs little, and a stream started since is seen by
     * the next window.
     */
    public const int FILE_USE_PLAYBACK_TTL_SECONDS = 15;

    /**
     * How long the playback check waits to reach a media server. A server that does not
     * answer counts as playing nothing, so the check waits as briefly as the encoder reads do.
     */
    public const int FILE_USE_PLAYBACK_CONNECT_TIMEOUT_SECONDS = 3;

    /** How long the playback check waits for a media server's list of sessions. */
    public const int FILE_USE_PLAYBACK_FETCH_TIMEOUT_SECONDS = 8;

    /**
     * How many recent Servarr answers each cache keeps ({@see \App\Core\Cache\LruMemoryCache}).
     * A task asks about the same series several times while handling one title. An
     * unlimited cache ran a full refresh out of memory.
     */
    public const int SERVARR_ITEM_RESPONSE_CACHE_ENTRIES = 8;

    /**
     * How many titles a scan pass asks one Sonarr or Radarr about, and matches none of, before
     * it warns about the connection's path mappings. A watch scan of a few folders the service
     * does not hold yet is ordinary.
     */
    public const int SERVARR_NO_MATCH_WARNING_TITLES = 10;

    /** Bytes {@see \App\Core\Utils\JsonArrayStream} reads at a time from a large response. */
    public const int JSON_STREAM_CHUNK_BYTES = 262144;

    /**
     * How much of a large Servarr response {@see \App\Connections\Servarr\Clients\ServarrBulkClient}
     * keeps in memory before writing the rest to a temporary file. A Radarr movie list can
     * be over 160 MB.
     */
    public const int SERVARR_BULK_BODY_SPILL_BYTES = 2097152;

    /**
     * How long {@see \App\Connections\Servarr\Clients\ServarrCommandWaiter} waits for a Sonarr or Radarr
     * command to finish. A busy server queues a rescan behind its RSS sync and other
     * commands, so the budget is minutes rather than seconds.
     */
    public const int SERVARR_COMMAND_WAIT_SECONDS = 600;

    /**
     * The first gap between two status reads of a Sonarr or Radarr command. The gap doubles
     * after each read up to {@see SERVARR_COMMAND_MAX_POLL_SECONDS}, because a rescan of one
     * title finishes in about a second and one queued behind other commands takes minutes.
     */
    public const int SERVARR_COMMAND_FIRST_POLL_SECONDS = 1;

    /** The longest gap between two status reads of a Sonarr or Radarr command. */
    public const int SERVARR_COMMAND_MAX_POLL_SECONDS = 10;

    /**
     * How long {@see \App\Connections\Servarr\Updates\ServarrRefreshPassGuard} waits for a
     * scheduled RefreshSeries or RefreshMovie to finish before a title folder move. A pass over
     * a large library takes tens of minutes. A move that stops waiting rescans its titles after
     * the pass instead.
     */
    public const int SERVARR_REFRESH_PASS_WAIT_SECONDS = 3600;

    /**
     * How long {@see \App\Connections\Servarr\Updates\ServarrRefreshPassGuard} waits for a
     * scheduled refresh pass that began during a title folder move before it rescans the moved
     * titles. A rescan sent while the pass still runs loses to it, so this wait is the longer.
     */
    public const int SERVARR_REFRESH_PASS_REPAIR_WAIT_SECONDS = 14400;

    /**
     * How long an Edit Title Save waits for the refresh Sonarr queues after a series type or
     * metadata language change. The Save waits on a web request, and one refresh of a series
     * took about 0.4 s in the lab, so the budget is seconds.
     */
    public const int SERVARR_TITLE_EDIT_REFRESH_WAIT_SECONDS = 20;

    /**
     * Album ids per Lidarr request when fetching the albums that have files on disk.
     * Asking by artist instead returns their whole discography, which can be thousands of
     * albums.
     */
    public const int LIDARR_ALBUM_ID_BATCH_SIZE = 100;

    /**
     * The fewest matched albums for which one request for an artist's tracks beats one
     * request per album.
     */
    public const int LIDARR_TRACK_BULK_MIN_ALBUMS = 3;

    /**
     * The most tracks Lidarr may know for an artist before their tracks are fetched album
     * by album instead. The artist request returns every known track, not just the ones on
     * disk, which can be over 100,000.
     */
    public const int LIDARR_TRACK_BULK_MAX_KNOWN_TRACKS = 5000;

    /**
     * The most artist folder lookups a Scan & Update makes per Lidarr connection
     * ({@see \App\Connections\Servarr\Resolution\LidarrArtistResolver}). The next one carries on
     * where this one stopped. A plain scan has no cap, so one scan places the albums it found.
     */
    public const int MEDIAMANAGER_ARTIST_FOLDER_PROBE_MAX = 500;

    /**
     * How long, in days, a found artist folder is trusted, including a folder Lidarr does
     * not know. An artist added to Lidarr later is noticed after this. A Force Update
     * checks again at once.
     */
    public const int MEDIAMANAGER_ARTIST_FOLDER_TTL_DAYS = 14;

    /** Folder paths per database statement when reading the artist folder cache. */
    public const int MEDIAMANAGER_ARTIST_FOLDER_QUERY_CHUNK = 400;

    // Tasks engine.

    /**
     * The shortest time between two task progress updates, in seconds. It paces both the
     * CLI progress ({@see \App\Tasks\Cli\BatchProgressBridge}) and the task monitor
     * ({@see \App\Tasks\Execution\Support\TaskProgressReporter}). A status change, a
     * finish, or 100% is sent at once.
     */
    public const float TASK_PROGRESS_EMIT_INTERVAL_SECONDS = 0.35;

    /**
     * The longest time in milliseconds a task's progress write between its milestones waits for
     * the main database's write lock before it is left out, so a scan's per-file progress never
     * waits out the whole busy timeout while a media server step writes. The next progress write
     * carries the same row, and a milestone always waits.
     */
    public const int TASK_PROGRESS_WRITE_WAIT_MS = 100;

    /**
     * A file's start is written at once, inside the progress interval, when the file before
     * it was in flight at least this long, in seconds. It caps those writes at 20 a second,
     * and a file that spawns a decoder always clears it, so a long file after a short one
     * still reads Processing.
     */
    public const float TASK_FILE_IN_FLIGHT_MIN_SECONDS = 0.05;

    /**
     * The shortest time between two updates to the task list on the dashboard, in seconds.
     * It changes less often than a single task's monitor.
     */
    public const float TASK_PROGRESS_GLOBAL_PUBLISH_INTERVAL_SECONDS = 1.0;

    /**
     * {@see \App\Tasks\Batch\Progress\DeferredResolutionBuffer} writes the results of skipped
     * and unchanged files, and sends their live status messages, together once this many are
     * waiting, rather than one by one, because one write for each file cost a fast run about 40%.
     */
    public const int TASK_DEFERRED_FLUSH_MAX_ITEMS = 100;

    /**
     * The most file records a task loads up front for the folders it runs on, rather than
     * looking each file up on its own
     * ({@see \App\Library\Files\MediaFileScopeRepository::findLiveFilesByPathPrefix()}).
     * Each costs about 1 KB, so 100,000 is about 120 MB. Past this, files are looked up one
     * at a time.
     */
    public const int TASK_IDENTITY_PREFETCH_MAX_ROWS = 100_000;

    /**
     * Paths per chunk when {@see \App\Tasks\Batch\Progress\DiscoveredFilesRecorder} records
     * the files a task found. Doing a whole library at once took 568 MB. It stays above
     * {@see self::TASK_PATH_RESOLVE_RANGE_MIN_PATHS} so each chunk uses the faster lookup.
     */
    public const int TASK_DISCOVERY_SEED_CHUNK_PATHS = 5_000;

    /**
     * Library IDs the one discovery accelerator carries that a run which writes its list a few
     * thousand files at a time sends once its list is whole
     * ({@see \App\Tasks\Batch\Progress\DiscoveredFilesRecorder::announceListed()}). An open Task
     * Monitor reads the list once on it, whatever it carries, so it carries the first files alone.
     */
    public const int TASK_LISTED_ANNOUNCE_IDS = 500;

    /**
     * Paths per page of the files a run names by pages, such as the files a dry run found, which a
     * real run of it reads from the dry run's rows ({@see \App\Config\Cli\NamedFilePages}). A page
     * goes to the title tags as two bound values a path, well inside SQLite's limit.
     */
    public const int TASK_NAMED_FILE_PAGE_PATHS = 1_000;

    /**
     * The batches one read of a run's order gives back in {@see \App\Tasks\Batch\Processors\RunList},
     * a batch being a title folder, a season or title row, or a named folder, so a page of a run
     * that works a page of batches at a time is read in few reads.
     */
    public const int TASK_RUN_LIST_BATCHES_PER_READ = 500;

    /**
     * Listed files a Skip Processed run decides at a time
     * ({@see \App\Tasks\Batch\Processors\ProcessedFilesWindow}). The run reads the processed
     * memory of these files alone, so its memory does not grow with what the task processed
     * before, in this library or any other.
     */
    public const int TASK_SKIP_PROCESSED_CHUNK_FILES = 2_000;

    /**
     * Target paths the task monitor's side panel lists before the rest collapse into a
     * count.
     */
    public const int TASK_MONITOR_SCOPE_ENTRIES = 5;

    /**
     * Target paths a run's expanded path list shows at most, on the task dashboard and in the
     * task monitor's side panel. A run over a large selection names thousands, so the rest
     * are counted rather than listed.
     */
    public const int TASK_TARGET_PATHS_LISTED = 100;

    /**
     * Failed files the task monitor reads to group a run's failures by cause. Past this it
     * groups the first ones only.
     */
    public const int TASK_MONITOR_FAILURE_ROWS_READ = 5_000;

    /**
     * The most files a preset Edit Tracks run on folders may cover
     * ({@see \App\Tasks\TrackEdit\TrackEditLaunchPlanner::compile()}).
     *
     * The run is planned in the web server or background runner before the task starts,
     * and each file costs about 9 KB there. A task's `memory_limit_mb` does not apply at
     * that point. A whole TV folder could need about 600 MB.
     *
     * The Edit Tracks dialog opens as many files, {@see self::TRACK_EDITOR_DIALOG_MAX_FILES}, so
     * every file it opens can be edited in one run.
     */
    public const int TRACK_EDIT_LAUNCH_MAX_FILES = 2_000;

    /**
     * The most MKV, MP4, and M4V files the Edit Tracks dialog opens at once
     * ({@see \App\Web\Services\EditFileLimit::trackFiles()}). Other files in a selection do not
     * count, because the dialog shows no tracks for them.
     *
     * It is the number one run of Edit Tracks may cover, {@see self::TRACK_EDIT_LAUNCH_MAX_FILES},
     * because the dialog launches its edits as one run. The browser sets no lower limit, because
     * the dialog draws only the files on the screen and a few around them: on 2026-12-02 a
     * headless Chromium on the development PC had 2,000 files ready in 1.8 s with 64 MB more
     * memory, selected all 6,049 of their tracks in 69 ms, and took at most 54 ms for a frame
     * while it scrolled through them. The request grows with the files, 0.19 s and 25 MB at 250
     * files and 1.6 s and 59 MB at 2,000 in FrankenPHP worker mode, so a selection larger than
     * one run is refused rather than opened. The track checks of the dialog
     * ({@see \App\Web\Services\TrackEditor\TrackIssueRefreshService}) take the same number, so
     * every file the dialog opens is checked.
     */
    public const int TRACK_EDITOR_DIALOG_MAX_FILES = self::TRACK_EDIT_LAUNCH_MAX_FILES;

    /**
     * The fewest paths for which
     * {@see \App\Tasks\Jobs\TaskJobRepository::getMediaFileRowsByPaths()} reads their
     * shared folder once rather than looking each path up. 34,000 separate lookups took
     * 5.8 s.
     */
    public const int TASK_PATH_RESOLVE_RANGE_MIN_PATHS = 500;

    /**
     * Run PHP's cycle collector after every this many batches rather than after each one.
     * Each run walks all of memory, and running it per file cost 35% of a task's time.
     */
    public const int TASK_GC_EVERY_N_BATCHES = 25;

    /**
     * {@see \App\Tasks\Batch\Progress\DeferredResolutionBuffer} also writes the group that waits,
     * and sends its status messages, once its first file has waited this many seconds, so an open
     * monitor stays current and a worker that is killed outright loses at most this much work.
     */
    public const float TASK_DEFERRED_FLUSH_MAX_AGE_SECONDS = 1.0;

    /**
     * How often, in microseconds, a task checks again for a file another task has locked
     * ({@see \App\Tasks\Batch\Locking\FileMutationClaim}).
     */
    public const int TASK_FILE_CLAIM_POLL_INTERVAL_MICROS = 200000;

    /**
     * The most CLI output {@see \App\Tasks\Cli\BatchProgressBridge} keeps from a task, in
     * bytes.
     */
    public const int TASK_CLI_OUTPUT_CAPTURE_MAX_BYTES = 2097152;

    /** How much of the start of that output is kept when it is cut, in bytes. */
    public const int TASK_CLI_OUTPUT_CAPTURE_KEEP_BYTES = 524288;

    /**
     * How long Cancel waits, in microseconds, for a task worker it asked to stop with
     * {@see \App\Tasks\Execution\RunStopSignal} to write the results its run holds and end,
     * before it ends the worker with SIGTERM. A worker on a lab guest wrote a group of a hundred
     * files in about 2 ms, so this is a ceiling a worker under load still meets.
     */
    public const int TASK_TERMINATE_STOP_WRITE_GRACE_MICROS = 2000000;

    /** How often, in microseconds, Cancel looks whether a worker it asked to stop has ended. */
    public const int TASK_TERMINATE_STOP_WRITE_POLL_MICROS = 10000;

    /**
     * How long {@see \App\Tasks\Execution\TaskLifecycleService} waits after asking a task
     * to stop before it forces it, in microseconds.
     */
    public const int TASK_TERMINATE_SIGTERM_GRACE_MICROS = 200000;

    /** How long it waits after forcing it before checking it is gone, in microseconds. */
    public const int TASK_TERMINATE_SIGKILL_GRACE_MICROS = 100000;

    /**
     * How often, in seconds, the web server checks for jobs whose worker died without
     * reporting ({@see \App\Tasks\Jobs\TaskJobLifecycleRepository::reconcileOrphanedActiveJobs()}).
     * Such a job would otherwise show as starting forever.
     */
    public const int ORPHANED_JOB_RECONCILE_INTERVAL_SECONDS = 15;

    /**
     * How long, in seconds, a running job may go without a recorded worker before that
     * check treats it as dead. It gives a starting worker time to record itself, which on
     * Windows happens only once the worker is up.
     */
    public const int ORPHANED_JOB_NO_PID_GRACE_SECONDS = 300;

    /**
     * How many times that check queues a run again because the process that claimed it stopped
     * before it started a worker for it. A run whose launcher stops once more after that fails
     * with a sentence that says so.
     */
    public const int RUN_LAUNCH_RETRY_LIMIT = 1;

    /**
     * How long, in seconds, a run whose worker cannot be confirmed may go without writing to
     * its row before that check ends it. Such a worker's pid runs, but its start mark cannot
     * be read, so it may be another program, and the run must not wait on it for ever.
     */
    public const int UNCONFIRMED_WORKER_QUIET_SECONDS = 3600;

    /**
     * How often, in seconds, each process of a run marks that it is working, at most. Every
     * line it logs marks it, debug lines included while they are written nowhere, so the mark
     * costs one look at the clock per line and one file touch in this many seconds.
     */
    public const int RUN_WORKER_ACTIVITY_MARK_SECONDS = 5;

    /**
     * How often, in seconds, the background runner tells an open Task Dashboard whether each
     * running run's worker is still working, which the card's note reads.
     */
    public const int RUN_WORKER_PULSE_SECONDS = 15;

    /**
     * How long, in seconds, a run's worker may write nothing at all, neither a log line nor its
     * row, before its card says the run may be stuck. It is 15 minutes, because the longest
     * quiet stretch of a working run measured on the live server is the six minutes one vacuum
     * of Optimize Databases took on 2026-11-27, and one request to a service that answers
     * slowly waits at most the two minutes of {@see self::HTTP_TIMEOUT_SECONDS}, so a limit of
     * more than twice the vacuum calls no working run stuck.
     */
    public const int RUN_WORKER_SILENT_LIMIT_SECONDS = 900;

    // Web.

    /**
     * How long a cached image of a media manager or media server is used before its source is
     * asked whether it changed, 7 days. A metadata provider's image is named by its path and is
     * used for {@see self::METADATA_PROVIDER_KEEP_DAYS} less a browser's day.
     */
    public const int MEDIA_ARTWORK_ASK_AGAIN_SECONDS = 604_800;

    /**
     * The most titles of one Get Latest run whose images are asked about at the next look. A run
     * over more leaves them to their own time.
     */
    public const int MEDIA_ARTWORK_ASK_TITLES_MAX = 2_000;

    /** How long until an image whose source did not answer is asked about again, 1 hour. */
    public const int MEDIA_ARTWORK_UNANSWERED_RETRY_SECONDS = 3_600;

    /** How long such an image is kept after its source last gave or confirmed it, 180 days. */
    public const int MEDIA_ARTWORK_KEEP_SECONDS = 15_552_000;

    /** How long a browser uses an image without asking the app again, 1 day. */
    public const int MEDIA_ARTWORK_BROWSER_CACHE_SECONDS = 86_400;

    /**
     * The most bytes the artwork cache holds, 2 GiB, about 27,000 posters of 78 KB. The posters
     * nobody opened go first, except those of the newest titles, and then the images looked at
     * longest ago, and each is fetched again when a page shows it.
     */
    public const int MEDIA_ARTWORK_CACHE_MAX_BYTES = 2_147_483_648;

    /**
     * The room the artwork cache leaves on its disk, 5 GiB, or {@see self::MEDIA_ARTWORK_MIN_FREE_PART}
     * of a disk where that is less. It stores nothing that would make it larger past that.
     */
    public const int MEDIA_ARTWORK_MIN_FREE_BYTES = 5_368_709_120;
    public const float MEDIA_ARTWORK_MIN_FREE_PART = 0.1;

    /**
     * How many posters Save Posters saves before it reads the artwork cache's size again, because
     * the pages save images beside it. Reading the size of 27,000 images takes about a second.
     */
    public const int SAVE_POSTERS_ROOM_LOOK = 100;

    /**
     * How many of the newest titles of the library always get their posters saved, also when the
     * artwork cache is full, when older images are dropped for them. A trim of the cache keeps those
     * posters too while nobody opened them. They are the titles a person is most likely to open
     * next, and their posters take about 75 MB of the cache's 2 GiB.
     */
    public const int SAVE_POSTERS_ALWAYS_TITLES = 1000;

    /**
     * How many bytes must be left below the size a trim leaves for the room to count as free. It is
     * more than three times the 75 KB a poster takes, so the last poster saved there does not pass
     * that size, and the few bytes left over when older images made room for a new title's poster are
     * no room for another title's.
     */
    public const int SAVE_POSTERS_FREE_ROOM_BYTES = 262_144;

    /** How many titles Save Posters and its duty look up at once to find those whose poster is not saved. */
    public const int SAVE_POSTERS_LOOK_TITLES = 500;

    /** How many posters Save Posters saves between two looks for a library scan, about 5 seconds' worth. */
    public const int SAVE_POSTERS_SCAN_LOOK = 25;

    /** How many requests in a row a connection leaves unanswered before Save Posters asks it no more. */
    public const int SAVE_POSTERS_UNANSWERED_MAX = 5;

    /** Save Posters has no limit, because a first run over a large library takes hours and a page never waits for it. */
    public const int SYSTEM_SAVE_POSTERS_RUN_TIME_LIMIT_SECONDS = 0;

    /** One artwork cache write in this many checks the cache's size. */
    public const int MEDIA_ARTWORK_WRITES_PER_LIMIT_CHECK = 200;

    /**
     * The most bytes one answer of a media manager or a media server may bring for a picture, 32 MiB.
     * A larger one is abandoned, so a source cannot fill a worker's memory.
     */
    public const int MEDIA_ARTWORK_FETCH_MAX_BYTES = 33_554_432;

    /**
     * The most bytes Plex's description of one item may bring, 1 MiB, which the artwork reads its
     * picture's address from. Decoded it takes several times that.
     */
    public const int MEDIA_ARTWORK_ITEM_MAX_BYTES = 1_048_576;

    /**
     * How long ffmpeg may take to copy the cover embedded in an album's music file, which takes well
     * under a second from a local disk and a few seconds from a slow share. The artwork route waits
     * for it while it holds the lane every card's first image takes, so a share that answers the
     * stat before the read and then holds the read costs one request this long and no more.
     */
    public const int ALBUM_COVER_READ_TIMEOUT_SECONDS = 10;

    /**
     * The width of a poster a source with sizes is asked for, and the width a wider one is written
     * at.
     */
    public const int ARTWORK_POSTER_WIDTH_PX = 500;

    /** The width and height of a backdrop a source with sizes is asked for. */
    public const int ARTWORK_FANART_WIDTH_PX = 1280;
    public const int ARTWORK_FANART_HEIGHT_PX = 720;

    /**
     * How long "this title has no artwork" is remembered, 6 hours. Finding that out takes
     * about 25 requests, which would otherwise repeat on every page showing the title. It
     * is short so artwork added later still appears the same day.
     */
    public const int MEDIA_ARTWORK_MISS_CACHE_TTL_SECONDS = 21600;

    /**
     * How long a browser keeps the 404 of an artwork, cover, or cast photo address that names
     * no version, 1 minute. Such an address stays the same when the picture arrives, and nothing
     * Tabularr does can clear a browser's copy, so a longer time hides a poster that Get Latest
     * has just brought.
     * A minute still spares the request a page repeats every few seconds for a missing backdrop.
     */
    public const int MEDIA_ARTWORK_MISS_BROWSER_SECONDS = 60;

    /** How long a downloaded icon is used before it is fetched again, 30 days. */
    public const int ICON_PROXY_CACHE_TTL_SECONDS = 2592000;

    /** How long "the icon catalog has no icon by this name" is remembered, 6 hours. */
    public const int ICON_PROXY_MISS_CACHE_TTL_SECONDS = 21600;

    /** The most bytes one icon download may be, 256 KiB. Real icons are a few KB. */
    public const int ICON_PROXY_MAX_BYTES = 262144;

    /**
     * How long, in seconds, the icon download waits to connect to a catalog. It is short so
     * an install with no internet fails fast.
     */
    public const int ICON_PROXY_CONNECT_TIMEOUT_SECONDS = 2;

    /** How long, in seconds, the icon download waits for a catalog to finish answering. */
    public const int ICON_PROXY_TIMEOUT_SECONDS = 8;

    /**
     * How long, in seconds, a catalog that did not answer at all is left alone. One failure
     * then covers every icon on the page, rather than each waiting its own timeout. Icons
     * return on their own once the network does.
     */
    public const int ICON_PROXY_HOST_DOWN_TTL_SECONDS = 120;

    /**
     * How long, in seconds, a catalog that answered lets every request fetch from it at
     * once. Past this, one request connects first and the rest wait for its answer, so a
     * network that has gone away holds one PHP worker rather than all of them.
     */
    public const int ICON_PROXY_HOST_ANSWERING_TTL_SECONDS = 10;

    /**
     * How long, in milliseconds, an icon request waits for another request's first
     * connection to a catalog. A reachable catalog answers well inside it. Past it, the
     * request answers that the catalog is unreachable rather than hold its worker.
     */
    public const int ICON_PROXY_PROBE_WAIT_MILLISECONDS = 500;

    /** How often, in milliseconds, a waiting icon request looks for that answer. */
    public const int ICON_PROXY_PROBE_POLL_MILLISECONDS = 20;

    /**
     * How long an icon that could not be shown keeps its warning on the Health page,
     * 6 hours. It matches {@see ICON_PROXY_MISS_CACHE_TTL_SECONDS}.
     */
    public const int ICON_UNDELIVERED_TTL_SECONDS = 21600;

    /** The most results the icon picker's search asks a catalog for. */
    public const int ICON_PROXY_SEARCH_LIMIT = 256;

    /** How long the list of online presets is kept before the website is asked again, 1 day. */
    public const int ONLINE_PRESETS_LIST_TTL_SECONDS = 86400;

    /** How long a kept list of online presets is shown while the website cannot be asked, 30 days. */
    public const int ONLINE_PRESETS_LIST_KEPT_SECONDS = 2_592_000;

    /** The most bytes the list of online presets may be, 8 MiB. The website's longest is shorter. */
    public const int ONLINE_PRESETS_LIST_MAX_BYTES = 8388608;

    /**
     * The most bytes of the list of online presets that are read in all its parts, 64 MiB, which is eight parts at the
     * most each may be. A worker of 256 MB reads and keeps that much, and twenty parts of 8 MiB would run it out.
     */
    public const int ONLINE_PRESETS_LIST_ALL_MAX_BYTES = 67_108_864;

    /** The most bytes one online preset may be, 1 MiB. The website takes 64 KB of a person. */
    public const int ONLINE_PRESETS_PRESET_MAX_BYTES = 1048576;

    /** The most presets of the website's list that are read. */
    public const int ONLINE_PRESETS_MOST = 5000;

    /** The most lists and objects an answer of the website may hold, above what its longest list has. Each takes far more memory than text. */
    public const int ONLINE_PRESETS_MOST_PARTS = 50_000;

    /**
     * How long, in seconds, Online Presets asks the website nothing after a read of its list failed in a way that
     * can pass. One open of a list that keeps changing asks for up to 60 parts, and the website answers 120 requests
     * a minute from one internet address, so a wait keeps a few opens or Try Again from using up the household's.
     */
    public const int ONLINE_PRESETS_RETRY_SECONDS = 60;

    /** How long, in milliseconds, a request for online presets waits for another to be done with the website. */
    public const int ONLINE_PRESETS_TURN_WAIT_MILLISECONDS = 1000;

    /** How often, in milliseconds, a waiting request looks whether the other is done. */
    public const int ONLINE_PRESETS_TURN_POLL_MILLISECONDS = 50;

    /** How long, in seconds, Online Presets waits to connect to the website. */
    public const int ONLINE_PRESETS_CONNECT_TIMEOUT_SECONDS = 4;

    /** How long, in seconds, Online Presets waits for the whole of one answer. */
    public const int ONLINE_PRESETS_TIMEOUT_SECONDS = 12;

    /** How long, in seconds, the website has to hear that a preset was saved, which nobody waits for. */
    public const int ONLINE_PRESETS_SAVED_TIMEOUT_SECONDS = 5;

    /** How long an icon search result is reused before the catalog is asked again, 1 day. */
    public const int ICON_PROXY_SEARCH_CACHE_TTL_SECONDS = 86400;

    /**
     * The groups checked by default in Export Settings on Settings, Backups, and the groups an
     * export uses when none are named. The group names are the `GROUP_*` constants of
     * {@see \App\Backup\SettingsBundle\SettingsBundleService}.
     *
     * `tags` is left out because its import only adds and never updates. It can be
     * exported from the Title Tags settings page.
     *
     * @var list<string>
     */
    public const array SETTINGS_BUNDLE_DEFAULT_GROUPS = ['settings', 'paths', 'task_presets', 'schedules', 'triggers', 'notifications', 'ui_presets'];

    /**
     * Task Dashboard page size: the smallest and largest allowed, and the sizes the page offers.
     * The default is `task_dashboard.page_size`'s.
     */
    public const int TASK_DASHBOARD_PAGE_SIZE_MIN = 10;
    public const int TASK_DASHBOARD_PAGE_SIZE_MAX = 500;

    /** @var list<int> */
    public const array TASK_DASHBOARD_PAGE_SIZES = [10, 25, 50, 100, 250, 500];

    /** The files per page in a task monitor until the viewer picks another size, and the largest allowed. */
    public const int TASK_MONITOR_FILES_PAGE_SIZE = 25;
    public const int TASK_MONITOR_FILES_MAX_PAGE_SIZE = 500;

    /** @var list<int> */
    public const array TASK_MONITOR_FILES_PAGE_SIZES = [25, 50, 100, 250, 500];

    /** Staged Files page size: the default, and the sizes the page offers. */
    public const int STAGED_FILES_PAGE_SIZE_DEFAULT = 25;
    public const array STAGED_FILES_PAGE_SIZES = [10, 25, 50, 100, 250, 500];

    /**
     * The shortest time library statistics may be cached, in seconds. Anything shorter
     * would recalculate the whole library on almost every request.
     */
    public const int LIBRARY_STATS_MIN_TTL_SECONDS = 60;

    /**
     * The shortest time between two automatic library statistics runs, in seconds. It stops
     * the panel from starting run after run if the statistics stay out of date. It must stay
     * below {@see self::LIBRARY_STATS_MIN_TTL_SECONDS}. Recalculate is never held back.
     */
    public const int LIBRARY_STATS_AUTO_RELAUNCH_COOLDOWN_SECONDS = 30;

    /**
     * How long after startup a missed schedule's make-up run waits, in seconds.
     *
     * The built-in schedules run overnight, so starting the app in the morning would
     * otherwise run all of them at once, just as someone opens the app. The wait restarts
     * with every restart ({@see \App\Scheduling\SchedulingDuty}). A schedule that comes due
     * after startup is not held.
     */
    public const int SCHEDULE_MISSED_CATCHUP_DELAY_SECONDS = 3600;

    /**
     * How long a task that Tabularr queues by itself as it starts waits before it runs, in seconds.
     *
     * The person who started Tabularr, or who waited on the update page, opens its pages next, so
     * work that reads the whole disk, as compressing a backup of several gigabytes does, waits
     * until the pages have loaded and the person has looked around, the way Windows starts its
     * secondary programs a while after sign-in. Five minutes is long enough for that and short
     * enough that the work is done the same hour. The wait is kept on the run's row, so a restart
     * keeps it, and a person who starts the task from Run Task is never held by it.
     */
    public const int TASK_AFTER_STARTUP_DELAY_SECONDS = 300;

    /**
     * The same wait in whole minutes, the number Settings → Tasks prints. A view echoes it as a
     * constant, so the settings search and the website's names file read the number too.
     */
    public const int SCHEDULE_MISSED_CATCHUP_DELAY_MINUTES = self::SCHEDULE_MISSED_CATCHUP_DELAY_SECONDS / 60;

    /**
     * Skip a missed schedule's make-up run when its next regular run is this close, in
     * seconds, so the same work does not run twice in a row.
     */
    public const int SCHEDULE_MISSED_CATCHUP_DEDUP_WINDOW_SECONDS = 3600;

    /**
     * How long before a background runner starts a due time may lie and still fire at once,
     * in seconds. It covers the gaps the app makes itself, which are a recycle, a crashed
     * runner relaunched once its lease is stale, a restart, an upgrade and a reboot, each of
     * a few minutes at most. An older due time was missed while the app was down, and its
     * make-up run waits {@see self::SCHEDULE_MISSED_CATCHUP_DELAY_SECONDS}.
     */
    public const int SCHEDULE_MISSED_GRACE_SECONDS = 900;

    /**
     * How far past one interval from now a due time may lie before the scheduler takes it
     * for a clock that was set back and moves it, in seconds. A daylight saving change moves
     * a time of day by an hour at most.
     */
    public const int SCHEDULE_CLOCK_SET_BACK_SLACK_SECONDS = 2 * 3600;

    /**
     * The longest a delayed launch waits before its job may start, in seconds. A job whose wait
     * lies farther ahead was delayed while the clock ran ahead, and the queue starts it.
     */
    public const int TASK_LAUNCH_DELAY_LIMIT_SECONDS = 86_400;

    /**
     * How many waiting runs one read of the queue takes when a drain looks for a run that can
     * start. A drain reads page after page to the end of the queue, so this bounds the memory
     * of one read and never how far the drain looks.
     */
    public const int QUEUE_DRAIN_PAGE_SIZE = 200;

    /**
     * How long a run has been at work, in seconds, when the runs that wait for it give up their
     * turn. Until then no later run starts on the files of a waiting run, so it is not passed by
     * one import after another. After it, waiting longer would hold every later run back for as long
     * as a conversion takes, which can be hours. A conversion itself never goes ahead of a waiting
     * run on its files.
     */
    public const int QUEUE_TURN_YIELD_SECONDS = 600;

    /**
     * How long the library panel waits, in seconds, before starting an automatic library
     * statistics run. The run is heavy, and starting it on the first page view would slow
     * that page. Recalculate is never held back.
     */
    public const int LIBRARY_STATS_AUTO_LAUNCH_DELAY_SECONDS = 60;

    /**
     * How often an out-of-date library panel refreshes itself while it waits, in seconds.
     *
     * It must stay above {@see self::LIBRARY_STATS_AUTO_LAUNCH_DELAY_SECONDS}. Each refresh
     * restarts the launch delay, so a shorter one would keep the run from ever starting.
     * `LibraryStatsPanelStaleComputeTest` checks this. A finished run normally updates the
     * panel through a live update, and this is the fallback without one.
     */
    public const int LIBRARY_STATS_STALE_POLL_SECONDS = 75;

    /**
     * The most rows a statistics breakdown shows when the user opens it. The panel itself
     * shows up to 100.
     */
    public const int LIBRARY_STATS_BREAKDOWN_MAX_ROWS = 10000;

    /**
     * The most title suggestions the top search box shows. The list scrolls. Raising this
     * also raises what each search costs.
     */
    public const int MEDIA_TABLE_SUGGESTION_LIMIT = 50;

    /**
     * The most different words a search at the top and in the table holds. A word typed twice
     * counts once, and the words past these are left out, so a long paste costs what this many cost.
     */
    public const int SEARCH_QUERY_WORDS = 16;

    /** The most hits the Tracks Preset Builder's sample file search lists. */
    public const int TRACK_PRESET_SAMPLE_SEARCH_LIMIT = 8;

    /**
     * How long the top search may read filenames, in seconds, before it shows what it has and
     * points at the table. A request holds one PHP worker for this long at most, plus one slice.
     */
    public const float GENERAL_SEARCH_FILE_SECONDS = 0.3;

    /**
     * How long the top search's part of files may take with the rows of the files it found, in
     * seconds. What is not read by then counts as not searched.
     */
    public const float GENERAL_SEARCH_FILE_ROWS_SECONDS = 0.6;

    /**
     * The most filenames the top search reads between two looks at the clock. Such a slice takes
     * about 5 ms from memory and 85 ms from a slow disk.
     */
    public const int GENERAL_SEARCH_FILE_SLICE_ROWS = 20000;

    /**
     * The filenames the top search's first slice reads. A slice grows fourfold after a fast one,
     * up to {@see self::GENERAL_SEARCH_FILE_SLICE_ROWS}, and shrinks fourfold after a slow one, so
     * on a disk a scan keeps busy the search ends about one short slice past its time limit.
     */
    public const int GENERAL_SEARCH_FILE_FIRST_SLICE_ROWS = 2000;

    /** The fewest filenames a slice of the top search reads. */
    public const int GENERAL_SEARCH_FILE_FEWEST_SLICE_ROWS = 500;

    /** A slice of filenames that takes longer than this, in seconds, is followed by a shorter one. */
    public const float GENERAL_SEARCH_FILE_SLOW_SLICE_SECONDS = 0.05;

    /**
     * How long the top search's list may read what it can do without, in seconds: episodes,
     * people, posters, and whether a title has files. Titles that match are always read.
     */
    public const float GENERAL_SEARCH_LIST_SECONDS = 0.6;

    /** How long the top search may look for close matches of a misspelled query, in seconds. */
    public const float GENERAL_SEARCH_CLOSE_SECONDS = 0.3;

    /**
     * How many names that start with the query the top search ranks, for titles and for one
     * other kind. A name index holds about 100 names in a page.
     */
    public const int GENERAL_SEARCH_TITLE_NAMES = 2000;

    public const int GENERAL_SEARCH_OTHER_NAMES = 1000;

    /** How many names that hold a word of the query elsewhere the top search reads by id. */
    public const int GENERAL_SEARCH_HELD_NAMES = 300;

    /** How many words of one query the top search asks the full-text index for. */
    public const int GENERAL_SEARCH_INDEX_WORDS = 4;

    /** How many rows the top search's list holds once {@see self::GENERAL_SEARCH_LIST_SECONDS} has passed. */
    public const int GENERAL_SEARCH_SLOW_PAGE_ROWS = 25;

    /** How many rows one statement of the top search reads, a page or more each. */
    public const int GENERAL_SEARCH_ROW_SLICE = 16;

    /** The same once a slice came from memory. */
    public const int GENERAL_SEARCH_FAST_SLICE = 100;

    /** The slice for an episode, a track, or a file, whose row joins three others. */
    public const int GENERAL_SEARCH_ENTRY_SLICE = 4;

    /** A slice that takes longer than this comes from a slow disk rather than from memory. */
    public const float GENERAL_SEARCH_SLOW_SLICE_SECONDS = 0.02;

    /** How many names under one beginning are compared with a misspelled query. */
    public const int GENERAL_SEARCH_CLOSE_NAMES = 3000;

    /** The most names per word that are read by id for a close match. */
    public const int GENERAL_SEARCH_CLOSE_MATCH_CANDIDATE_LIMIT = 500;

    /**
     * The default icon for each file extension.
     *
     * Spec formats:
     *   fa-<icon>           FontAwesome solid, default color
     *   fa-<icon>-#<hex>    FontAwesome solid with an explicit color
     *   md-<icon>-#<hex>    Material Design Icons via Iconify SVG CDN
     *   si-<name>-#<hex>    Simple Icons via Iconify SVG CDN
     *   so-<name>-#<hex>    Solar icons via Iconify SVG CDN
     *   ti-<name>-#<hex>    Tabler icons via Iconify SVG CDN
     *   ph-<name>-#<hex>    Phosphor icons via Iconify SVG CDN
     *   sh-<name>           selfh.st/icons PNG
     *   utf:<glyph>         bare UTF text glyph
     */
    public const array FILE_ICON_DEFAULT_MAP = [
        // Video (teal-blue family).
        'mkv' => 'fa-file-video-#00ae9e',   // teal, dominant container
        'mp4' => 'fa-file-video-#1e88b5',   // blue-teal, ubiquitous web
        'm4v' => 'fa-file-video-#009a8e',   // deeper teal, Apple MP4 variant
        'mov' => 'fa-file-video-#0ba0b0',   // teal-cyan, Apple QuickTime
        'avi' => 'fa-file-video-#589098',   // muted teal-gray, legacy
        'webm' => 'fa-file-video-#00a898',   // mid teal, open/web
        'wmv' => 'fa-file-video-#3e80a8',   // medium blue, Windows Media
        'wmx' => 'fa-file-video-#2e7098',   // darker blue, WMV playlist
        'asf' => 'fa-file-video-#4e7c98',   // slate-blue, Advanced Streaming
        'flv' => 'fa-file-video-#5e8e90',   // dusty teal, legacy Flash
        'f4v' => 'fa-file-video-#4e7e88',   // darker dusty teal, Flash MP4
        'ts' => 'fa-file-video-#0a9498',   // medium teal, MPEG transport stream
        'mts' => 'fa-file-video-#0a8490',   // deeper teal, AVCHD
        'm2ts' => 'fa-file-video-#0a8c98',   // teal, Blu-ray transport stream
        'vob' => 'fa-file-video-#3e7888',   // dark muted teal, DVD video object
        'mpg' => 'fa-file-video-#3e9098',   // teal-blue, MPEG-1/2
        'mpeg' => 'fa-file-video-#3e9098',   // same as mpg
        'm2v' => 'fa-file-video-#1e7a88',   // deep teal-blue, MPEG-2 video only
        'divx' => 'fa-file-video-#589098',   // gray-teal, DivX legacy
        'xvid' => 'fa-file-video-#4a8088',   // muted gray-teal, Xvid legacy
        'rm' => 'fa-file-video-#4a8890',   // dusty teal, RealMedia
        'rmvb' => 'fa-file-video-#3e7888',   // darker dusty teal, RealMedia VBR
        '3gp' => 'fa-file-video-#209890',   // teal-blue, mobile video
        '3g2' => 'fa-file-video-#108a90',   // darker teal-blue, mobile video v2
        'ogv' => 'fa-file-video-#00a4a8',   // vivid teal, Ogg video
        'dv' => 'fa-file-video-#3e7280',   // dark muted, Digital Video tape

        // Subtitles (gold-yellow family).
        'srt' => 'fa-closed-captioning-#c8b040',  // warm gold-yellow, most common
        'ass' => 'fa-closed-captioning-#b89c30',  // amber-gold
        'ssa' => 'fa-closed-captioning-#a88c28',  // deeper warm gold
        'vtt' => 'fa-closed-captioning-#dcc850',  // pale gold-yellow, web format
        'sub' => 'fa-closed-captioning-#d4a830',  // orange-gold, MicroDVD / VOBsub
        'idx' => 'fa-closed-captioning-#c49820',  // darker orange-gold, VOBsub index
        'sup' => 'fa-closed-captioning-#e0b840',  // bright gold, PGS / Blu-ray
        'pgs' => 'fa-closed-captioning-#e0b840',  // same as sup
        'smi' => 'fa-closed-captioning-#b8a038',  // warm khaki-gold, SAMI format
        'sbv' => 'fa-closed-captioning-#d0bc48',  // light gold, YouTube SBV
        'dfxp' => 'fa-closed-captioning-#c0a838',  // amber, TTML/DFXP
        'ttml' => 'fa-closed-captioning-#c0a838',  // same as dfxp
        'lrc' => 'fa-closed-captioning-#a89030',  // warm amber-brown, lyrics sync

        // Images (warm coral / terracotta family).
        'jpg' => 'fa-image-#d4785a',   // terracotta coral, most common photo
        'jpeg' => 'fa-image-#d4785a',   // same as jpg
        'png' => 'fa-image-#c07050',   // rusty orange, transparency/graphics
        'webp' => 'fa-image-#b86040',   // deeper terra, modern web
        'gif' => 'fa-image-#e08870',   // light salmon, animated
        'tiff' => 'fa-image-#c86848',   // brick-red, high quality / print
        'tif' => 'fa-image-#c86848',   // same as tiff
        'bmp' => 'fa-image-#b85840',   // dark terra, legacy bitmap
        'avif' => 'fa-image-#d06850',   // coral-orange, modern AV1 image
        'heic' => 'fa-image-#c87860',   // warm peach, Apple HEIC
        'heif' => 'fa-image-#c87860',   // same as heic
        'jxl' => 'fa-image-#d88060',   // light coral, JPEG XL

        // Audio (green family).
        'mp3' => 'fa-file-audio-#5aab6e',   // medium green
        'mp2' => 'fa-file-audio-#4f9e63',   // a shade darker, MPEG Layer II
        'flac' => 'fa-file-audio-#3d9955',   // deeper green, lossless
        'aac' => 'fa-file-audio-#74bc84',   // lighter green
        'ogg' => 'fa-file-audio-#6ab070',   // similar to mp3, open
        'opus' => 'fa-file-audio-#50a868',   // vivid green, modern low-bitrate
        'wav' => 'fa-file-audio-#80c090',   // pale green, uncompressed PCM
        'aiff' => 'fa-file-audio-#78b888',   // light green, Apple lossless PCM
        'aif' => 'fa-file-audio-#78b888',   // same as aiff
        'alac' => 'fa-file-audio-#48a060',   // deep green, Apple Lossless
        'm4a' => 'fa-file-audio-#68b878',   // medium-light, AAC in MP4
        'wma' => 'fa-file-audio-#509860',   // moss-green, Windows Media Audio
        'mka' => 'fa-file-audio-#40a058',   // forest-green, Matroska audio
        'oga' => 'fa-file-audio-#60a870',   // olive-green, Ogg audio
        'ra' => 'fa-file-audio-#60a070',   // sage-green, RealAudio
        'dts' => 'fa-file-audio-#409870',   // darker green, DTS audio
        'ac3' => 'fa-file-audio-#509060',   // forest green, Dolby Digital
        'eac3' => 'fa-file-audio-#409058',   // deep forest, Dolby Digital Plus
        'truehd' => 'fa-file-audio-#308850',  // darkest green, Dolby TrueHD lossless
        'wv' => 'fa-file-audio-#38a05a',   // deep green, WavPack lossless
        'ape' => 'fa-file-audio-#2f9050',   // darker green, Monkey's Audio lossless
        'mpc' => 'fa-file-audio-#58a46a',   // medium green, Musepack
        'spx' => 'fa-file-audio-#62ac72',   // light green, Speex speech
        'tak' => 'fa-file-audio-#349858',   // deep green, TAK lossless
        'ofr' => 'fa-file-audio-#2c8c4e',   // darkest lossless green, OptimFROG
        'm4b' => 'fa-file-audio-#70b480',   // medium-light, audiobook in MP4
        'aifc' => 'fa-file-audio-#78b888',   // same as aiff, AIFF-C
        'dsf' => 'fa-file-audio-#449c5c',   // deep green, DSD audio

        // Text / info (slate family).
        'nfo' => 'fa-file-lines-#7eb8d4',   // info slate-blue
        'txt' => 'fa-file-lines-#8ca8b5',   // muted slate
        'log' => 'fa-file-lines-#6d8a96',   // darker slate
        'sfv' => 'fa-file-lines-#7898b0',   // steel-blue, checksum verification
        'md5' => 'fa-file-lines-#6888a0',   // deeper steel, MD5 checksum
        'sha1' => 'fa-file-lines-#5878a0',   // deep steel-blue, SHA1 checksum
        'sha256' => 'fa-file-lines-#4868a0',  // dark steel-blue, SHA256 checksum

        // Torrents / download metadata (warm gray family).
        'torrent' => 'fa-magnet-#c08040',    // warm amber, BitTorrent
        'nzb' => 'fa-file-arrow-down-#a87838',  // dark amber, Usenet NZB

        // Disc / archive images (red-orange family).
        'iso' => 'fa-compact-disc-#d05030',  // vivid red-orange, disc image
        'img' => 'fa-compact-disc-#b84028',  // deeper red, raw disc image
        'bdmv' => 'fa-compact-disc-#4060c0',  // bright blue, Blu-ray disc meta

        // Playlists (warm amber family).
        'm3u' => 'fa-list-ul-#e09820',   // warm amber, M3U playlist
        'm3u8' => 'fa-list-ul-#f0b030',   // bright amber, UTF-8 M3U
        'pls' => 'fa-list-ul-#d08818',   // darker amber, PLS playlist
        'xspf' => 'fa-list-ul-#c07810',   // deep amber, XSPF playlist
        'cue' => 'fa-list-ul-#b89840',   // amber-gold, cue sheet
    ];

    /**
     * The web directory holding the empty-state and error illustrations named in
     * {@see ILLUSTRATION_POOLS}.
     */
    public const string ILLUSTRATION_DIR = '/assets/img/robot/';

    /**
     * The illustrations for each empty or error state, as SVG filenames in
     * {@see ILLUSTRATION_DIR}. One is picked at random each time.
     *
     * Move filenames between the lists to change which appear where.
     * `tests/Unit/Config/IllustrationPoolsTest.php` checks that every listed file exists.
     *
     * The pool names are shared with JavaScript through
     * `window.mediaUiBootstrap.illustrations` in layout.php. Rename one on both sides.
     *
     * @var array<string, list<string>>
     */
    public const array ILLUSTRATION_POOLS = [
        // Confirm modal, warning variant.
        'confirm_warning' => [
            'warning-box.svg', 'warning-computer.svg', 'warning-cone.svg', 'warning-desk-alarm.svg',
            'warning-document.svg', 'warning-flag.svg', 'warning-folder-clipboard.svg', 'warning-folders.svg',
            'warning-hazard.svg', 'warning-notebook.svg', 'warning-sign-filetypes.svg', 'warning-speech.svg',
            'warning-tape.svg',
        ],
        // Confirm modal, danger variant.
        'confirm_error' => [
            'error-alarm-hat.svg', 'error-barricade.svg', 'error-cloud-lightning.svg', 'error-cone.svg',
            'error-document-torn.svg', 'error-folder-question.svg', 'error-message-window.svg', 'error-monitor.svg',
            'error-speech-exclamation.svg', 'error-stop-sign.svg', 'error-tablet.svg', 'log-error.svg',
        ],
        // Media Table overlay, "no files match your filters" branch.
        'media_files_not_found' => [
            'search-folder-binoculars.svg', 'search-folder-fishing.svg',
            'search-folder-magnifier.svg', 'search-folder-map.svg', 'search-folder-question.svg',
            'search-folder-speech-magnifier.svg', 'search-folder-paper.svg', 'search-folder-sitting.svg',
            'search-folder-cabinet.svg', 'search-folder-filetypes.svg', 'search-folder-multi.svg',
        ],
        // Media Table overlay, "scan not started" branch.
        'media_files_not_scanned' => [
            'search-drive-scan.svg',
        ],
        // Media Table overlay, "no libraries yet" branch, a fresh install's welcome. The
        // magnifier robot belongs to this screen alone.
        'media_no_libraries' => [
            'search-drive-magnifier.svg',
        ],
        // The setup's Summary and First Scan, which show the hard-drive robot and no other.
        'setup_summary' => [
            'search-drive-scan.svg',
        ],
        // Task monitor modal, no-files empty state.
        'task_files_not_found' => [
            'task-binoculars.svg', 'task-clipboard.svg', 'task-container.svg', 'task-controller.svg',
            'task-data-import.svg', 'task-dolly.svg', 'task-drawers.svg', 'task-folder-chart.svg',
            'task-magnifier-no-results.svg', 'task-map-no-files.svg', 'task-no-results.svg', 'task-run.svg',
        ],
        // Unused:
        // search-folder-broom.svg, trash-question.svg
    ];

    // Track title format.

    /**
     * How a mediainfo format name reads in the `{codec}` token of an Edit Tracks track
     * title ({@see \App\Tasks\TrackEdit\TitleFormat\TrackTitleTokens}), so `UTF-8` reads as
     * `SRT`. Matching ignores case, and a format not listed is used as it is. Add a row for
     * any other name that reads badly.
     *
     * @var array<string, string>
     */
    public const array TRACK_CODEC_DISPLAY = [
        'UTF-8' => 'SRT',
        'SubRip' => 'SRT',
        'DVB Subtitle' => 'DVB',
        'MLP FBA' => 'TrueHD',
        'DTS LBR' => 'DTS Express',
        'V_MJPEG' => 'MJPEG',
        'V_QUICKTIME' => 'QuickTime',
        'S_TEXT/WEBVTT' => 'WebVTT',
    ];

    /**
     * `{codec}` names that depend on the format's profile. A profile not listed falls back
     * to {@see TRACK_CODEC_DISPLAY}.
     *
     * @var array<string, array<string, string>>
     */
    public const array TRACK_CODEC_PROFILE_DISPLAY = [
        'MPEG Audio' => [
            'Layer 3' => 'MP3',
            'Layer 2' => 'MP2',
            'Layer 1' => 'MP1',
        ],
    ];

    /**
     * How a mediainfo commercial format name reads in the `{codec_full}` token. A track
     * with no commercial name uses `{codec}`. Matching ignores case.
     *
     * @var array<string, string>
     */
    public const array TRACK_CODEC_COMMERCIAL_DISPLAY = [
        'Dolby Digital' => 'DD',
        'Dolby Digital Plus' => 'DD+',
        'Dolby Digital Plus with Dolby Atmos' => 'DD+ Atmos',
        'Dolby TrueHD' => 'TrueHD',
        'Dolby TrueHD with Dolby Atmos' => 'TrueHD Atmos',
        'DTS-HD Master Audio' => 'DTS-HD MA',
        'DTS-HD High Resolution Audio' => 'DTS-HD HR',
        'DTS-HD MA + DTS:X' => 'DTS:X',
        'DTS-ES Discrete' => 'DTS-ES',
    ];

    /**
     * The word each track flag adds to the `{properties}` token, in the order they appear.
     * The `enabled` and `default` flags never appear.
     *
     * @var array<string, string>
     */
    public const array TRACK_TITLE_PROPERTY_WORDS = [
        'forced' => 'Forced',
        'hearing_impaired' => 'SDH',
        'visual_impaired' => 'AD',
        'commentary' => 'Commentary',
        'original' => 'Original',
    ];

    /**
     * The built-in track title formats in the Edit Tracks Format list, written with the
     * tokens in {@see \App\Tasks\TrackEdit\TitleFormat\TrackTitleTokens}.
     *
     * @var list<array{name: string, template: string}>
     */
    public const array TRACK_TITLE_PREMADE_FORMATS = [
        ['name' => 'Language', 'template' => '{language_name}'],
        ['name' => 'Language + properties', 'template' => '{language_name} {properties}'],
        ['name' => 'Language with parenthesized properties', 'template' => '{language_name} ({properties})'],
        ['name' => 'Language with bracketed properties', 'template' => '{language_name} [{properties}]'],
        ['name' => 'Hyphenated language and properties', 'template' => '{language_name} - {properties}'],
        ['name' => 'Properties only', 'template' => '{properties}'],
        ['name' => 'Properties or language', 'template' => '{properties|language_name}'],
        ['name' => 'Codec + channels', 'template' => '{codec_full} {channels}'],
        ['name' => 'Language codec channels', 'template' => '{language_name} {codec_full} {channels}'],
        ['name' => 'Language with parenthesized format', 'template' => '{language_name} ({codec})'],
    ];

    // Security: sign-in limits.
    //
    // Read by App\Web\Security\LoginRateLimiter, PasswordHasher and LoginAttemptPruner.

    /**
     * Failed sign-ins allowed from one IP address within
     * {@see LOGIN_FAILURE_WINDOW_MINUTES} before further attempts are refused. It counts
     * by address rather than username, so trying many usernames gains nothing.
     */
    public const int LOGIN_FAILURE_THRESHOLD = 10;

    /** The period over which {@see LOGIN_FAILURE_THRESHOLD} is counted. */
    public const int LOGIN_FAILURE_WINDOW_MINUTES = 15;

    /**
     * How long a blocked address is told to wait, in the `Retry-After` header. It matches
     * the counting period, after which the oldest failures no longer count.
     */
    public const int LOGIN_LOCKOUT_SECONDS = 900;

    /** How long sign-in attempts are kept in the log before they are deleted. */
    public const int LOGIN_ATTEMPT_RETENTION_DAYS = 30;

    /**
     * Failed sign-ins across every address within {@see LOGIN_FAILURE_WINDOW_MINUTES} after
     * which a browser that never signed in here is refused. A known browser is not held to it.
     */
    public const int LOGIN_GLOBAL_FAILURE_THRESHOLD = 100;

    /** How long the cookie that marks a browser as having signed in here lasts. */
    public const int KNOWN_BROWSER_DAYS = 400;

    // Security: API token limits.
    //
    // Kept apart from the sign-in limits so changing one never changes the other. Read by
    // App\Web\Api\ApiAuthGuard.

    /**
     * Refusals of one API token allowed within {@see API_TOKEN_FAILURE_WINDOW_MINUTES} before
     * further calls with that token get a 429, from any address. The token is counted by its
     * fingerprint, so a stale token in an old script stops only itself. It is also the count for
     * an address when no fingerprint can be had.
     */
    public const int API_TOKEN_FAILURE_THRESHOLD = 10;

    /**
     * Refused API tokens allowed from one IP address within
     * {@see API_TOKEN_FAILURE_WINDOW_MINUTES}, whatever the tokens, before every further call
     * from that address gets a 429. It is higher than {@see API_TOKEN_FAILURE_THRESHOLD} so a
     * stale token never locks out a good caller beside it, and low enough that guessing from one
     * address stays slow. The token is too long to guess, so this mainly stops a misconfigured
     * script from flooding the server and the logs.
     */
    public const int API_TOKEN_ADDRESS_FAILURE_THRESHOLD = 50;

    /** The period over which {@see API_TOKEN_FAILURE_THRESHOLD} is counted. */
    public const int API_TOKEN_FAILURE_WINDOW_MINUTES = 15;

    /** How long a blocked caller is told to wait, in the `Retry-After` header. */
    public const int API_TOKEN_LOCKOUT_SECONDS = 900;

    /**
     * How long a token the server signs for sending live updates stays valid
     * ({@see \App\Realtime\Mercure\MercureJwtSigner}). Each is used for one request.
     */
    public const int MERCURE_JWT_TTL_SECONDS = 3600;

    /**
     * How long the browser's live-update token stays valid. The hub ends a subscription when its
     * token expires and refuses the token after, so a sign-out, a password change or an ended
     * session stops live updates within this time. An open page renews it while it is signed in.
     */
    public const int MERCURE_SUBSCRIBER_TOKEN_TTL_SECONDS = 3600;

    /**
     * How often an open page renews its live-update token, a third of the token's life, so a
     * renewal that fails once still leaves two more before the token expires.
     */
    public const int MERCURE_SUBSCRIBER_RENEW_SECONDS = 1200;

    /** The shortest password the Security page accepts. */
    public const int PASSWORD_MIN_LENGTH = 8;

    /**
     * Wrong recovery codes the database recovery page takes before it writes a new code.
     * Guessing then starts over, so the cap keeps the code out of reach of a guessing script.
     */
    public const int DATABASE_RECOVERY_CODE_ATTEMPTS = 5;

    /**
     * The longest password accepted, in bytes. The password hash ignores everything past
     * 72 bytes, so a longer one is refused and the reason shown, rather than silently cut.
     */
    public const int PASSWORD_MAX_BYTES = 72;

    /**
     * The most refused host names the Security page lists. A client that sends a new name on
     * every request then adds no more than this many Events rows.
     */
    public const int REFUSED_HOST_NAMES_LIMIT = 20;

    /**
     * Display names for regional language tags the standard language list cannot name
     * ({@see \App\Core\Utils\LanguageUtils::displayName}). Matching ignores case.
     *
     * @var array<string, string>
     */
    public const array REGIONAL_LANGUAGE_NAMES = [
        'es-419' => 'Spanish (Latin America)',
        'pt-BR' => 'Portuguese (Brazil)',
        'zh-Hans' => 'Chinese (Simplified)',
        'zh-Hant' => 'Chinese (Traditional)',
    ];

    /**
     * The store that owns a setting key: `file` for config.json `global_config`, or `db`
     * for `app_settings`. An unknown key is `db`, because the developer settings page can
     * save any key.
     */
    public static function storeFor(string $key): string
    {
        return self::definitions()[$key]['store'] ?? self::STORE_DB;
    }

    /**
     * Every key whose single owner is config.json's `global_config`.
     *
     * @return list<string>
     */
    public static function fileBackedKeys(): array
    {
        $keys = [];
        foreach (self::definitions() as $key => $def) {
            if ($def['store'] === self::STORE_FILE) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * The min and max bounds of an int setting. A bound the setting does not declare is
     * null.
     *
     * @return array{min: int|null, max: int|null}
     */
    public static function intBounds(string $key): array
    {
        $def = self::entryFor($key);
        return [
            'min' => isset($def['min']) ? (int) $def['min'] : null,
            'max' => isset($def['max']) ? (int) $def['max'] : null,
        ];
    }

    /**
     * The value held inside the key's declared bounds. A read goes through it, because a stored
     * value can come from an import, a restore or a hand edit that no page checked.
     */
    public static function clampedInt(string $key, int $value): int
    {
        ['min' => $min, 'max' => $max] = self::intBounds($key);

        return max($min ?? $value, min($max ?? $value, $value));
    }

    /**
     * Whether a stored value fits the key's type and bounds, for a value that arrives in a file
     * rather than from the page that would have checked it.
     */
    public static function acceptsStoredValue(string $key, string $value): bool
    {
        return match (self::typeFor($key)) {
            'int'   => self::isAutoValue($key, $value)
                || (filter_var($value, FILTER_VALIDATE_INT) !== false && self::intBoundError($key, $value, $key) === null),
            'bool'  => in_array(strtolower(trim($value)), ['', '0', '1', 'true', 'false', 'on', 'off', 'yes', 'no'], true),
            'json'  => $value === '' || json_validate($value),
            default => strlen($value) <= self::STORED_TEXT_MAX_BYTES,
        };
    }

    /**
     * Check a submitted value against the key's int bounds. Returns the message to show
     * the user, or null when it passes. Every save route uses this one check. A key with
     * no bounds accepts any value.
     */
    public static function intBoundError(string $key, string $value, string $name): ?string
    {
        // Automatic is not a number, so it skips the bounds rather than failing them.
        if (self::isAutoValue($key, $value)) {
            return null;
        }

        $bounds = self::intBounds($key);
        if ($bounds['min'] === null && $bounds['max'] === null) {
            return null;
        }

        $intVal = filter_var($value, FILTER_VALIDATE_INT);
        if ($intVal === false) {
            return sprintf('%s must be a whole number.', $name);
        }
        if ($bounds['min'] !== null && $intVal < $bounds['min']) {
            return sprintf('%s must be at least %d.', $name, $bounds['min']);
        }
        if ($bounds['max'] !== null && $intVal > $bounds['max']) {
            return sprintf('%s must be at most %d.', $name, $bounds['max']);
        }

        return null;
    }

    /**
     * The value type of a setting key: 'string', 'int', 'bool' or 'json'. An unknown key is
     * 'string'.
     */
    public static function typeFor(string $key): string
    {
        return self::definitions()[$key]['type'] ?? 'string';
    }

    /**
     * The category of a setting key, used for its `app_settings` row and to group the
     * settings export. An unknown key is 'general'.
     */
    public static function categoryFor(string $key): string
    {
        return self::definitions()[$key]['category'] ?? 'general';
    }

    /** Return the canonical default string for a setting key. */
    public static function defaultFor(string $key): string
    {
        return self::entryFor($key)['default'];
    }

    /** A stored folder row style, or the default when the value names none of FOLDER_ROW_STYLES. */
    public static function folderRowStyle(string $value): string
    {
        $value = strtolower(trim($value));

        return in_array($value, self::FOLDER_ROW_STYLES, true) ? $value : self::defaultFor('ui.folder_row_style');
    }

    /**
     * A stored Expand All row limit as one of TREE_EXPAND_ALL_ROW_LIMITS: the highest that is
     * not above it, so a value between two steps opens no more rows than it names, and the
     * lowest for a value below every step.
     */
    public static function treeExpandAllRows(int $value): int
    {
        $limit = self::TREE_EXPAND_ALL_ROW_LIMITS[0];
        foreach (self::TREE_EXPAND_ALL_ROW_LIMITS as $step) {
            if ($step <= $value) {
                $limit = $step;
            }
        }

        return $limit;
    }

    /**
     * Return the canonical default as an int.
     *
     * It throws for a key that accepts {@see AUTO}, because `(int)'auto'` is 0, which would
     * pass as a real value. Use {@see \App\Config\Automatic\AutomaticSettings} for those.
     */
    public static function defaultInt(string $key): int
    {
        $entry = self::entryFor($key);
        if (($entry['auto'] ?? false) === true) {
            throw new \LogicException(sprintf(
                'SettingsRegistry::defaultInt("%s") is not answerable: the default is "%s", which is '
                . 'derived per machine. Resolve it through App\\Config\\Automatic\\AutomaticSettings '
                . '(Config::getMediaInfoWorkers()/getLibraryCacheSizeMb() already do).',
                $key,
                self::AUTO,
            ));
        }

        return (int) $entry['default'];
    }

    /**
     * Is this key hidden until the Show Advanced switch is on? False for an unknown key.
     */
    public static function isAdvanced(string $key): bool
    {
        return (self::definitions()[$key]['advanced'] ?? false) === true;
    }

    /**
     * Every key flagged advanced.
     *
     * @return list<string>
     */
    public static function advancedKeys(): array
    {
        $keys = [];
        foreach (array_keys(self::definitions()) as $key) {
            if (self::isAdvanced($key)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /** Does this key accept {@see AUTO} in place of a value? False for an unknown key. */
    private static function isAutoCapable(string $key): bool
    {
        return (self::definitions()[$key]['auto'] ?? false) === true;
    }

    /**
     * Is this value Automatic? Only for a key that declares `auto => true`, so "auto" typed
     * into a text setting stays text.
     */
    public static function isAutoValue(string $key, string $value): bool
    {
        return self::isAutoCapable($key) && trim($value) === self::AUTO;
    }


    /** Return the canonical default as a boolean. */
    public static function defaultBool(string $key): bool
    {
        return self::entryFor($key)['default'] === '1';
    }

    /**
     * Every illustration pool as full URLs. layout.php stamps them and hands them to
     * JavaScript as `window.mediaUiBootstrap.illustrations`.
     *
     * @return array<string, list<string>> pool key => list of URLs
     */
    public static function illustrationUrls(): array
    {
        $urls = [];
        foreach (self::ILLUSTRATION_POOLS as $pool => $filenames) {
            $urls[$pool] = [];
            foreach ($filenames as $filename) {
                $urls[$pool][] = self::ILLUSTRATION_DIR . $filename;
            }
        }

        return $urls;
    }

    /**
     * Pick one random illustration URL from a pool, or '' when the pool is missing or
     * empty, in which case the caller shows no image. The same seed always picks the same
     * one.
     */
    public static function randomIllustrationUrl(string $poolKey, string $seed = ''): string
    {
        $filenames = self::ILLUSTRATION_POOLS[$poolKey] ?? [];
        if ($filenames === []) {
            return '';
        }

        if ($seed === '') {
            return self::ILLUSTRATION_DIR . $filenames[array_rand($filenames)];
        }

        // Same seed, same picture, so redrawing the same empty state does not flicker.
        $index = abs(crc32($poolKey . "\0" . $seed)) % count($filenames);

        return self::ILLUSTRATION_DIR . $filenames[$index];
    }

    /**
     * The registry row for a key. It throws for an unknown key, which is a typo or an
     * undeclared key, rather than inventing a default.
     *
     * @return SettingDefinition
     */
    private static function entryFor(string $key): array
    {
        $definition = self::definitions()[$key] ?? null;
        if ($definition === null) {
            throw new \LogicException(sprintf(
                'No SettingsRegistry entry for "%s". Declare it in SettingsRegistry::definitions(), or read '
                . 'unregistered operational keys through Config::get*Setting() with an explicit default.',
                $key,
            ));
        }

        return $definition;
    }
}
