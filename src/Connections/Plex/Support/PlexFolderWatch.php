<?php

declare(strict_types=1);

namespace App\Connections\Plex\Support;

use App\Connections\Registry\FolderWatchStatus;
use App\Core\Utils\Cast;

/** Maps the Plex preference that enables filesystem monitoring. */
final class PlexFolderWatch
{
    public static function fromSettings(mixed $settings): FolderWatchStatus
    {
        if (!is_array($settings)) {
            return FolderWatchStatus::Unknown;
        }
        foreach ($settings as $setting) {
            if (!is_array($setting) || ($setting['id'] ?? '') !== 'FSEventLibraryUpdatesEnabled') {
                continue;
            }
            if (!array_key_exists('value', $setting)) {
                return FolderWatchStatus::Unknown;
            }
            return match (Cast::toBoolOrNull($setting['value'])) {
                true => FolderWatchStatus::Yes,
                false => FolderWatchStatus::No,
                null => FolderWatchStatus::Unknown,
            };
        }
        return FolderWatchStatus::Unknown;
    }
}
