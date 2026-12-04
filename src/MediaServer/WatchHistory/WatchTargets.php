<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

/** The live files saved marks may go to. */
final readonly class WatchTargets
{
    /** @var array<int, list<WatchFile>> by title */
    private array $byTitle;

    /** @var array<int, list<string>> paths by media item */
    private array $byItem;

    /** @param array<string, WatchFile> $files by path */
    public function __construct(private array $files)
    {
        $byTitle = [];
        $byItem = [];
        foreach ($files as $path => $file) {
            $byTitle[$file->titleId][] = $file;
            $byItem[$file->mediaItemId][] = $path;
        }
        $this->byTitle = $byTitle;
        $this->byItem = $byItem;
    }

    public function file(string $path): ?WatchFile
    {
        return $this->files[$path] ?? null;
    }

    /**
     * The files that hold the mark's episode by the episode map, the file it was saved from first.
     *
     * @return list<WatchFile>
     */
    public function byEpisode(SavedWatchMark $mark): array
    {
        if ($mark->providerIds === []) {
            return [];
        }
        $found = array_values(array_filter(
            $this->byTitle[$mark->titleId] ?? [],
            static fn(WatchFile $file): bool => array_any($file->episodes, static fn(array $ids): bool => WatchFile::shareAnId($ids, $mark->providerIds)),
        ));
        usort($found, static fn(WatchFile $a, WatchFile $b): int => self::rank($a, $mark) <=> self::rank($b, $mark) ?: strcmp($a->path, $b->path));

        return $found;
    }

    /**
     * Where the mark's own file is now, and its old path unless another item stands there.
     *
     * @return list<string>
     */
    public function byFile(SavedWatchMark $mark): array
    {
        $paths = [];
        foreach ($mark->mediaItemIds as $itemId) {
            $paths = [...$paths, ...$this->byItem[$itemId] ?? []];
        }
        foreach ($mark->paths as $path) {
            $file = $this->files[$path] ?? null;
            if ($file === null || $mark->mediaItemIds === [] || in_array($file->mediaItemId, $mark->mediaItemIds, true)) {
                $paths[] = $path;
            }
        }
        $paths = array_values(array_unique($paths));
        usort($paths, static fn(string $a, string $b): int => (int) !in_array($a, $mark->paths, true) <=> (int) !in_array($b, $mark->paths, true) ?: strcmp($a, $b));

        return $paths;
    }

    /**
     * Every item the marks may go to.
     *
     * @param list<SavedWatchMark> $marks
     * @return list<int>
     */
    public function mediaItemIds(array $marks): array
    {
        $ids = [];
        foreach ($marks as $mark) {
            foreach ($this->byEpisode($mark) as $file) {
                $ids[$file->mediaItemId] = true;
            }
            foreach ($this->byFile($mark) as $path) {
                $ids[$this->files[$path]->mediaItemId ?? 0] = true;
            }
        }
        unset($ids[0]);

        return array_keys($ids);
    }

    private static function rank(WatchFile $file, SavedWatchMark $mark): int
    {
        return match (true) {
            in_array($file->path, $mark->paths, true)               => 0,
            in_array($file->mediaItemId, $mark->mediaItemIds, true) => 1,
            default                                                 => 2,
        };
    }
}
