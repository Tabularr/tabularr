<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * The one reader of a file's extension as its format is named, which every reader of what a file
 * is uses: its format, whether it can be edited, played, previewed, compared, or read for
 * MediaInfo, its icon, and its category.
 *
 * Tabularr gives two kinds of file a name that ends after the file's own extension. A file that
 * waits for its place, a staged output among them, ends in {@see TempDirectoryNames::WAITING_ENDING},
 * and a trash copy ends in {@see TrashDirectoryNames::SUFFIX}. Each ending keeps the file out of every
 * app that reads files by their extension, so the extension before it is the one that says what the
 * file is, and a staged output or a trash copy opens as the file it is.
 *
 * A reader that must see the ending itself, such as the library scan's filter, which keeps such a
 * file unread, or a writer that builds a name from a name, reads the name's last extension in its own
 * way, and `FileExtensionMustBeReadThroughItsOwnerRule` keeps such reads to a reasoned allowlist.
 */
final class FileExtension
{
    /**
     * The extension of the file at `$path` without its dot and in the case the name has it: the one
     * before the ending of a waiting name or a trashed name, and the last one of any other name. It
     * is read from the file name alone, so a name that is only an ending names no extension, whatever
     * the folder above it is named.
     */
    public static function of(string $path): string
    {
        $slash = max((int) strrpos($path, '/'), (int) strrpos($path, '\\'));
        $name = self::realName(str_contains($path, '/') || str_contains($path, '\\') ? substr($path, $slash + 1) : $path);

        return $name === '' ? '' : pathinfo($name, PATHINFO_EXTENSION);
    }

    /**
     * `$path` without the ending a waiting name or a trashed name adds, which takes off both when a
     * trash copy is of a file that waited, and `$path` itself when it ends in neither.
     */
    public static function realName(string $path): string
    {
        do {
            $before = $path;
            $path = TempDirectoryNames::withoutWaitingEnding(TrashDirectoryNames::withoutSuffix($path));
        } while ($path !== $before);

        return $path;
    }
}
