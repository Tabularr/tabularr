<?php

declare(strict_types=1);

namespace App\Library\Paths;

use App\Config\LibraryPathMatcher;
use App\Config\LibraryPathSpelling;
use App\Config\Model\Library;
use App\Core\Utils\PathNormalizer;

/**
 * Where a linked folder's target is indexed, for the scan walk and the untracked file count.
 *
 * A target inside a library or work folder is indexed under that library's path, so neither
 * enters a link to it. A configured root that is itself a link holds what lies below its target.
 * See docs/LIBRARY_SCAN_CONTRACT.md "A linked folder is walked under one path". One instance
 * serves one walk.
 */
final class LinkedFolderTargets
{
    /**
     * Each configured root that resolves to another path, mapped to that path, or null before a
     * link asks.
     *
     * @var array<string, string>|null
     */
    private ?array $linkedRoots = null;

    /** @param list<Library> $libraries */
    public function __construct(private readonly array $libraries) {}

    /**
     * Whether `realpath()` answered the link's own path, as over an SMB share, where it does not
     * resolve a link. Nothing then says where the link leads.
     */
    public static function isUnresolved(string $link, string $target): bool
    {
        return PathNormalizer::equalsOnDisk(PathNormalizer::normalize($target), PathNormalizer::normalize($link));
    }

    /** Whether `$directory` is a configured root of a library or work folder. */
    public function isConfiguredRoot(string $directory): bool
    {
        foreach ($this->libraries as $library) {
            foreach ($library->paths as $libraryPath) {
                if (PathNormalizer::equalsOnDisk(PathNormalizer::normalize($libraryPath->path), $directory)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The path a library indexes `$target` under, or null when no library or work folder holds it. */
    public function libraryPathOf(string $target): ?string
    {
        $target = PathNormalizer::normalize($target);
        if (LibraryPathMatcher::match($this->libraries, $target) !== null) {
            return LibraryPathSpelling::respell($this->libraries, $target);
        }

        foreach ($this->linkedRoots() as $configured => $real) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($real, $target)) {
                return $configured . substr($target, strlen($real));
            }
        }

        return null;
    }

    /**
     * Each configured root that resolves to another path, mapped to that path. It is read once
     * and only when a link asks, because a `realpath()` of every library root costs a round trip
     * to each share.
     *
     * @return array<string, string>
     */
    private function linkedRoots(): array
    {
        if ($this->linkedRoots !== null) {
            return $this->linkedRoots;
        }

        $roots = [];
        foreach ($this->libraries as $library) {
            foreach ($library->paths as $libraryPath) {
                $configured = PathNormalizer::normalize($libraryPath->path);
                $real = PathNormalizer::realpathAnyLength($configured);
                if ($configured !== '' && $real !== false && !PathNormalizer::equalsOnDisk(PathNormalizer::normalize($real), $configured)) {
                    $roots[$configured] = PathNormalizer::normalize($real);
                }
            }
        }

        return $this->linkedRoots = $roots;
    }
}
