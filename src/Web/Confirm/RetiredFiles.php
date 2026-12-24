<?php

declare(strict_types=1);

namespace App\Web\Confirm;

use App\Core\Utils\NameMark;

/** What the next scan takes from the files a new exclusion covers, as its dialog lists it. */
enum RetiredFiles implements Consequence
{
    case TableRows;
    case MediaInfo;
    case ReleaseDetails;
    case AppData;

    public function text(): string
    {
        return match ($this) {
            self::TableRows => NameMark::fromStars('The files from the *Media Table*'),
            self::MediaInfo => 'Their MediaInfo data',
            self::ReleaseDetails => 'Their release details, except the ones you edited',
            self::AppData => 'What media managers and media servers reported about them',
        };
    }

    public function writes(): array
    {
        return match ($this) {
            self::TableRows => ['media_file_first_mtimes', 'media_item_live_files', 'media_item_live_files.live_files', 'media_files.deleted_at', 'media_files.deleted_reason'],
            self::MediaInfo => ['mediainfo_audio_tracks', 'mediainfo_general_tracks', 'mediainfo_music_tags', 'mediainfo_text_tracks', 'mediainfo_track_figures', 'mediainfo_video_tracks'],
            self::ReleaseDetails => ['media_file_releases'],
            self::AppData => ['media_file_server_added_dates', 'mediamanager_file_custom_formats', 'mediamanager_files', 'mediaserver_files'],
        };
    }
}
