<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Platform\HostPlatform;
use App\Core\Process\WindowsLongPath;

/**
 * The questions {@see UnreachableRootGuard} asks the disk, answered the same way in a request
 * and in `bin/disk-answer.php`, the child that asks a share for a request.
 *
 * It depends on nothing but {@see WindowsLongPath}, which the child loads beside it, because the
 * child runs it with no ini and no autoloader so it starts in a few tens of milliseconds. Each path arrives in the spelling PHP opens, so a share path
 * past MAX_PATH is already in its device form.
 */
final class DiskOps
{
    /** Whether the path is a regular file. */
    public const string IS_FILE = 'is_file';

    /** Whether the path is a folder. */
    public const string IS_DIR = 'is_dir';

    /** `type` (file, dir or other), `size` and `mtime`, or false when nothing is there. */
    public const string STAT = 'stat';

    /** `device:inode`, an empty string where the filesystem numbers no files, or false when nothing is there. */
    public const string IDENTITY = 'identity';

    /** The folder's entry names, without `.` and `..`, or false when it cannot be listed. */
    public const string LIST = 'list';

    /** Whether the folder lists at least one entry, false for one that is empty or cannot be listed. */
    public const string HOLDS_ENTRIES = 'holds_entries';

    /** Whether a folder above the path refuses this account, so a file there would answer as a missing one does. */
    public const string CLOSED_ABOVE = 'closed_above';

    /** The first `limit` bytes of the file, or false when it cannot be read. */
    public const string READ = 'read';

    /** The real path, or false. */
    public const string REALPATH = 'realpath';

    /** The final path Windows opens, by {@see finalPath()}. Asked on Windows alone. */
    public const string FINAL_PATH = 'final_path';

    /** Whether the path is readable. */
    public const string READABLE = 'readable';

    /** Whether the path is a symbolic link. */
    public const string IS_LINK = 'is_link';

    /** The free bytes on the path's filesystem, or false. */
    public const string FREE = 'free';

    /**
     * `files` beneath the folder and whether the count is `complete`, or false when the folder
     * cannot be listed. `limit` is how long it may count, in milliseconds.
     */
    public const string COUNT = 'count';

    /** How many links {@see finalPath()} follows before it names nothing, as Windows stops at 63. */
    private const int MAX_LINK_HOPS = 63;

    /** Every question, for the child to refuse anything else. */
    public const array ALL = [self::IS_FILE, self::IS_DIR, self::STAT, self::IDENTITY, self::LIST, self::HOLDS_ENTRIES, self::CLOSED_ABOVE, self::READ, self::REALPATH, self::FINAL_PATH, self::READABLE, self::IS_LINK, self::FREE, self::COUNT];

    private function __construct() {}

    /**
     * The answer to one question about `$path`. `$limit` is the byte limit of a read and the time limit of a count.
     *
     * A path that holds a NUL byte names no file, so every question about it has the answer a
     * missing path gets, false, without asking the disk, which PHP refuses with a `ValueError`.
     * It is {@see \App\Core\Utils\PathNormalizer::holdsNulByte()} written out, because the child
     * loads no class but this one and {@see WindowsLongPath}.
     */
    public static function answer(string $op, string $path, int $limit = 0): mixed
    {
        if (str_contains($path, "\0")) {
            return false;
        }
        clearstatcache(true, $path);

        return match ($op) {
            self::IS_FILE => is_file($path),
            self::IS_DIR => is_dir($path),
            self::STAT => self::stat($path),
            self::IDENTITY => self::identity($path),
            self::LIST => self::listFolder($path),
            self::HOLDS_ENTRIES => FolderListing::holdsEntries($path),
            self::CLOSED_ABOVE => self::closedAbove($path),
            self::READ => @file_get_contents($path, false, null, 0, max(0, $limit)),
            self::REALPATH => realpath($path),
            self::FINAL_PATH => self::finalPath($path),
            self::READABLE => is_readable($path),
            self::IS_LINK => is_link($path),
            self::FREE => @disk_free_space($path),
            self::COUNT => self::countFiles($path, $limit),
            default => false,
        };
    }

    /**
     * The final path Windows opens for `$path`, or false when it names none.
     *
     * On Windows `readlink()` answers the final path for a path that is not itself a symbolic
     * link, with every link in its folders resolved. For a symbolic link it answers only the
     * link's own target, so the answer is asked again until a path names itself. A target held
     * as `\??\` is read as `\\?\`, a relative one from the link's folder, and a loop of links
     * names nothing. docs/PATHS.md "Where a link lands" holds the rule.
     */
    public static function finalPath(string $path): string|false
    {
        for ($hop = 0; $hop < self::MAX_LINK_HOPS; $hop++) {
            $answer = @readlink(WindowsLongPath::forPhp($path, true));
            if (!is_string($answer) || $answer === '') {
                return false;
            }
            if (str_starts_with($answer, '\\??\\')) {
                $answer = '\\\\?\\' . substr($answer, 4);
            }
            if (preg_match('#^(?:[A-Za-z]:)?[\\\\/]#', $answer) !== 1) {
                $answer = dirname($path) . '\\' . $answer;
            }
            if (strcasecmp(str_replace('/', '\\', $answer), str_replace('/', '\\', $path)) === 0) {
                return $answer;
            }
            $path = $answer;
        }

        return false;
    }

    /** @return array{type: string, size: int, mtime: int}|false */
    private static function stat(string $path): array|false
    {
        $stat = @stat($path);
        if ($stat === false) {
            return false;
        }
        $type = match ($stat['mode'] & 0170000) {
            0100000 => 'file',
            0040000 => 'dir',
            default => 'other',
        };

        return ['type' => $type, 'size' => (int) $stat['size'], 'mtime' => (int) $stat['mtime']];
    }

    private static function identity(string $path): string|false
    {
        $stat = @stat($path);
        if ($stat === false) {
            return false;
        }

        return $stat['ino'] === 0 ? '' : $stat['dev'] . ':' . $stat['ino'];
    }

    /**
     * How many files lie beneath `$path`, following no symlinks, counted for at most
     * `$milliseconds`. Every entry checks the clock, because each one can cost a slow share a
     * round trip. A folder beneath it that cannot be listed leaves the count incomplete.
     *
     * @return array{files: int, complete: bool}|false
     */
    private static function countFiles(string $path, int $milliseconds): array|false
    {
        $deadline = hrtime(true) + max(0, $milliseconds) * 1_000_000;
        $files = 0;
        $complete = true;
        $opened = false;
        $pending = [$path];
        while (($folder = array_pop($pending)) !== null) {
            $handle = @opendir($folder);
            if ($handle === false) {
                $complete = false;
                continue;
            }
            $opened = true;
            while (($name = FolderListing::read($handle)) !== false) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                if (hrtime(true) > $deadline) {
                    closedir($handle);

                    return ['files' => $files, 'complete' => false];
                }
                $entry = rtrim($folder, '/\\') . DIRECTORY_SEPARATOR . $name;
                if (is_link($entry)) {
                    continue;
                }
                if (is_dir($entry)) {
                    $pending[] = $entry;
                } elseif (is_file($entry)) {
                    $files++;
                }
            }
            closedir($handle);
        }

        return $opened ? ['files' => $files, 'complete' => $complete] : false;
    }

    /**
     * Whether a folder above `$path` refuses this account, as
     * {@see \App\Core\Utils\PathReachability::blockingFolder()} decides it, written out because the
     * child loads neither that class nor what it needs. Through the POSIX extension the refusal
     * itself says so, and without it the deepest folder that is there says so by whether it reads.
     */
    private static function closedAbove(string $path): bool
    {
        if (function_exists('posix_access')) {
            $errno = @posix_access($path, POSIX_F_OK) ? 0 : posix_get_last_error();

            return $errno === 13 || ($errno === 1 && HostPlatform::current() === HostPlatform::MacOs);
        }
        for ($folder = dirname($path); !file_exists($folder); $folder = $above) {
            $above = dirname($folder);
            if ($above === $folder) {
                return false;
            }
        }

        return !is_readable($folder);
    }

    /** @return list<string>|false */
    private static function listFolder(string $path): array|false
    {
        $entries = @FolderListing::scan($path);
        if ($entries === false) {
            return false;
        }

        return array_values(array_filter($entries, static fn(string $entry): bool => $entry !== '.' && $entry !== '..'));
    }
}
