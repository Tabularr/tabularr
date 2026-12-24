<?php

declare(strict_types=1);

namespace App\Web\Confirm;

use App\Core\Utils\NameMark;

/** What deleting a library or a library path takes, as its dialog lists it. */
enum RemovedLibraryData implements Consequence
{
    case Settings;
    case TableRows;
    case MediaInfo;
    case ReleaseDetails;
    case AppData;

    public function text(): string
    {
        return match ($this) {
            self::Settings => 'Its settings, such as its media manager and media servers',
            self::TableRows => NameMark::fromStars('Its files from the *Media Table*'),
            self::MediaInfo => 'The MediaInfo data of those files',
            self::ReleaseDetails => 'Their release details, except the ones you edited',
            self::AppData => 'What media managers and media servers reported about those files',
        };
    }

    public function writes(): array
    {
        return match ($this) {
            self::Settings => ['libraries.deleted_at', 'library_paths.deleted_at'],
            self::TableRows => ['media_file_first_mtimes', 'media_item_live_files', 'media_item_live_files.live_files', 'media_files.deleted_at', 'media_files.deleted_reason'],
            self::MediaInfo => ['mediainfo_audio_tracks', 'mediainfo_general_tracks', 'mediainfo_music_tags', 'mediainfo_text_tracks', 'mediainfo_track_figures', 'mediainfo_video_tracks'],
            self::ReleaseDetails => ['media_file_releases'],
            self::AppData => ['media_file_server_added_dates', 'mediamanager_file_custom_formats', 'mediamanager_files', 'mediaserver_files'],
        };
    }
}
