<?php

declare(strict_types=1);

namespace Tests\Support\Deployment;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The folders {@see BuildsTrayProgram} builds `TabularrTray.exe` into, `tabularr-tray-<pid>-<8 hex>`
 * in the temp folder, and the removal of those a killed test process left behind.
 *
 * A test class removes its own folder in `tearDownAfterClass()`, which a process that is killed
 * never reaches, so each build first removes the folders of this name that are older than a day.
 * A day is far longer than any test run, so a folder another run is still using is never one of
 * them, and nothing but a folder of exactly this name is touched.
 */
final class TrayBuildFolders
{
    /** The name {@see BuildsTrayProgram} gives each folder, and the only name this class removes. */
    public const string NAME_PATTERN = '/^tabularr-tray-\d+-[0-9a-f]{8}$/';

    /** How old a folder is before it counts as left behind. */
    public const int STALE_SECONDS = 86_400;

    private function __construct() {}

    /** A new folder's path under `$tempDir`, named by this process and a random part. */
    public static function newPath(string $tempDir): string
    {
        return $tempDir . DIRECTORY_SEPARATOR . 'tabularr-tray-' . getmypid() . '-' . bin2hex(random_bytes(4));
    }

    /**
     * Removes each folder of the tray tests' name in `$tempDir` last changed more than a day
     * before `$now`, with everything in it, and returns the names it removed. A folder it cannot
     * remove whole stays for the next build, because a removal that fails here must not fail a test.
     *
     * @return list<string>
     */
    public static function removeStale(string $tempDir, int $now): array
    {
        $removed = [];
        foreach (@scandir($tempDir) ?: [] as $name) {
            $path = $tempDir . DIRECTORY_SEPARATOR . $name;
            if (preg_match(self::NAME_PATTERN, $name) !== 1 || is_link($path) || !is_dir($path)) {
                continue;
            }
            $changed = @filemtime($path);
            if ($changed === false || $now - $changed <= self::STALE_SECONDS) {
                continue;
            }
            if (self::removeTree($path)) {
                $removed[] = $name;
            }
        }
        sort($removed);

        return $removed;
    }

    /**
     * Removes `$folder` and what it holds. A link inside is removed as a link and never followed,
     * so nothing outside the folder is touched.
     */
    private static function removeTree(string $folder): bool
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var SplFileInfo $entry */
        foreach ($entries as $entry) {
            $path = $entry->getPathname();
            if ($entry->isDir() && !$entry->isLink()) {
                @rmdir($path);
            } elseif (!@unlink($path) && $entry->isLink()) {
                // A directory link on Windows is removed with rmdir(), and unlink() refuses it.
                @rmdir($path);
            }
        }

        return @rmdir($folder);
    }
}
