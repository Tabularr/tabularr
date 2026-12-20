<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

/**
 * A move or copy plan entry. It carries the base identity plus an optional explicit
 * destination path.
 *
 * - A null `newPath` is a plain file op, and the destination is the plan envelope's
 *   `destination_dir` joined with the file's basename.
 * - A set `newPath` is a folder-expanded op, where the controller pre-computed this file's
 *   destination so the folder's relative subtree is preserved. A folder op is expanded into
 *   per-file moves.
 * - A `returning` entry is a file the library no longer lists, because the run this plan undoes
 *   moved it out of every library. Its `mediaFileId` is the record the library closed, and its
 *   `newPath` the place that record names.
 */
final readonly class FileOpEntry implements PlanEntryInterface
{
    public function __construct(
        public int     $mediaFileId,
        public string  $path,
        public ?string $newPath = null,
        public bool    $returning = false,
    ) {}

    #[\Override]
    public function targetPath(): string
    {
        return $this->path;
    }
}
