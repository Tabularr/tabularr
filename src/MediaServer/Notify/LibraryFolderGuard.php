<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Core\Logging\LogText;
use App\Core\Utils\PathNormalizer;

/**
 * Keeps a media server from being asked to read a whole library when Tabularr changed a part of it.
 *
 * A forced refresh of a library's own folder, or of a folder that holds one, reads every item of the
 * library again, and a plain scan of one walks the whole library, so Tabularr never sends the first
 * and sends the second only for a rescan a person asked for. The folders are the ones the server
 * lists for its libraries, and a path is compared with them as the server names it, after the path
 * mappings, in any letter case on a Windows server and with or without a trailing slash. The folder
 * of any library on the server counts, because a refresh in one library of a folder that is another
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
    public static function sends(bool $force, MediaServerSender $sender): bool
    {
        return !$force && $sender->byPerson();
    }

    /**
     * The line that says a request was left out, with the path, the kind of request, and the work
     * that asked for it.
     */
    public static function leftOut(string $serverName, string $path, bool $force, MediaServerSender $sender): string
    {
        return sprintf(
            "%s was not asked %s %s, because that folder is a library's folder or holds one, so the whole library would be %s. The request came from %s.",
            LogText::name($serverName),
            $force ? 'for a full refresh of' : 'to scan',
            LogText::path($path),
            $force ? 'read again' : 'scanned',
            $sender->words(),
        );
    }

    private static function slashes(string $path): string
    {
        return PathNormalizer::toUnix(rtrim($path, '/\\'));
    }
}
