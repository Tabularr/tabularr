<?php

declare(strict_types=1);

namespace App\Library\ValueObjects;

/**
 * One bounded batch of a reconcile phase: the scope to walk on disk and to snapshot from the
 * database, plus how many live rows the planner expects it to cover.
 *
 * It carries the `{directories, files}` shape the rest of the scan speaks, so a slice goes
 * straight to {@see \App\Library\Scanner\FileSearch::searchScope()} and to
 * {@see \App\Library\Files\LiveFileSnapshotRepository::getLiveFileSnapshotForScope()}
 * without translation.
 *
 * The slices {@see \App\Library\Scanner\ScanSlicePlanner} produces partition the scope,
 * so every live row under a configured root falls inside exactly one slice. That is what keeps
 * missing-file detection correct while each slice's snapshot is thrown away before the next is
 * built. The planner says why it holds by construction.
 */
final readonly class ScanSlice
{
    /**
     * @param list<string> $directories Normalized directory scopes (all descendants included).
     * @param list<string> $files       Normalized individual file scopes.
     * @param int          $estimatedFiles Live rows the planner counted under this scope; 0
     *                                     when the database holds nothing there yet (a first
     *                                     or post-purge scan), which is a real count and not
     *                                     an "unknown" sentinel.
     */
    public function __construct(
        public array $directories,
        public array $files,
        public int   $estimatedFiles = 0,
    ) {}

    /** A slice covering one directory and everything under it. */
    public static function forDirectory(string $directory, int $estimatedFiles = 0): self
    {
        return new self([$directory], [], $estimatedFiles);
    }

    /**
     * The whole configured scope as a single slice, the unsliced fallback and what every scan
     * too small to be worth splitting gets. An empty scope here means the whole library, as it
     * does everywhere else in the scan.
     *
     * @param list<string> $directories
     * @param list<string> $files
     */
    public static function whole(array $directories, array $files, int $estimatedFiles = 0): self
    {
        return new self($directories, $files, $estimatedFiles);
    }

    public function isEmpty(): bool
    {
        return $this->directories === [] && $this->files === [];
    }
}
