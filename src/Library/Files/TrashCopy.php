<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Core\Files\TrashDirectoryNames;
use App\Core\Utils\RowCast;

/**
 * One `task_trash_copies` row: a backup copy a task run kept in the trash.
 *
 * `$trashPath` is absolute, except on a row R38 copied from runtime.db before the File
 * Cleanup pass rewrote it, where it is relative to the configured trash directory.
 * {@see \App\Library\Cleanup\TrashLocations::recordedPath()} reads both forms. `$trashVolume` is
 * the volume the copy went to, null for a copy trashed before that was recorded.
 */
final readonly class TrashCopy
{
    public function __construct(
        public int     $id,
        public int     $mediaFileId,
        public string  $sourcePath,
        public ?string $libraryRoot,
        public int     $jobId,
        public string  $taskKey,
        public string  $role,
        public string  $trashPath,
        public ?string $originalPath,
        public ?int    $track,
        public ?string $trackJson,
        public ?int    $fileSize,
        public string  $createdAt,
        public ?string $trashVolume = null,
    ) {}

    /** The copy's name in the trash, without the suffix that keeps it out of a media scan. */
    public function name(): string
    {
        return TrashDirectoryNames::withoutSuffix(basename($this->trashPath));
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::int($row['id'] ?? 0),
            RowCast::int($row['media_file_id'] ?? 0),
            RowCast::string($row['source_path'] ?? ''),
            RowCast::nullableString($row['library_root'] ?? null),
            RowCast::int($row['job_id'] ?? 0),
            RowCast::string($row['task_key'] ?? ''),
            RowCast::string($row['role'] ?? ''),
            RowCast::string($row['trash_path'] ?? ''),
            RowCast::nullableString($row['original_path'] ?? null),
            ($row['track'] ?? null) === null ? null : RowCast::int($row['track']),
            RowCast::nullableString($row['track_json'] ?? null),
            ($row['file_size'] ?? null) === null ? null : RowCast::int($row['file_size']),
            RowCast::string($row['created_at'] ?? ''),
            RowCast::nullableString($row['trash_volume'] ?? null),
        );
    }
}
