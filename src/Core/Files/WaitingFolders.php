<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * The folders a file waits in, a `.tmp/` folder or a folder that ends in `.trading-names`, and the
 * empty `.ignore` file in each, which keeps the files in it out of Emby on Windows.
 *
 * Emby on Linux leaves out a folder whose name starts with a dot, but Emby on Windows reads such a
 * folder and every file in it as any other, the Hidden attribute of Windows included, so it lists a
 * file that waits in Staged Files after a library scan of the title's folder. An `.ignore` file in
 * the folder keeps it out, and Jellyfin reads the same file. Where Emby runs counts, not where
 * Tabularr runs, because a Tabularr on Linux can write to a share that Emby on Windows reads, so the
 * file goes into every such folder on every system. docs/MEDIA_SERVERS.md "What each app reads in a
 * hidden folder" has the measurements.
 *
 * {@see FileTransfer::markWaitingFolder()} writes the file and
 * {@see FileTransfer::removeEmptyWaitingFolder()} takes it with its folder, because the file is
 * Tabularr's own, so a folder whose only entry is the file counts as empty.
 */
final class WaitingFolders
{
    /** The name of the file that keeps a folder out of Emby and Jellyfin. */
    public const string IGNORE_FILE = '.ignore';

    /** True when the folder's own name is `.tmp` or the name of a folder files wait in while they trade names. */
    public static function isWaitingFolder(string $directory): bool
    {
        $name = basename(strtr(rtrim($directory, '/\\'), '\\', '/'));

        return $name === TempDirectoryNames::OUTPUT
            || preg_match('/^\.(?=[0-9]*[a-f])[0-9a-f]{8}' . preg_quote(TempDirectoryNames::TRADING_NAMES_SUFFIX, '/') . '$/', $name) === 1;
    }

    /**
     * True when the folder's entries, as a listing gives them, are its `.ignore` file and nothing
     * else, or nothing at all.
     *
     * @param list<string> $entries
     */
    public static function holdsNothingElse(array $entries): bool
    {
        return array_all($entries, static fn(string $name): bool => $name === '.' || $name === '..' || $name === self::IGNORE_FILE);
    }
}
