<?php

declare(strict_types=1);

namespace App\Web\Confirm;

use App\Core\Utils\NameMark;

/** What starts over with a new database, as the database recovery page lists it. The old file stays on disk. */
enum NewDatabase implements Consequence
{
    case Index;
    case Tags;
    case Choices;
    case Settings;
    case Presets;
    case Automation;
    case Access;
    case History;
    case Trash;

    public function text(): string
    {
        return match ($this) {
            self::Index => 'The index of your files, their titles, and what your apps and NFO files say about them. A library scan fills it again',
            self::Tags => 'Tags, their groups, and the titles they are on',
            self::Choices => NameMark::fromStars('Choices made by hand, such as matches, kept folder names, dismissed notices, the subtitles you checked for sync, and the file names *Shorten Long Paths for Windows* keeps'),
            self::Settings => NameMark::fromStars('Settings that are not in config.json, such as task options and the look of the *Media Table*'),
            self::Presets => 'Presets for columns, filters, styles, renames, and tasks',
            self::Automation => 'Schedules, triggers, notification targets, and which script tasks are on',
            self::Access => 'The sign-in account and the API tokens',
            self::History => NameMark::fromStars('Task history, file history, the checksums of your files, the episode orders set in Plex, and the outputs in *Staged Files*'),
            self::Trash => 'What the trash knows about its files, such as where each one came from',
        };
    }

    public function writes(): array
    {
        return match ($this) {
            self::Index => [
                'media_titles', 'media_title_details', 'media_title_id_conflicts', 'media_title_names', 'media_title_people', 'media_title_provider_years', 'media_volumes', 'media_entries',
                'media_entry_items', 'media_entry_item_spans', 'media_entry_people', 'media_items', 'media_title_extras', 'media_files', 'media_file_first_mtimes', 'media_item_live_files', 'media_file_releases', 'media_file_server_added_dates',
                'mediainfo_audio_tracks', 'mediainfo_general_tracks', 'mediainfo_music_tags', 'mediainfo_text_tracks', 'mediainfo_track_figures', 'mediainfo_video_tracks',
                'mediamanager_auto_tag_rules', 'mediamanager_empty_tag_catalogs', 'mediamanager_entries', 'mediamanager_file_custom_formats', 'mediamanager_files',
                'mediamanager_released_titles', 'mediamanager_tags', 'mediamanager_title_absences', 'mediamanager_titles', 'mediamanager_volumes',
                'mediaserver_collections', 'mediaserver_entries', 'mediaserver_entry_nfo_echoes', 'mediaserver_files', 'mediaserver_labels', 'mediaserver_libraries',
                'mediaserver_titles', 'mediaserver_title_nfo_echoes', 'mediaserver_volumes', 'mediaserver_volume_nfo_echoes', 'scan_owed_work_items', 'metadataprovider_entries', 'metadataprovider_episode_map_titles', 'metadataprovider_episode_orders',
                'metadataprovider_titles', 'metadataprovider_volumes', 'metadataprovider_releases', 'metadataprovider_trailers', 'metadataprovider_awards', 'metadataprovider_inspirations', 'metadataprovider_links', 'nfo_entries', 'nfo_files', 'nfo_people', 'nfo_titles', 'nfo_volumes', 'people', 'plexmatch_files', 'mediamanager_custom_formats', 'shared_strings',
                'metadataprovider_keywords', 'metadataprovider_title_keywords', 'metadataprovider_companies', 'metadataprovider_title_companies',
                'metadataprovider_ratings', 'metadataprovider_title_ratings', 'metadataprovider_lists', 'metadataprovider_title_lists',
                'media_subtitle_downloads',
            ],
            self::Tags => [
                'media_title_tags', 'title_tag_removals', 'tags', 'tag_definition_tags', 'tag_definition_titles', 'tag_definitions', 'tag_former_links', 'tag_groups',
                'tag_mapping_exclusions', 'tag_mapping_titles', 'tag_connection_items', 'tag_mappings', 'tag_remote_skips', 'tag_sync_connections',
            ],
            self::Choices => ['media_file_unmonitored_items', 'media_title_metadata_choices', 'metadataprovider_entry_matches', 'metadataprovider_title_choices', 'media_title_split_choices', 'media_title_events', 'media_title_history_starts', 'notices', 'media_title_folder_choices', 'media_subtitle_checks', 'media_new_subtitles', 'media_file_shortened_names'],
            self::Settings => ['app_settings'],
            self::Presets => ['task_presets', 'ui_presets'],
            self::Automation => [
                'notification_subscriptions', 'notification_targets', 'schedule_task_presets', 'schedules', 'script_tasks', 'trigger_task_presets', 'triggers',
            ],
            self::Access => ['api_tokens', 'users'],
            self::History => [
                'job_inputs', 'job_plan_entries', 'job_held_folders', 'job_preset_snapshots', 'job_settings', 'jobs', 'scan_owed_folders', 'scan_owed_sequences', 'media_file_checksums', 'media_file_events', 'media_file_snapshots', 'mediaserver_field_locks', 'mediaserver_order_changes', 'staged_output_rejections',
                'staged_outputs', 'task_processed_files', 'task_track_reverts',
            ],
            self::Trash => ['media_file_trash_entries', 'task_trash_copies'],
        };
    }
}
