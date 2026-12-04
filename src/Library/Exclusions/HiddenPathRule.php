<?php

declare(strict_types=1);

namespace App\Library\Exclusions;

use App\Config\LibraryPathMatcher;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Core\Utils\PathNormalizer;

/**
 * What "Skip hidden files & folders" hides: a dot name below the library root, except a
 * folder at the title level or a grouping level above it.
 *
 * The rule is Sonarr's and Radarr's, which judge a path below the series or movie folder.
 * Judged on the absolute path, it hid the titles `.hack SIGN` and `...And Justice for All`
 * and every library under a dot folder such as `/home/me/.media`. A dot file at the title
 * level, such as `.DS_Store`, stays hidden. A path no library owns is judged whole.
 */
final class HiddenPathRule
{
    /** The parent directory {@see $lastOwner} answers for. */
    private ?string $lastDirectory = null;

    /** The library path owning {@see $lastDirectory}, or null when none does. */
    private ?LibraryPath $lastOwner = null;

    /** @param iterable<Library> $libraries the libraries and work folders a path may sit in */
    public function __construct(private readonly iterable $libraries) {}

    /** Whether the rule hides this file. */
    public function hidesFile(string $path): bool
    {
        return $this->hides($path, false);
    }

    /** Whether the rule hides this directory, and so everything below it. */
    public function hidesDirectory(string $path): bool
    {
        return $this->hides($path, true);
    }

    private function hides(string $path, bool $isDirectory): bool
    {
        // Almost every path holds no dot name, and this test settles it without a library match.
        if (!str_contains($path, '/.') && !str_contains($path, '\\.')) {
            return false;
        }

        $normalized = PathNormalizer::normalize($path);
        $components = $this->componentsBelowRoot($normalized);
        if ($components === null) {
            return str_contains($normalized, '/.');
        }

        [$names, $titleDepth] = $components;
        $last = count($names) - 1;
        foreach ($names as $index => $name) {
            if (!str_starts_with($name, '.')) {
                continue;
            }
            // A folder down to the title level names a title or a grouping of titles.
            if ($index < $titleDepth && ($isDirectory || $index < $last)) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * The names below the owning library root and how many of them form the title path, or
     * null when no library owns the path or its library path's prefix cannot be cut cleanly.
     *
     * @return array{0: list<string>, 1: int}|null
     */
    private function componentsBelowRoot(string $normalized): ?array
    {
        // Siblings share an owner, and the walk hands them over one folder at a time.
        $directory = dirname($normalized);
        if ($directory !== $this->lastDirectory) {
            $this->lastDirectory = $directory;
            $this->lastOwner = LibraryPathMatcher::match($this->libraries, $directory);
        }
        // A library root itself has no owner above it.
        $owner = $this->lastOwner ?? LibraryPathMatcher::match($this->libraries, $normalized);
        if ($owner === null) {
            return null;
        }

        // The matcher folds case on Windows, so the cut is verified on the unfolded strings.
        $root = rtrim($owner->path, '/');
        $length = strlen($root);
        if (!PathNormalizer::equalsOnDisk(substr($normalized, 0, $length), $root)) {
            return null;
        }
        $layout = $owner->titleFolderLayout();
        if (strlen($normalized) === $length) {
            return [[], $layout->titleComponentCount([])];
        }
        if ($normalized[$length] !== '/') {
            return null;
        }
        $names = explode('/', substr($normalized, $length + 1));

        return [$names, $layout->titleComponentCount($names)];
    }
}
