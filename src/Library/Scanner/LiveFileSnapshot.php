<?php

declare(strict_types=1);

namespace App\Library\Scanner;

/**
 * An immutable in-memory projection of the live media_files rows inside one scan's scope.
 *
 * A reconcile scan loads every in-scope live row once, to know which paths are missing at the
 * end. This snapshot carries the extra columns the per-file fast-path check needs, file_size,
 * file_mtime and the joined title_path, so the question of whether a file is unchanged is
 * answered from memory rather than by one indexed query per file. On a large, mostly stable
 * library that removes about one database round trip per file, which is the dominant per-file
 * cost of a scan.
 *
 * {@see isUnchanged()} mirrors `MediaFileRepository::hasLiveExactPathSizeMtime()`. A row counts
 * as a fast-path hit only when it is joined to a title, carrying a non-null title_path, and its
 * path, size, mtime and title_path all match. A row with a NULL media_item_id, as a Tier-2
 * purge leaves behind, is still in {@see pathToIdMap()} and participates in missing-file
 * detection, and it carries a null title_path and never satisfies the fast path, which matches
 * the INNER JOIN behavior of the per-file query.
 *
 * Each entry is a packed list `[id, size, mtime, titleIndex]` rather than a four-key hash
 * array, and title_path is held once in a shared pool addressed by index, because a library has
 * roughly ten times more files than titles and the un-pooled strings were mostly duplicates. At
 * 137k live files that is about 64 MB rather than about 95 MB, and lookups get faster,
 * because an integer offset beats a hashed string key. {@see LiveFileSnapshotBuilder} is the
 * only thing that needs to know this layout. The rows with no edge hash are a set beside the
 * entries, because almost every row has one.
 */
final readonly class LiveFileSnapshot
{
    /**
     * @param array<string, array{0: int, 1: int, 2: int, 3: int}> $entries
     *        file_path => [id, size, mtime, titleIndex]; titleIndex -1 means "no title".
     * @param list<string> $titlePaths Distinct title paths, addressed by titleIndex.
     * @param array<string, true> $withoutEdgeHash The paths whose row has no edge hash.
     * @param array<string, int> $titleIndexByPath The pool's title paths, kept only when a row
     *        has no title.
     */
    public function __construct(
        private array $entries,
        private array $titlePaths = [],
        private array $withoutEdgeHash = [],
        private array $titleIndexByPath = [],
    ) {}

    public static function empty(): self
    {
        return new self([], []);
    }

    /**
     * The map from file_path to media_file_id that seeds missing-file tracking.
     *
     * @return array<string, int>
     */
    public function pathToIdMap(): array
    {
        $map = [];
        foreach ($this->entries as $path => $entry) {
            $map[$path] = $entry[0];
        }
        return $map;
    }

    /**
     * Whether a live row exists for $path whose size, mtime and resolved title_path all match,
     * meaning the file is unchanged since the last scan and skips the slow path. It reproduces
     * the INNER JOIN and equality semantics of
     * `MediaFileRepository::hasLiveExactPathSizeMtime()`.
     */
    public function isUnchanged(string $path, int $fileSize, int $fileMtime, string $titlePath): bool
    {
        $entry = $this->entries[$path] ?? null;
        if ($entry === null) {
            return false;
        }

        return $entry[3] >= 0
            && $entry[1] === $fileSize
            && $entry[2] === $fileMtime
            && ($this->titlePaths[$entry[3]] ?? null) === $titlePath;
    }

    /**
     * Whether the live row at $path has no title, its size and mtime match, and no row of the
     * snapshot has a title at $titlePath. The caller adds whether the file makes no title, as
     * {@see \App\Library\Identity\TitleMakingFileRule} decides, and then it is a fast-path hit.
     */
    public function isUnchangedWithoutTitle(string $path, int $fileSize, int $fileMtime, string $titlePath): bool
    {
        $entry = $this->entries[$path] ?? null;
        if ($entry === null) {
            return false;
        }

        return $entry[3] < 0
            && $entry[1] === $fileSize
            && $entry[2] === $fileMtime
            && !isset($this->titleIndexByPath[$titlePath]);
    }

    public function mediaFileIdForPath(string $path): ?int
    {
        return $this->entries[$path][0] ?? null;
    }

    /** The id of the live row at $path when that row has no edge hash. */
    public function idWithoutEdgeHash(string $path): ?int
    {
        return isset($this->withoutEdgeHash[$path]) ? $this->mediaFileIdForPath($path) : null;
    }

    public function count(): int
    {
        return count($this->entries);
    }

    public function isEmpty(): bool
    {
        return $this->entries === [];
    }
}
