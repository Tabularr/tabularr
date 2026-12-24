<?php

declare(strict_types=1);

namespace App\Web\Config;

use App\Config\SettingsRegistry;
use App\Core\Process\ExternalTool;

/**
 * The settings pages that save a set of scalar {@see SettingsRegistry} keys, and which
 * keys each one owns. It is the one list every consumer of a page's field set reads.
 *
 * Written out separately, a page's key list appears three times: in the controller's
 * render method, which loads stored values, in its save handler, which is the allowlist
 * deciding what a POST may persist, and in the view, which is the map behind the Reset
 * button. Each omission then fails a different way, and none of them errors:
 *
 *  - Missing from the save list, the control renders, the form posts it, the response
 *    says "Settings saved." and the value is dropped, so the preference never sticks.
 *  - Missing from the render list, the control always shows its default, so a stored
 *    value is invisible and is overwritten the next time the page is saved.
 *  - Missing from the view list, Reset skips the field and the dirty tracker cannot see it
 *    change, so Save stays disabled after editing only that field.
 *
 * With one list there is nothing left to keep in step. `SettingsPageTest` gates the
 * remaining direction, a control rendered on a page whose key is not declared here, by
 * scanning the real view files.
 *
 * The scope is pages whose fields are scalar registry keys saved as a set. The Security
 * page validates its policy and session fields together to prevent an owner lockout.
 * Its Sessions card owns `security.session_idle_minutes`, `security.session_max_age_days`
 * and `security.remember_me_days`. {@see \App\Web\Controllers\SecurityController::save()}
 * validates and writes them outside the scalar-page machinery.
 * `SecuritySessionSettingsTest` checks persistence for every field the form posts.
 * Adding a case for the page would split that save in two.
 * Connections, Libraries, Schedules, Triggers, Script Tasks, Task Presets, Title Tags,
 * Keyboard and Notifications are pages of things a person adds, which hold no setting of
 * their own and have no settings form to hang a key list on. A setting that sat on one of
 * them moved to the page of settings it belongs to, and `SettingsPagesSaveRuleTest` keeps
 * every rendered setting on a page with a Save button. See docs/SETTINGS_UI.md "Two kinds
 * of page".
 *
 * It is an enum rather than a keyed array, so an unknown page cannot be named. A caller
 * gets a page by case, and there is no lookup to miss and no failure mode to handle.
 */
enum SettingsPage: string
{
    /**
     * The case value is also the view filename (`pages/settings/<value>.php`) and, where a
     * page is split up, its partial directory (`partials/settings/<value>/`). The gate test
     * relies on that convention to find the files it scans.
     */
    case General      = 'general';
    case MediaTable = 'media-table';
    case Scanning     = 'scanning';
    case Tasks        = 'tasks';
    case Subtitles    = 'subtitles';
    case FileNaming   = 'file-naming';
    case Tools        = 'tools';
    case Database     = 'database';
    case Backups      = 'backups';
    case Events       = 'events';
    case Logs         = 'logs';
    case Trash        = 'trash';
    case Metadata     = 'metadata';

    /**
     * The setting keys this page renders, loads and saves.
     *
     * Ordering is presentation order and carries no meaning; the save loop and the
     * baseline builder both treat the list as a set.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return match ($this) {
            self::General => array_merge([
                'library_read_only',
                'tasks_outside_libraries',
                'tasks.default_finished_output',
                'general.theme',
                'ui.title_tag_style',
                'ui.thin_scrollbars',
                'ui.illustrations',
                'general.date_format',
                'general.timezone',
                'ui.mediainfo_friendly_labels',
                'server.app_address',
                'updates.channel',
                'general.memory_breakdown',
                'memory.auto_release_enabled',
                'memory.auto_release_idle_minutes',
                'server.worker_count',
                'server.php_threads',
            ]),
            self::MediaTable => [
                'ui.default_view_mode',
                'ui.default_sort_field',
                'ui.default_sort_direction',
                'ui.show_poster_in_detail',
                'ui.show_banner_in_detail',
                'ui.title_tags_in_detail',
                'ui.title_tags_order_in_detail',
                'ui.title_tags_compact_in_detail',
                'ui.external_ids_compact_in_detail',
                'ui.media_panel_band',
                'ui.media_panel_ratings',
                'ui.media_panel_title_tags',
                'ui.media_panel_location',
                'ui.media_panel_tab_summaries',
                'ui.media_panel_connections',
                'ui.media_panel_ids',
                'ui.media_panel_copy_buttons',
                'ui.media_panel_sheet_keep_open',
                'ui.media_panel_episode_columns',
                'ui.media_panel_selection_columns',
                'ui.media_panel_folder_files_columns',
                'ui.posters_card_size',
                'ui.tree_double_click_navigate',
                'ui.tree_title_pre_expand_depth',
                'ui.tree_expand_all_rows',
                'ui.table_grid_lines',
                'ui.folder_row_style',
                'ui.folder_values',
                'ui.tree_guide_lines',
                'ui.table_styled_dividers',
                'ui.table_auto_expand_columns',
                'ui.table_pinned_columns',
                'ui.table_thin_scrollbars',
                'ui.table_row_checkboxes',
                'ui.table_natural_sort',
                'ui.player_video_transcode',
                'ui.player_default_volume',
                'ui.player_transcode_resolution',
                'ui.player_bitmap_subtitle_mode',
                'ui.defer_initial_table_load',
                'ui.check_file',
                'ui.check_file_auto_scan',
                'ui.bulk_rename_confirm_threshold',
                'ui.library_stats_ttl_minutes',
                'ui.default_header_visibility',
                'ui.default_filter_preset',
                'ui.default_column_preset',
                'ui.default_library',
                'ui.multiple_library_selection',
                'ui.default_style_presets',
                'path_nav.recent_paths_max',
                'path_nav.favorites_max',
                'path_nav.show_filter_chips',
                'ui.jump_keeps_filter_preset',
                'ui.jump_keeps_search',
                'ui.jump_keeps_temp_filter',
                'ui.title_keeps_filter_preset',
                'ui.title_keeps_temp_filter',
                'ui.top_search_all_libraries',
                'ui.tags_all_libraries',
                'ui.online_presets',
                'ui.preset_menu_descriptions',
                'ui.path_display',
                'transcode_dir',
            ],
            self::Scanning => [
                'skip_hidden',
                'library.index.only_extensions',
                'library.exclude.ignore_extensions',
                'library.exclude.ignore_patterns',
                'library.enrich.only_extensions',
                'library.exclude.no_enrich_extensions',
                'library.exclude.no_enrich_patterns',
                'new_subtitles.enabled',
                'new_subtitles.languages',
                'new_subtitles.list_no_language',
                'new_subtitles.list_embedded',
                'speech_sync.new_subtitles',
                'speech_sync.bazarr_check',
                'speech_sync.bazarr_write',
                'speech_profiles.keep_days',
                'speech_profiles.max_mb',
                'library.watch_debounce_seconds',
                'library.media_server_notify_gap_ms',
                'scan.read_mediainfo',
                'mediainfo_workers',
                'scan.detailed_mediainfo',
                'scan.parallel_enrichment',
                'scan.parallel_enrichment_processes',
                'library.bulk_delete_guard_percent',
                'library.new_paths_read_nfo',
                'library.allow_nfo_writing',
            ],
            self::Tasks => [
                'tasks.max_parallel_workers',
                'tasks.file_lock_timeout_seconds',
                'tasks.default_check_file_use',
                'tasks.file_use.mtime_enabled',
                'tasks.file_use.completeness_enabled',
                'tasks.file_use.encoder_sibling_enabled',
                'tasks.file_use.encoder_sibling_prefix',
                'tasks.file_use.processing_scope',
                'tasks.file_use.playback_enabled',
                'tasks.default_skip_processed',
                'tasks.default_rename_in_media_manager',
                'tasks.default_delay_seconds',
                'tasks.default_file_time_limit_seconds',
                'tasks.default_run_time_limit_seconds',
                'tasks.hard_link_policy',
                'temp_placement',
                'temp_dir',
                'transfer.verify_full_hash',
                'tasks.alert_on_failure',
                'tasks.health_dismiss_review',
                'tasks.staged.size_warning_gb',
                'schedules.minimum_interval_minutes',
                'schedules.run_missed_on_startup',
                'tasks.prune.enabled',
                'tasks.prune.age_days',
                'tasks.prune.noop_age_days',
                'jobs.prune.enabled',
                'jobs.prune.age_days',
                'history.mediainfo_retention_days',
                'task_log_level',
            ],
            self::Subtitles => [
                'subtitles.strings_to_keep',
                'subtitles.strings_to_remove',
            ],
            self::FileNaming => [
                'library.long_names',
                'library.windows_path_limit',
                'tasks.version_tag.enabled',
                'tasks.version_tag.prefix',
                'tasks.version_tag.wrap',
                'tasks.version_tag.placement',
                'library.sonarr_episode_filename_layout',
                'library.radarr_movie_filename_layout',
                'library.sonarr_layout_source',
                'library.radarr_layout_source',
                'library.sonarr_daily_episode_format',
                'library.sonarr_daily_episode_format_source',
                'library.sonarr_anime_episode_format',
                'library.sonarr_anime_episode_format_source',
                'library.sonarr_series_folder_format',
                'library.sonarr_series_folder_format_source',
                'library.sonarr_season_folder_format',
                'library.sonarr_season_folder_format_source',
                'library.radarr_movie_folder_format',
                'library.radarr_movie_folder_format_source',
                'tasks.version_tag.servarr_format_count',
            ],
            self::Tools => self::externalToolKeys(),
            self::Database => [
                'library_cache_size_mb',
            ],
            self::Backups => [
                'db_backup_dir',
                'backups.retention_count',
                'backups.compress',
                'backups.auto_backup_before_restore',
                'backups.export_library_list',
                'library_list_dir',
                'backups.library_list_retention_count',
            ],
            self::Events => [
                'events.retention_days',
            ],
            self::Logs => [
                'minimum_log_level',
                'logging.max_log_file_mb',
                'logging.retention_days',
            ],
            // A knob belongs beside the thing it governs, which is why Logs renders
            // `logging.retention_days` rather than leaving it under Tasks. "How long is
            // trash kept" is unanswerable next to worker counts while the list of what is
            // in the trash lives somewhere else.
            self::Trash => [
                'trash_dir',
                'tasks.trash.retention_days',
                'tasks.trash.size_warning_gb',
            ],
            // Metadata Priority and Field Order are saved by the same Save button, as orders
            // rather than keys, so `metadata.source_precedence` and `metadata.field_precedence`
            // are not listed. SettingsSaveController::saveMetadataPage() stores them.
            self::Metadata => [
                'metadata.match_titles',
                'metadata.provider_language',
                'metadata.certification_country',
                'metadata.use_original_title',
                'metadata.required_movie_providers',
                'metadata.required_series_providers',
                'episode_guard.another_episode',
                'episode_guard.not_matched',
                'episode_guard.specials',
                'plex_provider.host',
            ],
        };
    }

    /**
     * The subset of this page's keys flagged advanced in the registry.
     *
     * It is derived rather than listed. The curation lives in one place,
     * {@see SettingsRegistry}'s `advanced => true`, and a second copy here would be free
     * to disagree with the markers the views carry. The shared Show-advanced partial reads
     * it to decide whether the page gets a toggle, and `SettingsPageTest` reads it to gate
     * drift between the registry and the views in both directions.
     *
     * @return list<string>
     */
    public function advancedKeys(): array
    {
        return array_values(array_filter($this->keys(), SettingsRegistry::isAdvanced(...)));
    }

    /**
     * The `tools.*_path` keys the Media Tools page's external-tool section offers, in display
     * order.
     *
     * It is derived from {@see ExternalTool} rather than listed again here. A seventh tool
     * would otherwise be configurable in config.json and invisible on the settings page,
     * which is the half-wired key `SettingsKeyOwnershipTest` exists to catch. That test
     * would not catch this one, because the key is read and never offered.
     *
     * These are the one group whose controls the Tools view generates in a loop rather
     * than naming literally, so `SettingsPageTest` cannot find them by scanning the
     * source; it derives the same set from this enum to exempt them.
     *
     * @return list<string>
     */
    public static function externalToolKeys(): array
    {
        return array_map(
            static fn(ExternalTool $tool): string => $tool->settingKey(),
            ExternalTool::cases(),
        );
    }
}
