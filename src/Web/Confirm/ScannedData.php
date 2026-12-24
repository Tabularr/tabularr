<?php

declare(strict_types=1);

namespace App\Web\Confirm;

use App\Core\Utils\NameMark;

/**
 * What a purge of scanned data takes, as its dialogs list it.
 *
 * {@see ofFiles()} is what every purge of a file takes. The rest belongs to the titles a purge
 * leaves with no file.
 */
enum ScannedData implements Consequence
{
    case FileRecords;
    case MediaInfo;
    case ReleaseDetails;
    case MediaManagerData;
    case MediaServerData;
    case TaskHistory;
    case HandledFiles;
    case NewSubtitles;
    case Titles;
    case TitleSources;
    case Tags;
    case Choices;
    case WaitingChanges;
    case FirstScan;

    /** @return list<self> */
    public static function ofFiles(): array
    {
        return [self::FileRecords, self::MediaInfo, self::ReleaseDetails, self::MediaManagerData, self::MediaServerData, self::TaskHistory, self::HandledFiles, self::NewSubtitles];
    }

    /** @return list<self> What a purge of whole titles takes, whatever library they are in. */
    public static function ofTitles(): array
    {
        return array_values(array_filter(self::cases(), static fn(self $data): bool => $data !== self::FirstScan));
    }

    public function text(): string
    {
        return match ($this) {
            self::FileRecords => 'File records, with their history, their checksums, and the sizes recorded over time',
            self::MediaInfo => 'MediaInfo data of the files',
            self::ReleaseDetails => 'Release details, including the ones you edited',
            self::MediaManagerData => 'Media manager data of the files',
            self::MediaServerData => 'Media server data of the files',
            self::TaskHistory => NameMark::fromStars('Task history of the files, and with it *Undo Rename* and the undo of track edits'),
            self::HandledFiles => 'The record of which tasks already handled each file, so they handle it again',
            self::NewSubtitles => NameMark::fromStars('The rows of those subtitles on the *New Subtitles* page'),
            self::Titles => 'Titles, seasons, episodes, and cast that no other file uses',
            self::TitleSources => 'What media managers, media servers, metadata providers, and NFO files said about those titles',
            self::Tags => 'The tags on those titles, including the ones you added',
            self::Choices => 'Your choices for those titles, such as metadata matches, episode orders, kept folder names, and the subtitles you checked for sync',
            self::WaitingChanges => 'Tag and folder changes of those titles that still wait to be sent to your apps',
            self::FirstScan => 'The record of the first scan, so scheduled tasks wait until the next scan finishes',
        };
    }

    public function writes(): array
    {
        return match ($this) {
            self::FileRecords => ['media_file_checksums', 'media_file_events', 'media_file_first_mtimes', 'media_file_snapshots', 'media_file_unmonitored_items', 'media_files', 'media_item_live_files', 'media_item_live_files.live_files'],
            self::MediaInfo => ['mediainfo_audio_tracks', 'mediainfo_general_tracks', 'mediainfo_music_tags', 'mediainfo_text_tracks', 'mediainfo_track_figures', 'mediainfo_video_tracks'],
            self::ReleaseDetails => ['media_file_releases'],
            self::MediaManagerData => ['mediamanager_file_custom_formats', 'mediamanager_files'],
            self::MediaServerData => ['media_file_server_added_dates', 'mediaserver_files'],
            self::TaskHistory => ['runtime.job_listed_files', 'runtime.job_files', 'task_track_reverts'],
            self::HandledFiles => ['task_processed_files'],
            self::NewSubtitles => ['media_new_subtitles'],
            self::Titles => ['media_entries', 'media_entry_items', 'media_entry_item_spans', 'media_entry_people', 'media_items', 'media_title_extras', 'media_title_details', 'media_title_names', 'media_title_people', 'media_title_provider_years', 'media_title_provider_years.year', 'media_titles', 'media_volumes', 'people', 'plexmatch_files.media_title_id'],
            self::TitleSources => [
                'mediamanager_entries', 'mediamanager_released_titles', 'mediamanager_title_absences', 'mediamanager_titles', 'mediamanager_volumes',
                'media_title_id_conflicts', 'mediaserver_entries', 'mediaserver_entry_nfo_echoes', 'mediaserver_titles', 'mediaserver_title_nfo_echoes', 'mediaserver_volumes', 'mediaserver_volume_nfo_echoes',
                'metadataprovider_entries', 'metadataprovider_entry_matches', 'metadataprovider_episode_map_titles', 'metadataprovider_episode_orders', 'metadataprovider_titles', 'metadataprovider_volumes',
                'metadataprovider_title_keywords', 'metadataprovider_title_companies', 'metadataprovider_title_ratings', 'metadataprovider_title_lists',
                'metadataprovider_releases', 'metadataprovider_trailers', 'metadataprovider_awards', 'metadataprovider_inspirations', 'metadataprovider_links',
                'nfo_entries', 'nfo_files', 'nfo_titles', 'nfo_volumes',
            ],
            self::Tags => ['media_title_tags', 'title_tag_removals', 'runtime.title_tag_changes'],
            self::Choices => ['media_title_metadata_choices', 'metadataprovider_title_choices', 'media_title_split_choices', 'media_title_events', 'tag_definition_titles', 'tag_mapping_exclusions', 'media_title_folder_choices', 'media_subtitle_checks', 'media_new_subtitles.media_subtitle_check_id'],
            self::WaitingChanges => ['scan_owed_work_items', 'tag_mapping_titles', 'tag_connection_items'],
            self::FirstScan => ['library_paths.first_scanned_at', 'library_paths.first_scan_started_at'],
        };
    }
}
