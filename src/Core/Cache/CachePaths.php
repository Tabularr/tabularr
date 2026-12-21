<?php

declare(strict_types=1);

namespace App\Core\Cache;

use App\Config\AppDataRoot;

/** Builds cache paths only beneath a nonempty application directory. */
final class CachePaths
{
    /** Resolves the data directory or its database fallback before joining the cache name. */
    public static function directory(string $dataDir, string $dbDir, string $name): string
    {
        $baseDir = rtrim($dataDir, '/\\');
        if ($baseDir === '') {
            $baseDir = rtrim($dbDir, '/\\');
        }

        return self::file(self::file($baseDir, AppDataRoot::CACHE_FOLDER), $name);
    }

    /** An empty directory or a filename containing separators disables the path. */
    public static function file(string $directory, string $filename): string
    {
        if ($directory === '' || $filename === '' || strpbrk($filename, '/\\') !== false) {
            return '';
        }

        return $directory . '/' . $filename;
    }

    /** A disabled entry has no temporary filename, even when a caller removes its guard. */
    public static function temporaryFile(string $path, string $suffix): string
    {
        return $path === '' ? '' : $path . '.' . $suffix . '.tmp';
    }
}
