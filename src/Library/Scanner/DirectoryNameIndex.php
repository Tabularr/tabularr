<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Files\FolderListing;
use App\Core\Utils\PathNormalizer;

/**
 * Whether a stored path's spelling is still the one its directories list.
 *
 * A case-folding mount answers `file_exists()`, `is_file()` and `stat()` from whichever file
 * it finds, so every one of them says yes to a spelling that is no longer on disk. A listing
 * is the only witness a case-only rename leaves, and it is a witness at every level: renaming
 * a folder changes the spelling of every path beneath it while each basename stays as it was.
 * The mount decides what a listing holds, so nothing here asks `HostPlatform`.
 *
 * Each listing is read once and held for the pass, so a folder of a thousand files costs two
 * reads, its own and its parent's.
 */
final class DirectoryNameIndex
{
    /** @var array<string, array<string, true>|null> */
    private array $names = [];

    /**
     * Whether the stored path's spelling vanished, judged against the file the walk found.
     *
     * The first component where the two differ decides the whole path: a parent that no longer
     * lists the stored spelling has lost it, as a case-only rename leaves it, and a parent that
     * still lists it holds an entry that exists in its own right. Components below the first
     * divergence are not asked about, because they hang off an answer that is already given, and
     * components above it are spelled identically in both paths.
     *
     * Two paths of different lengths get no listing read, and the stored spelling counts as there.
     */
    public function omits(string $storedPath, string $scannedPath): bool
    {
        $stored = self::componentsOf($storedPath);
        $scanned = self::componentsOf($scannedPath);
        if (count($stored) !== count($scanned)) {
            return false;
        }

        foreach ($stored as $depth => $component) {
            if ($component === $scanned[$depth]) {
                continue;
            }

            // A first component that differs is a drive letter or a UNC host, which no
            // directory lists and which nothing here is entitled to judge.
            if ($depth === 0) {
                return false;
            }

            return $this->lacks(self::parentOf($stored, $depth), $component);
        }

        return false;
    }

    /**
     * Whether any component of a stored path is missing from its parent's listing.
     *
     * The missing phase holds a stored path and no file on disk to compare it against, so it
     * has no divergence to aim at and asks every component instead. It stops at the walked
     * root, because a root's spelling comes from the library configuration rather than from
     * the disk, which is the rule {@see \App\Config\LibraryPathSpelling} states and
     * {@see ScanScopeResolver} applies: configured casing down to the root, the filesystem's
     * own casing below it.
     *
     * A path no root covers falls back to its own directory, so the file's own name is still
     * asked about. That is the narrower question rather than no question at all.
     *
     * @param list<string> $roots The spellings the walk used, from `ScanStats::getWalkedRoots()`.
     */
    public function omitsUnder(string $path, array $roots): bool
    {
        $floor = self::deepestRootCovering($path, $roots) ?? dirname($path);
        $components = self::componentsOf($path);
        $total = count($components);

        for ($depth = count(self::componentsOf($floor)); $depth < $total; $depth++) {
            if ($this->lacks(self::parentOf($components, $depth), $components[$depth])) {
                return true;
            }
        }

        return false;
    }

    /** Drops every held listing, which the scan does at the start of a pass. */
    public function forgetAll(): void
    {
        $this->names = [];
    }

    /**
     * Whether a directory was read and does not list this name.
     *
     * A directory that cannot be read lacks nothing. Both callers then do what they would have
     * done without a listing: the classifier registers the file as new, and the missing phase
     * leaves the row standing.
     */
    private function lacks(string $directory, string $name): bool
    {
        if (!array_key_exists($directory, $this->names)) {
            $this->names[$directory] = self::read($directory);
        }

        $names = $this->names[$directory];

        return $names !== null && !isset($names[$name]);
    }

    /** @return list<string> */
    private static function componentsOf(string $path): array
    {
        return explode('/', PathNormalizer::normalize($path));
    }

    /**
     * The directory holding the component at this depth.
     *
     * A drive root joins back to `C:`, which names the current directory on that drive rather
     * than its root, so the separator is put back on any parent that lost it.
     *
     * @param list<string> $components
     */
    private static function parentOf(array $components, int $depth): string
    {
        $parent = implode('/', array_slice($components, 0, $depth));

        return str_contains($parent, '/') ? $parent : $parent . '/';
    }

    /**
     * The longest root this path sits under, byte for byte, or null when none does.
     *
     * @param list<string> $roots
     */
    private static function deepestRootCovering(string $path, array $roots): ?string
    {
        $needle = PathNormalizer::normalize($path);
        $deepest = null;
        foreach ($roots as $candidate) {
            $root = PathNormalizer::normalize($candidate);
            if ($root === '' || !str_starts_with($needle, $root . '/')) {
                continue;
            }
            if ($deepest === null || strlen($root) > strlen($deepest)) {
                $deepest = $root;
            }
        }

        return $deepest;
    }

    /** @return array<string, true>|null  Null when the directory cannot be read. */
    private static function read(string $directory): ?array
    {
        $entries = @FolderListing::scan($directory);
        if ($entries === false) {
            return null;
        }

        $names = [];
        foreach ($entries as $entry) {
            $names[$entry] = true;
        }

        return $names;
    }
}
