<?php

declare(strict_types=1);

namespace App\MediaServer\Support;

use App\Config\SettingsRegistry;

/**
 * Whether a file reached its folder after a media server last looked at the library, which
 * the first-fill rule and the artist-scoped music pass ask the same way.
 *
 * The scan time is what {@see \App\MediaServer\Sync\MediaServerSyncAdapter::libraryScannedThrough()}
 * gives. Jellyfin's and Emby's time is the newest file's own mtime, so it shares the file's
 * clock, but Plex's `scannedAt` is Plex's clock, and a file system that stores local time can
 * slip a whole hour. A file therefore counts as newer when its mtime is newer than the scan
 * time less {@see SettingsRegistry::MEDIASERVER_FIRST_FILL_CLOCK_MARGIN_SECONDS}, an hour,
 * which errs toward waiting for the server. docs/LIBRARY_SCAN_CONTRACT.md "A server that is not
 * watching waits on its library's next scan" states the rule.
 */
final class MediaServerScanTime
{
    /** No scan time answers no, because nothing then says the server has not looked yet. */
    public static function isNewerThanTheScan(int $fileMtime, ?int $scannedThrough): bool
    {
        return $scannedThrough !== null
            && $fileMtime > $scannedThrough - SettingsRegistry::MEDIASERVER_FIRST_FILL_CLOCK_MARGIN_SECONDS;
    }
}
