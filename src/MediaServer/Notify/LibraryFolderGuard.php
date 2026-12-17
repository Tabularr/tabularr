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
 * mappings, in any letter case on a Windows server and with or without a trailing slash. The folder
 * of any library on the server counts, because a library scan in one library of a folder that is another
 * library's folder reads all of that library's files.
 */
final class LibraryFolderGuard
{
    private function __construct() {}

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
