<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Core\Logging\LogText;
use App\Core\Utils\PathNormalizer;

/**
 * Keeps a media server from being asked to read a whole library when Tabularr changed a part of it.
 *
 * A library scan of a library's own folder, or of a folder that holds one, walks the whole library,
 * so Tabularr sends one only for a rescan a person asked for, or as the one library scan of a whole
 * library a run sends at its end in place of every change the server reaches only through its whole
 * library, which the notify client of the server holds for the end of the run. Tabularr sends no
 * forced request and no metadata refresh of a library at all. The folders are the ones the server
 * lists for its libraries, and a path is compared with them as the server names it, after the path
 * mappings, in any letter case on a Windows server and with or without a trailing slash. A server
 * that reads a library scan in the library it is sent to, as Plex does, judges each request by that
 * library's own folders alone, because a library scan of a folder that is or holds another library's
 * folder reads the library it is sent to and not the other library (Plex 1.43.6, 2026-12-20).
 *
 * A server that reads a path in whichever library holds it, as Jellyfin and Emby do, leaves out a
 * path that is a library's own folder, unless the path is or lies in one title's folder and another
 * library holds it, and a path that holds a library's folder only where no library holds the path. A
 * folder of one title is read as that title's files alone whether another library's folder lies
 * inside it or is the folder itself, as a library over one series' folder or over one of its seasons
 * is (Jellyfin 10.11.11 and Emby 4.9.5, lab guests 1572 and 1580, 2026-12-20).
 */
final class LibraryFolderGuard
{
    private function __construct() {}

    /** Whether the path is the folder of a title, which `$title` names or leaves out, as the server names both. */
    public static function isTitleFolder(string $path, ?string $title): bool
    {
        return $title !== null && self::isFolder($path, $title);
    }

    /** Whether the path is the folder of a title or lies in it, so what it holds belongs to that title alone. */
    public static function isOfTitle(string $path, ?string $title): bool
    {
        return $title !== null && (self::isFolder($path, $title) || self::holds($title, $path));
    }

    /**
     * The library folder the path is or holds, as the server names it, or null when every library
     * folder that holds the path holds it below itself.
     *
     * @param list<string> $libraryFolders
     */
    public static function folderAt(string $path, array $libraryFolders): ?string
    {
        $asked = self::slashes($path);
        foreach ($libraryFolders as $folder) {
            if (PathNormalizer::isUnderRemoteRoot(self::slashes($folder), $asked)) {
                return $folder;
            }
        }

        return null;
    }

    /**
     * The library folders the path lies inside, below the path itself, as the server names them,
     * which a library scan of the path does not read whole.
     *
     * @param list<string> $libraryFolders
     * @return list<string>
     */
    public static function foldersInside(string $path, array $libraryFolders): array
    {
        return array_values(array_filter(
            $libraryFolders,
            static fn(string $folder): bool => self::holds($path, $folder),
        ));
    }

    /**
     * The library folder the path is, as the server names it, or else, when no library folder holds
     * the path, a library folder the path holds, which is what a server that reads a path in whichever
     * library holds it would scan whole. Null when the path is no library's folder and some library
     * holds it, as a title folder does, whatever library folder lies inside it. A folder of one title
     * that is one library's own folder is null too where another library holds it, because the server
     * reads that one title there.
     *
     * @param list<string> $libraryFolders
     * @param bool $isOfTitle Whether the path is the folder of a title or lies in it, as the app's library names it.
     */
    public static function wholeLibraryAt(string $path, array $libraryFolders, bool $isOfTitle = false): ?string
    {
        $isHeld = array_any($libraryFolders, static fn(string $folder): bool => self::holds($folder, $path));
        $own = array_find($libraryFolders, static fn(string $folder): bool => self::isFolder($path, $folder));
        if ($own !== null && !($isOfTitle && $isHeld)) {
            return $own;
        }

        return $isHeld ? null : self::folderAt($path, $libraryFolders);
    }

    /** Whether the path lies inside the library folder, below the folder itself. */
    public static function holds(string $libraryFolder, string $path): bool
    {
        return PathNormalizer::isUnderRemoteRoot(self::slashes($path), self::slashes($libraryFolder)) && !self::isFolder($path, $libraryFolder);
    }

    /** Whether the path is the library folder, as the server names it. */
    public static function isFolder(string $path, string $libraryFolder): bool
    {
        $asked = self::slashes($path);
        $folder = self::slashes($libraryFolder);

        return PathNormalizer::isUnderRemoteRoot($asked, $folder) && PathNormalizer::isUnderRemoteRoot($folder, $asked);
    }

    /** Whether a request for a path that is or holds a library folder is sent. */
    public static function sends(MediaServerSender $sender): bool
    {
        return $sender->byPerson();
    }

    /**
     * The line that says a request was left out, with the path, the kind of request, and the work
     * that asked for it.
     */
    public static function leftOut(string $serverName, string $path, MediaServerSender $sender): string
    {
        return sprintf(
            "%s was not asked to scan %s, because that folder is a library's folder or holds one, so the whole library would be scanned. The request came from %s.",
            LogText::name($serverName),
            LogText::path($path),
            $sender->words(),
        );
    }

    private static function slashes(string $path): string
    {
        return PathNormalizer::toUnix(rtrim($path, '/\\'));
    }
}
