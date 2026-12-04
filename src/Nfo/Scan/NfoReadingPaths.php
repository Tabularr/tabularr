<?php

declare(strict_types=1);

namespace App\Nfo\Scan;

use App\Config\LibraryPathMatcher;
use App\Config\Model\Library;
use App\Config\Model\MediaKind;

/**
 * Which folders NFO files are read in, for one run, as the library paths say.
 *
 * A scan also notes the files of a library path that holds some Tabularr wrote, because what those give
 * goes once one is gone or somebody changed it. It reads no other file there.
 *
 * It remembers the last folder it was asked about, because a walk asks of a folder's files in a
 * row. It lives as long as one scan or one batch of watcher events.
 */
final class NfoReadingPaths
{
    private ?string $lastFolder = null;

    private ?MediaKind $lastKind = null;

    private ?MediaKind $lastNotedKind = null;

    /**
     * @param list<Library> $libraries
     * @param list<string> $writtenRoots The library paths that read none and hold files Tabularr wrote.
     */
    public function __construct(
        private readonly array $libraries,
        private readonly array $writtenRoots = [],
    ) {}

    /** Whether any library path reads its NFO files, which is asked before any file is. */
    public function any(): bool
    {
        return $this->roots() !== [];
    }

    /** Whether a scan has any file to note. */
    public function anyNoted(): bool
    {
        return $this->writtenRoots !== [] || $this->any();
    }

    /** @return list<string> the library paths a scan notes files in */
    public function notedRoots(): array
    {
        return [...$this->roots(), ...$this->writtenRoots];
    }

    /** @return list<string> the library paths whose NFO files are read */
    public function roots(): array
    {
        $roots = [];
        foreach ($this->libraries as $library) {
            foreach ($library->paths as $path) {
                if ($path->readsNfo()) {
                    $roots[] = $path->path;
                }
            }
        }

        return $roots;
    }

    /** Whether the path names an NFO file in a folder that is read. */
    public function reads(string $path): bool
    {
        return self::isNfo($path) && $this->kindOf(dirname($path)) !== null;
    }

    /** Whether a scan notes the NFO file at the path, read or not. */
    public function notes(string $path): bool
    {
        return self::isNfo($path) && $this->notedKindOf(dirname($path)) !== null;
    }

    /** The kind of the library path holding the folder, or null when its NFO files are not read. */
    public function kindOf(string $folder): ?MediaKind
    {
        $this->match($folder);

        return $this->lastKind;
    }

    /** The kind of the library path holding the folder, or null when a scan notes nothing there. */
    public function notedKindOf(string $folder): ?MediaKind
    {
        $this->match($folder);

        return $this->lastNotedKind;
    }

    private function match(string $folder): void
    {
        if ($folder === $this->lastFolder) {
            return;
        }
        $path = LibraryPathMatcher::match($this->libraries, $folder);
        $this->lastFolder = $folder;
        $this->lastKind = $path !== null && $path->readsNfo() ? $path->kind() : null;
        $this->lastNotedKind = $this->lastKind ?? ($path !== null && in_array($path->path, $this->writtenRoots, true) ? $path->kind() : null);
    }

    /** Whether the name is an NFO file's, which Kodi and Plex read in lower case alone. */
    public static function isNfo(string $path): bool
    {
        return str_ends_with($path, '.nfo');
    }
}
