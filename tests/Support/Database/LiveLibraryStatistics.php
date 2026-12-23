<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\Assert;

/**
 * The planner statistics of a large library, as `sqlite_stat1` held them on a copy of a production
 * database at schema 291, so a plan test weighs each table and index as SQLite does there. A table
 * or index with no row here has none there either, and SQLite plans it from its defaults in both.
 * An index added after that copy has no row until a later copy is taken. The three indexes V301 made
 * again carry the statistics a copy of that database at schema 296 gave them, scaled to its row counts.
 * The index of merged titles carries those of a copy at schema 375 that holds two merged titles,
 * because an index of a few rows makes SQLite expect few rows of whatever joins it.
 */
final class LiveLibraryStatistics
{
    /** @var list<array{0: string, 1: string|null, 2: string}> */
    public const array ROWS = [
        ['api_tokens', 'idx_api_tokens_token', '5 1'],
        ['app_settings', 'idx_app_settings_active', '39 39 1'],
        ['app_settings', 'idx_app_settings_key', '39 1'],
        ['app_table_changes', 'app_table_changes', '45 1'],
        ['cache_episode_order_group_marks', 'sqlite_autoindex_cache_episode_order_group_marks_1', '1 1'],
        ['cache_episode_order_groups', 'idx_cache_episode_order_groups_group', '10884 1814 1814 1 1'],
        ['cache_folder_counts', 'sqlite_autoindex_cache_folder_counts_1', '2 1'],
        ['cache_versions', 'sqlite_autoindex_cache_versions_1', '7 1'],
        ['connection_versions', 'sqlite_autoindex_connection_versions_1', '8 1'],
        ['connections', 'idx_connections_active', '10 10 2 1'],
        ['connections', 'idx_connections_config_key', '10 1'],
        ['fts5_search_entries_config', 'fts5_search_entries_config', '1 1'],
        ['fts5_search_entries_data', null, '8094'],
        ['fts5_search_entries_docsize', null, '689534'],
        ['fts5_search_entries_idx', 'fts5_search_entries_idx', '5599 467 1'],
        ['fts5_search_people_config', 'fts5_search_people_config', '1 1'],
        ['fts5_search_people_data', null, '3602'],
        ['fts5_search_people_docsize', null, '502830'],
        ['fts5_search_people_idx', 'fts5_search_people_idx', '2818 188 1'],
        ['fts5_search_title_names_config', 'fts5_search_title_names_config', '1 1'],
        ['fts5_search_title_names_data', null, '6488'],
        ['fts5_search_title_names_docsize', null, '645269'],
        ['fts5_search_title_names_idx', 'fts5_search_title_names_idx', '5206 237 1'],
        ['fts5_search_titles_config', 'fts5_search_titles_config', '1 1'],
        ['fts5_search_titles_data', null, '1410'],
        ['fts5_search_titles_docsize', null, '69512'],
        ['fts5_search_titles_idx', 'fts5_search_titles_idx', '1242 69 1'],
        ['job_preset_snapshots', 'idx_job_preset_snapshots_source', '26 13 1'],
        ['job_preset_snapshots', 'sqlite_autoindex_job_preset_snapshots_1', '26 1 1'],
        ['job_settings', null, '215'],
        ['jobs', 'idx_jobs_finished', '447 2'],
        ['jobs', 'idx_jobs_real_run_of', '448 448'],
        ['jobs', 'idx_jobs_retry_of', '448 448'],
        ['jobs', 'idx_jobs_schedule', '448 45 1'],
        ['jobs', 'idx_jobs_status', '448 150 2'],
        ['jobs', 'idx_jobs_trigger', '448 56 2'],
        ['libraries', 'idx_libraries_active', '17 17 1'],
        ['libraries', 'idx_libraries_config_key', '17 1'],
        ['libraries', 'idx_libraries_name', '17 1'],
        ['library_file_generations', null, '9'],
        ['library_path_media_servers', 'sqlite_autoindex_library_path_media_servers_1', '90 2 1'],
        ['library_paths', 'idx_library_paths_connection_id', '60 20'],
        ['library_paths', 'idx_library_paths_library', '60 4 4'],
        ['library_paths', 'idx_library_paths_path', '60 1'],
        ['library_paths', 'idx_library_paths_unique_active', '60 4 1'],
        ['login_attempts', 'idx_login_attempts_kind_ip_time', '102 51 21 4'],
        ['media_entries', 'idx_media_entries_musicbrainz_recording', '689534 474'],
        ['media_entries', 'idx_media_entries_musicbrainz_track', '689534 3'],
        ['media_entries', 'idx_media_entries_musicbrainz_work', '689534 6'],
        ['media_entries', 'idx_media_entries_search_name', '689534 2'],
        ['media_entries', 'idx_media_entries_title', '689534 21'],
        ['media_entries', 'sqlite_autoindex_media_entries_1', '689534 1 1'],
        ['media_entries', 'sqlite_autoindex_media_entries_2', '689534 15 1'],
        ['media_entry_items', 'idx_media_entry_items_title', '635637 19'],
        ['media_entry_items', 'sqlite_autoindex_media_entry_items_1', '635637 1 1'],
        ['media_entry_items', 'sqlite_autoindex_media_entry_items_2', '635637 1 1'],
        ['media_entry_people', 'idx_media_entry_people_person', '514504 10'],
        ['media_entry_people', 'sqlite_autoindex_media_entry_people_1', '514504 2 2 1'],
        ['media_file_events', 'idx_media_file_events_file', '4 2'],
        ['media_file_events', 'idx_media_file_events_job', '4 2'],
        ['media_file_events', 'idx_media_file_events_new_file', '4 2'],
        ['media_file_releases', 'idx_media_file_releases_quality_name', '1076035 48911'],
        ['media_file_releases', 'idx_media_file_releases_release_group', '1076035 251'],
        ['media_file_releases', 'idx_media_file_releases_source', '1076035 134505'],
        ['media_file_releases', 'idx_media_file_releases_streaming_service', '1076035 23393'],
        ['media_file_server_added_dates', 'idx_media_file_server_added_dates_added_at', '670609 4'],
        ['media_file_snapshots', 'idx_media_file_snapshots_captured_at', '3 1'],
        ['media_file_trash_entries', null, '2'],
        ['media_files', 'idx_media_files_deleted_at', '574 9'],
        ['media_files', 'idx_media_files_edge_live', '1076035 1 1'],
        ['media_files', 'idx_media_files_fast_live', '1076035 1 1 1'],
        ['media_files', 'idx_media_files_group_dir_by_library', '1076035 63297 13'],
        ['media_files', 'idx_media_files_group_dir_sorted', '1076035 13'],
        ['media_files', 'idx_media_files_library_live', '1076035 63297 48 1'],
        ['media_files', 'idx_media_files_media_item_id', '1076609 2'],
        ['media_files', 'idx_media_files_path_range', '1076609 1'],
        ['media_files', 'idx_media_files_sort_created_at', '1076035 48 1'],
        ['media_files', 'idx_media_files_sort_file_extension', '1076035 33627 1'],
        ['media_files', 'idx_media_files_sort_file_mtime', '1076035 4 1'],
        ['media_files', 'idx_media_files_sort_file_path', '1076035 1 1'],
        ['media_files', 'idx_media_files_sort_filename', '1076035 1 1'],
        ['media_files', 'idx_media_files_sort_group_created_at', '1076035 13 6 1'],
        ['media_files', 'idx_media_files_sort_group_file_extension', '1076035 13 7 1'],
        ['media_files', 'idx_media_files_sort_group_file_mtime', '1076035 13 3 1'],
        ['media_files', 'idx_media_files_sort_group_filename', '1076035 13 1 1'],
        ['media_files', 'idx_media_files_sort_group_size', '1076035 13 1 1'],
        ['media_files', 'idx_media_files_sort_size', '1076035 2 1'],
        ['media_items', 'idx_media_items_extra_key', '5 5 1'],
        ['media_items', 'idx_media_items_lookup', '701252 11 11'],
        ['media_items', 'sqlite_autoindex_media_items_1', '701252 1 1'],
        ['media_new_subtitles', 'idx_media_new_subtitles_file', '18 1 1'],
        ['media_new_subtitles', 'idx_media_new_subtitles_item', '18 1'],
        ['media_new_subtitles', 'idx_media_new_subtitles_waiting', '18 1'],
        ['media_subtitle_checks', 'idx_media_subtitle_checks_item', '1 1'],
        ['media_subtitle_checks', 'sqlite_autoindex_media_subtitle_checks_1', '1 1 1 1 1 1'],
        ['media_subtitle_downloads', 'idx_media_subtitle_downloads_connection', '18 18'],
        ['media_subtitle_downloads', 'sqlite_autoindex_media_subtitle_downloads_1', '18 1'],
        ['media_title_details', null, '69512'],
        ['media_title_details', 'idx_media_title_details_next_episode', '228 5'],
        ['media_title_names', 'idx_media_title_names_connection', '645269 129054'],
        ['media_title_names', 'idx_media_title_names_search_name', '645269 2 2'],
        ['media_title_names', 'idx_media_title_names_title', '645269 16 6'],
        ['media_title_owed_merges', null, '69529'],
        ['media_title_people', 'idx_media_title_people_person', '1098355 3'],
        ['media_title_people', 'idx_media_title_people_provider', '279576 93192 594'],
        ['media_title_people', 'idx_media_title_people_server_credit', '818779 17 17'],
        ['media_titles', 'idx_media_titles_added_at', '69512 2'],
        ['media_titles', 'idx_media_titles_imdb_id', '69512 2'],
        ['media_titles', 'idx_media_titles_merged_into', '2 2'],
        ['media_titles', 'idx_media_titles_musicbrainz_artist', '69512 22'],
        ['media_titles', 'idx_media_titles_musicbrainz_release', '69512 4'],
        ['media_titles', 'idx_media_titles_musicbrainz_release_group', '69512 4'],
        ['media_titles', 'idx_media_titles_search_artist', '22858 8 8'],
        ['media_titles', 'idx_media_titles_search_name', '69512 1 1 1'],
        ['media_titles', 'idx_media_titles_title_path', '69512 1'],
        ['media_titles', 'idx_media_titles_tmdb_id', '69512 2'],
        ['media_titles', 'idx_media_titles_tvdb_id', '69512 2'],
        ['media_volumes', 'idx_media_volumes_title', '48833 2'],
        ['media_volumes', 'idx_media_volumes_title_number', '48833 2 2 1'],
        ['media_volumes', 'sqlite_autoindex_media_volumes_1', '48833 1 1'],
        ['mediainfo_audio_tracks', 'idx_mediainfo_audio_tracks_format', '715658 44729'],
        ['mediainfo_audio_tracks', 'idx_mediainfo_audio_tracks_language_norm', '715658 8520'],
        ['mediainfo_audio_tracks', 'idx_mediainfo_audio_tracks_media_file_format', '715658 1 1'],
        ['mediainfo_audio_tracks', 'idx_mediainfo_audio_tracks_media_file_id', '715658 1'],
        ['mediainfo_audio_tracks', 'idx_mediainfo_audio_tracks_media_file_stream_order', '715658 1 1 1'],
        // The stamp and the mark of 762's private copy once every file was worked out, 2026-12-17.
        ['mediainfo_general_tracks', 'idx_mediainfo_general_tracks_derivation', '670204 670204 1'],
        ['mediainfo_general_tracks', 'idx_mediainfo_general_tracks_format', '670616 55885'],
        ['mediainfo_general_tracks', 'idx_mediainfo_general_tracks_media_file_id', '670616 1'],
        ['mediainfo_general_tracks', 'idx_mediainfo_general_tracks_waits_for_read', '50199 1'],
        ['mediainfo_music_tags', 'idx_mediainfo_music_tags_media_file_id', '298565 1'],
        ['mediainfo_text_tracks', 'idx_mediainfo_text_tracks_format', '462678 46268'],
        ['mediainfo_text_tracks', 'idx_mediainfo_text_tracks_language_norm', '462678 8730'],
        ['mediainfo_text_tracks', 'idx_mediainfo_text_tracks_media_file_format', '462678 2 2'],
        ['mediainfo_text_tracks', 'idx_mediainfo_text_tracks_media_file_id', '462678 2'],
        ['mediainfo_text_tracks', 'idx_mediainfo_text_tracks_media_file_stream_order', '462678 2 1 1'],
        ['mediainfo_video_tracks', 'idx_mediainfo_video_tracks_codec_id', '374592 26757'],
        ['mediainfo_video_tracks', 'idx_mediainfo_video_tracks_format', '374592 41622'],
        ['mediainfo_video_tracks', 'idx_mediainfo_video_tracks_language_norm', '374592 6459'],
        ['mediainfo_video_tracks', 'idx_mediainfo_video_tracks_media_file_format', '374592 1 1'],
        ['mediainfo_video_tracks', 'idx_mediainfo_video_tracks_media_file_id', '374592 1'],
        ['mediainfo_video_tracks', 'idx_mediainfo_video_tracks_media_file_stream_order', '374592 1 1 1'],
        ['mediamanager_auto_tag_rules', 'sqlite_autoindex_mediamanager_auto_tag_rules_1', '4 2 1'],
        ['mediamanager_custom_formats', 'sqlite_autoindex_mediamanager_custom_formats_1', '403 202 1'],
        ['mediamanager_entries', 'idx_mediamanager_entries_connection', '658066 329033'],
        ['mediamanager_entries', 'sqlite_autoindex_mediamanager_entries_1', '658066 1 1'],
        ['mediamanager_file_custom_formats', 'idx_mediamanager_file_custom_formats_format', '2050295 6858 1'],
        ['mediamanager_file_custom_formats', 'sqlite_autoindex_mediamanager_file_custom_formats_1', '2050295 6 1'],
        ['mediamanager_files', 'idx_mediamanager_files_media_file_id', '639134 1'],
        ['mediamanager_files', 'idx_mediamanager_files_remote_file_id', '639134 2'],
        ['mediamanager_tags', 'sqlite_autoindex_mediamanager_tags_1', '172 58 1'],
        ['mediamanager_title_absences', null, '2747'],
        ['mediamanager_title_absences', 'idx_mediamanager_title_absences_held_by', '28 1'],
        ['mediamanager_titles', 'idx_mediamanager_titles_connection', '66765 22255'],
        ['mediamanager_titles', 'idx_mediamanager_titles_remote_id', '66765 2'],
        ['mediamanager_titles', 'sqlite_autoindex_mediamanager_titles_1', '66765 1 1'],
        ['mediamanager_volumes', 'idx_mediamanager_volumes_connection', '45659 22830'],
        ['mediamanager_volumes', 'sqlite_autoindex_mediamanager_volumes_1', '45659 1 1'],
        ['mediaserver_collections', 'sqlite_autoindex_mediaserver_collections_1', '1594 1594 1'],
        ['mediaserver_entries', 'idx_mediaserver_entries_service', '1672702 557568'],
        ['mediaserver_entries', 'sqlite_autoindex_mediaserver_entries_1', '1672702 418176 1'],
        ['mediaserver_files', 'idx_mediaserver_files_conn_remote', '1756970 439243 1'],
        ['mediaserver_files', 'idx_mediaserver_files_media_file', '1756970 3'],
        ['mediaserver_files', 'idx_mediaserver_files_service', '1756970 585657'],
        ['mediaserver_files', 'sqlite_autoindex_mediaserver_files_1', '1756970 439243 1'],
        ['mediaserver_labels', 'sqlite_autoindex_mediaserver_labels_1', '486 486 1'],
        ['mediaserver_libraries', 'sqlite_autoindex_mediaserver_libraries_1', '33 9 1'],
        ['mediaserver_titles', 'idx_mediaserver_titles_guid', '178487 2'],
        ['mediaserver_titles', 'idx_mediaserver_titles_media_title', '178487 3'],
        ['mediaserver_titles', 'idx_mediaserver_titles_service', '178487 59496'],
        ['mediaserver_titles', 'sqlite_autoindex_mediaserver_titles_1', '178487 44622 1'],
        ['mediaserver_volumes', 'idx_mediaserver_volumes_media_volume', '50963 3'],
        ['mediaserver_volumes', 'idx_mediaserver_volumes_service', '50963 16988'],
        ['mediaserver_volumes', 'sqlite_autoindex_mediaserver_volumes_1', '50963 16988 1'],
        ['metadataprovider_entries', 'idx_metadataprovider_entries_absolute', '779697 72 72'],
        ['metadataprovider_entries', 'idx_metadataprovider_entries_fetched', '779697 857'],
        ['metadataprovider_entries', 'idx_metadataprovider_entries_provider_id', '779697 72 36 1'],
        ['metadataprovider_entries', 'sqlite_autoindex_metadataprovider_entries_1', '779697 72 36 18 1 1'],
        ['metadataprovider_entry_matches', 'sqlite_autoindex_metadataprovider_entry_matches_1', '785686 2 1'],
        ['metadataprovider_episode_orders', 'idx_metadataprovider_episode_orders_fetched', '2719 7'],
        ['metadataprovider_episode_orders', 'sqlite_autoindex_metadataprovider_episode_orders_1', '2719 4 4 2 1'],
        ['metadataprovider_title_choices', 'sqlite_autoindex_metadataprovider_title_choices_1', '1 1 1'],
        ['metadataprovider_titles', 'idx_metadataprovider_titles_provider_id', '90385 45193 1'],
        ['metadataprovider_titles', 'sqlite_autoindex_metadataprovider_titles_1', '90385 2 1'],
        ['metadataprovider_volumes', 'idx_metadataprovider_volumes_fetched', '45372 50'],
        ['metadataprovider_volumes', 'sqlite_autoindex_metadataprovider_volumes_1', '45372 5 3 1'],
        ['nfo_entries', 'idx_nfo_entries_entry', '337952 1'],
        ['nfo_entries', 'idx_nfo_entries_title', '337952 32'],
        ['nfo_entries', 'idx_nfo_entries_winner', '337939 1'],
        ['nfo_entries', 'sqlite_autoindex_nfo_entries_1', '337952 1 1'],
        ['nfo_files', 'idx_nfo_files_title', '383649 9'],
        ['nfo_files', 'idx_nfo_files_written', '14 1'],
        ['nfo_files', 'idx_nfo_files_written_stat', '14 1 1'],
        ['nfo_files', 'sqlite_autoindex_nfo_files_1', '383871 1'],
        ['nfo_titles', 'idx_nfo_titles_imdb', '45206 1'],
        ['nfo_titles', 'idx_nfo_titles_title', '46517 1'],
        ['nfo_titles', 'idx_nfo_titles_tmdb', '46288 1'],
        ['nfo_titles', 'idx_nfo_titles_tvdb', '10875 1'],
        ['nfo_titles', 'idx_nfo_titles_winner', '46516 1'],
        ['nfo_titles', 'sqlite_autoindex_nfo_titles_1', '46517 1'],
        ['nfo_volumes', 'idx_nfo_volumes_title', '1 1 1'],
        ['nfo_volumes', 'sqlite_autoindex_nfo_volumes_1', '1 1 1'],
        ['people', 'idx_people_mediaserver_person_key', '502830 2'],
        ['people', 'idx_people_musicbrainz_artist', '502830 166'],
        ['people', 'idx_people_name_nocase', '502830 1'],
        ['process_leases', 'sqlite_autoindex_process_leases_1', '1 1'],
        ['schedules', 'sqlite_autoindex_schedules_1', '12 1'],
        ['shared_strings', 'idx_shared_strings_hash', '564948 282474 1'],
        ['system_backups', 'idx_system_backups_created_at', '3 1'],
        ['tag_sync_connections', null, '3'],
        ['task_presets', 'idx_task_presets_builtin_key', '14 2'],
        ['task_presets', 'idx_task_presets_task_name', '14 3 1'],
        ['task_presets', 'idx_task_presets_uid', '14 1'],
        ['task_processed_files', 'idx_task_processed_files_file', '701 1'],
        ['task_processed_files', 'idx_task_processed_files_job', '701 13'],
        ['task_processed_files', 'sqlite_autoindex_task_processed_files_1', '701 141 1'],
        ['task_trash_copies', 'idx_task_trash_copies_media', '4 4'],
        ['task_trash_copies', 'idx_task_trash_copies_run', '4 4 4 1'],
        ['trigger_task_presets', 'sqlite_autoindex_trigger_task_presets_1', '2 1 1'],
        ['trigger_task_presets', 'sqlite_autoindex_trigger_task_presets_2', '2 1 1'],
        ['triggers', 'idx_triggers_name', '12 1'],
        ['triggers', 'idx_triggers_uid', '12 1'],
        ['ui_presets', 'idx_ui_presets_kind_hidden', '21 6 5'],
        ['ui_presets', 'idx_ui_presets_kind_system', '21 6 6'],
        ['ui_presets', 'idx_ui_presets_uid', '21 1'],
        ['users', 'idx_users_username', '1 1'],
    ];

    /**
     * Replaces the statistics of the database `$db` opens with these, and loads them into its
     * planner, so every statement it plans from then on is weighed as on the large library.
     */
    public static function installOn(SqliteConnection $db): void
    {
        Assert::assertTrue($db->exec('ANALYZE'), $db->lastErrorMsg());
        Assert::assertTrue($db->exec('DELETE FROM sqlite_stat1'), $db->lastErrorMsg());
        $insert = $db->prepare('INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES (:tbl, :idx, :stat)');
        Assert::assertNotFalse($insert, $db->lastErrorMsg());
        foreach (self::ROWS as [$table, $index, $stat]) {
            $insert->bindValue(':tbl', $table, SQLITE3_TEXT);
            $insert->bindValue(':idx', $index, $index === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $insert->bindValue(':stat', $stat, SQLITE3_TEXT);
            Assert::assertNotFalse($insert->execute(), $db->lastErrorMsg());
        }
        Assert::assertTrue($db->exec('ANALYZE sqlite_schema'), $db->lastErrorMsg());
    }

    /**
     * How many rows each table holds on the large library, the most any of its statistics names.
     *
     * @return array<string, int>
     */
    public static function tableRows(): array
    {
        $rows = [];
        foreach (self::ROWS as [$table, , $stat]) {
            $rows[$table] = max($rows[$table] ?? 0, (int) explode(' ', $stat)[0]);
        }

        return $rows;
    }
}
