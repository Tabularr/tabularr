<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

/**
 * One file to import into the library.
 *
 * It differs from {@see FileOpEntry} by having no `media_file_id`, and that is why the type
 * exists. A move or copy is authored from the media table, so every entry names a
 * `media_files` row and `PlanValidation::parseBaseEntry()` rejects one that does not. An
 * import's sources are outside the library by definition, whether a folder on the desktop, a
 * download or a network share, so there is no row to name. Reusing `FileOpEntry` would mean
 * inventing an id or relaxing that guard for every file operation, and the guard is
 * what keeps the other three honest.
 *
 * `newPath` is required here, unlike on a move or copy where a null means the
 * `destination_dir` plus the basename. A dropped selection can mix files and folders, and a
 * folder's contents land under their own relative subtree. Leaving the destination implicit
 * would flatten a dropped tree into one directory without a word, and only for the folders
 * in the selection. The authoring endpoint computes every destination up front, so the plan is
 * inspectable before anything is written.
 */
final readonly class ImportEntry implements PlanEntryInterface
{
    public function __construct(
        public string $path,
        public string $newPath,
    ) {}

    #[\Override]
    public function targetPath(): string
    {
        return $this->path;
    }
}
