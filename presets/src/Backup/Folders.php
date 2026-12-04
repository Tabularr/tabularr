<?php

declare(strict_types=1);

namespace PresetSite\Backup;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The folders the copies are in.
 */
final class Folders
{
    /**
     * The names in a folder that have a form, the oldest first, since each holds its day.
     *
     * @return list<string>
     */
    public static function names(string $folder, string $pattern): array
    {
        $names = array_values(array_filter(is_dir($folder) ? scandir($folder) ?: [] : [], static fn(string $name): bool => preg_match($pattern, $name) === 1));
        sort($names);

        return $names;
    }

    public static function make(string $folder): bool
    {
        return is_dir($folder) || mkdir($folder, 0o700, true);
    }

    /** Writes a file that nobody else on the host may read. */
    public static function put(string $file, string $text): bool
    {
        return self::make(dirname($file)) && file_put_contents($file, $text) === strlen($text) && chmod($file, 0o600);
    }

    /** Deletes what a run that did not end left half written, and nothing else that ends so. */
    public static function removeParts(string $folder): void
    {
        foreach (self::names($folder, '~^presets-\d{4}-\d{2}-\d{2}(?:\.sql\.gz)?\.part$~D') as $name) {
            self::remove($folder . '/' . $name);
        }
    }

    /** Deletes a file, or a folder with everything in it. */
    public static function remove(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            unlink($path);
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            if ($file instanceof SplFileInfo) {
                $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($path);
    }
}
