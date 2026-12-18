<?php

declare(strict_types=1);

namespace Tests\Support\Config;

use App\Config\LibraryPathMatcher;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use Override;

/**
 * A {@see LibraryRegistry} resolving a path against a fixed set of libraries.
 *
 * The match runs through the real {@see LibraryPathMatcher}, so the longest-prefix rule and
 * the separator boundary that keeps `/data/media2` out of `/data/media` are the production
 * ones. Only the config load is replaced, which is why the parent constructor, wanting a
 * cache and a database-backed connection registry, is not run.
 */
final class FixedLibraryRegistry extends LibraryRegistry
{
    /** @param list<Library> $libraries */
    private function __construct(private readonly array $libraries)
    {
        // Parent dependencies are not constructed. Every read that would touch one is
        // overridden below.
    }

    /** @param list<LibraryPath> $paths */
    public static function withPaths(array $paths): self
    {
        return new self([new Library('library', 'Library', '', $paths)]);
    }

    /** One library with a folder of series and a folder of music, so the builders say Season / Disc. */
    public static function withMusic(): self
    {
        return self::withPaths([new LibraryPath('/shows', 'series', 1, null, false), new LibraryPath('/music', 'music', 1, null, false)]);
    }

    /** One library whose only folder holds music, so the builders say Disc and Track. */
    public static function musicOnly(): self
    {
        return self::withPaths([new LibraryPath('/music', 'music', 1, null, false)]);
    }

    /** @param list<Library> $libraries libraries and work folders, in stored order */
    public static function of(array $libraries): self
    {
        return new self($libraries);
    }

    #[Override]
    public function findLibraryPathForPath(string $path): ?LibraryPath
    {
        return LibraryPathMatcher::match($this->getLibraries(), $path);
    }

    /** @return array{Library, LibraryPath}|null */
    #[Override]
    public function findLibraryForPath(string $path): ?array
    {
        $match = LibraryPathMatcher::match($this->libraries, $path);
        foreach ($this->libraries as $library) {
            if ($match !== null && in_array($match, $library->paths, true)) {
                return [$library, $match];
            }
        }

        return null;
    }

    #[Override]
    public function findLibraryOrWorkFolderPathForPath(string $path): ?LibraryPath
    {
        return LibraryPathMatcher::match($this->libraries, $path);
    }

    /** @return array{Library, LibraryPath}|null */
    #[Override]
    public function findLibraryForPath(string $path): ?array
    {
        $match = LibraryPathMatcher::match($this->libraries, $path);
        foreach ($match === null ? [] : $this->libraries as $library) {
            if (in_array($match, $library->paths, true)) {
                return [$library, $match];
            }
        }

        return null;
    }

    /** @return list<Library> */
    #[Override]
    public function getLibraries(): array
    {
        return array_values(array_filter($this->libraries, static fn(Library $library): bool => !$library->isWorkFolder()));
    }

    /** @return list<Library> */
    #[Override]
    public function getWorkFolders(): array
    {
        return array_values(array_filter($this->libraries, static fn(Library $library): bool => $library->isWorkFolder()));
    }

    /** @return list<Library> */
    #[Override]
    public function getLibrariesAndWorkFolders(): array
    {
        return $this->libraries;
    }

    /** Whether a library folder holds music, read from the fixed libraries without the cache. */
    #[Override]
    public function hasMusicLibraries(): bool
    {
        return $this->holds(MediaKind::Music);
    }

    /** Whether a library folder holds series, read from the fixed libraries without the cache. */
    #[Override]
    public function hasSeriesLibraries(): bool
    {
        return $this->holds(MediaKind::Series);
    }

    private function holds(MediaKind $kind): bool
    {
        foreach ($this->getLibraries() as $library) {
            foreach ($library->paths as $path) {
                if ($path->kind() === $kind) {
                    return true;
                }
            }
        }

        return false;
    }
}
