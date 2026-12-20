<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Core\Utils\NameMark;

/**
 * What came of asking one media server for a library scan of one title's folder, as
 * {@see MediaServerNotifier::askToScanTitles()} answers it, so work that waits for the server to read
 * a change waits only where the server was asked, or could not be reached when it was to be asked.
 */
enum LibraryScanAnswer
{
    /** The server took the request, or takes it at the end of the run. */
    case Sent;

    /** The server could not be reached, so whether it would read the folder is not known. */
    case ServerAway;

    /** The connection is gone or turned off. */
    case ConnectionOff;

    /** The connection's Scan Requests choice is Off. */
    case ScanRequestsOff;

    /** The library path that holds the title does not name the server, or no library path holds it. */
    case NotOnLibraryPath;

    /** The title's folder is no longer on the disk. */
    case FolderGone;

    /**
     * {@see LibraryFolderGuard} left the request out, because a folder of the same library lies inside
     * the title's folder, as in a Plex library with one folder inside another.
     */
    case HoldsLibraryFolder;

    /** No library of the server holds the folder. */
    case NoLibrary;

    /** The server answered the request with an error. */
    case Refused;

    /** Whether the server may still read the change, so there is something to wait for. */
    public function isAwaited(): bool
    {
        return $this === self::Sent || $this === self::ServerAway;
    }

    /** Why the server reads nothing on its own, as the part of a sentence after "because". */
    public function reason(): string
    {
        return match ($this) {
            self::Sent             => 'it has not read them yet',
            self::ServerAway       => 'it could not be reached',
            self::ConnectionOff    => 'its connection is turned off',
            self::ScanRequestsOff  => NameMark::fromStars('*Scan Requests* is set to *Off* in its connection'),
            self::NotOnLibraryPath => 'the library path that holds the folder does not use that media server',
            self::FolderGone       => 'the folder is no longer there',
            self::HoldsLibraryFolder => 'another folder of the same library lies inside the series folder, and Tabularr does not ask for a library scan of such a folder',
            self::NoLibrary        => 'none of its libraries holds the folder',
            self::Refused          => 'it refused the library scan that Tabularr asked for',
        };
    }
}
