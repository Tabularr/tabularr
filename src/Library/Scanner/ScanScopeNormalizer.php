<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\LibraryPathSpelling;
use App\Config\Model\Library;
use App\Core\Utils\PathNormalizer;

/**
 * Normalizes the raw directory and file scope entries a scan works from into canonical
 * filesystem paths.
 *
 * The scan reads its scope from Config and needs it normalized in several places: to seed the
 * live-path snapshot, to compute the regenerable-data cleanup scope, and to derive the Servarr
 * sync directories. This class is the single source of truth for that transform.
 *
 * A directory is resolved through {@see PathNormalizer::resolveReal()} when it exists on disk,
 * and the answer goes through {@see PathNormalizer::normalize()} either way. A file is treated
 * the same, without the trailing-separator strip, because a file path never ends in one. The
 * results are de-duplicated in order.
 *
 * An entry below a link to outside every library keeps the link's spelling, through
 * {@see LibraryPathSpelling::resolvedKeepingLinks()}, because the walk stores its files there.
 *
 * The resolve goes through `resolveReal()` rather than plain `realpath()`, and the answer is
 * normalized rather than left native, for one reason: every scope entry here is later compared
 * against stored paths, in the live-file snapshot, the dedupe-in-scope query and the cleanup
 * scope, which carry the casing config uses and the one separator convention storage has. See
 * {@see PathNormalizer::normalize()}. Letting `realpath()` re-case the scope makes those
 * comparisons miss with no symptom, and leaving the separators native makes them miss on
 * Windows the moment a resolved root ends in a backslash. See `resolveReal()` and
 * docs/PATHS.md "The stored form".
 */
final class ScanScopeNormalizer
{
    /**
     * @param list<Library> $libraries
     * @param string[] $directories
     * @return list<string>
     */
    public static function normalizeDirectories(array $libraries, array $directories): array
    {
        $resolved = [];
        foreach ($directories as $directory) {
            $resolved[] = self::normalizeDirectory($libraries, $directory);
        }
        return array_values(array_unique($resolved));
    }

    /**
     * @param list<Library> $libraries
     * @param string[] $files
     * @return list<string>
     */
    public static function normalizeFiles(array $libraries, array $files): array
    {
        $resolved = [];
        foreach ($files as $file) {
            $resolved[] = self::normalizeFile($libraries, $file);
        }
        return array_values(array_unique($resolved));
    }

    /** @param list<Library> $libraries */
    public static function normalizeDirectory(array $libraries, string $directory): string
    {
        $real = PathNormalizer::resolveReal($directory);

        return $real !== false
            ? LibraryPathSpelling::resolvedKeepingLinks($libraries, $directory, $real)
            : PathNormalizer::normalize($directory);
    }

    /** @param list<Library> $libraries */
    public static function normalizeFile(array $libraries, string $file): string
    {
        $real = PathNormalizer::resolveReal($file);
        if ($real !== false) {
            return LibraryPathSpelling::resolvedKeepingLinks($libraries, $file, $real);
        }

        // No stripTrailingSlash, because normalize() drops one and a file path has none to
        // drop. toUnix() is the whole transform an unresolved entry needs, and a name that
        // ends in a space keeps it.
        return PathNormalizer::toUnix($file);
    }
}
