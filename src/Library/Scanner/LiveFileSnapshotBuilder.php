<?php

declare(strict_types=1);

namespace App\Library\Scanner;

/**
 * Accumulates rows into a {@see LiveFileSnapshot} one at a time, so a snapshot query is
 * streamed rather than materialized. See LiveFileSnapshotRepository.
 *
 * It is the only place that knows the snapshot's packed layout, where an entry is an
 * `[id, size, mtime, titleIndex]` list and title paths are pooled, because a library holds
 * roughly ten times more files than titles and the un-pooled strings were mostly duplicates.
 * The interning map exists only during the build and {@see build()} releases it.
 */
final class LiveFileSnapshotBuilder
{
    /** @var array<string, array{0: int, 1: int, 2: int, 3: int}> */
    private array $entries = [];

    /** @var list<string> */
    private array $titlePaths = [];

    /** @var array<string, true> The paths whose row has no edge hash. */
    private array $withoutEdgeHash = [];

    /** @var array<string, int> title_path => index; build-time only. */
    private array $titleIndex = [];

    /** Whether a row without a title was added, which keeps {@see $titleIndex} past the build. */
    private bool $hasUntitledRows = false;

    /**
     * Records one live row. A blank path is ignored, because a scan can never match it and it
     * would only occupy a slot.
     */
    public function add(string $filePath, int $id, int $size, int $mtime, ?string $titlePath, bool $hasEdgeHash = true): void
    {
        if ($filePath === '') {
            return;
        }

        $this->entries[$filePath] = [$id, $size, $mtime, $this->internTitlePath($titlePath)];
        if ($hasEdgeHash) {
            unset($this->withoutEdgeHash[$filePath]);
        } else {
            $this->withoutEdgeHash[$filePath] = true;
        }
    }

    /**
     * Returns the pool index for $titlePath, adding it on first sight. Null, from a row with
     * no joined title, maps to -1, which {@see LiveFileSnapshot::isUnchanged()} never treats as
     * a fast-path hit, matching the NULL title_path semantics of the projection.
     */
    private function internTitlePath(?string $titlePath): int
    {
        if ($titlePath === null) {
            $this->hasUntitledRows = true;
            return -1;
        }

        $existing = $this->titleIndex[$titlePath] ?? null;
        if ($existing !== null) {
            return $existing;
        }

        $index = count($this->titlePaths);
        $this->titlePaths[] = $titlePath;
        $this->titleIndex[$titlePath] = $index;

        return $index;
    }

    public function count(): int
    {
        return count($this->entries);
    }

    /**
     * Seals the accumulated rows into a snapshot and drops the interning map. The map stays when
     * a row has no title, because {@see LiveFileSnapshot::isUnchangedWithoutTitle()} asks it.
     */
    public function build(): LiveFileSnapshot
    {
        $titleIndex = $this->hasUntitledRows ? $this->titleIndex : [];
        $this->titleIndex = [];

        return new LiveFileSnapshot($this->entries, $this->titlePaths, $this->withoutEdgeHash, $titleIndex);
    }
}
