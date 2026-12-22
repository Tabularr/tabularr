<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Core\Files\FileStamp;
use App\Core\Utils\RowCast;

/**
 * One trash record of the owed work ledger: a move into the trash that no ledger of the trash
 * records yet.
 *
 * `$sourcePath` is where the bytes were, and `$anchorPath` the library file the copy belongs
 * to, which differs for a backup of an extracted track. The process that moves the file is
 * named by its id and start mark, with the run it worked for when there is one.
 * `$runStatus` and `$runTaskKey` are that run's, read with the row, and null and '' when it is
 * gone. `$videoBefore` is the video at `$anchorPath` before the change the copy was kept for, as
 * {@see TrashRecordHint} says, or null for every other copy.
 */
final readonly class OwedTrashRecord
{
    public function __construct(
        public int     $id,
        public string  $trashPath,
        public string  $sourcePath,
        public string  $anchorPath,
        public string  $role,
        public int     $mediaFileId,
        public ?string $originalPath,
        public ?string $heldTitlePath,
        public int     $jobId,
        public string  $taskKey,
        public int     $ownerPid,
        public string  $ownerStart,
        public string  $createdAt,
        public ?string $runStatus = null,
        public string  $runTaskKey = '',
        public ?FileStamp $videoBefore = null,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::int($row['id'] ?? 0),
            RowCast::string($row['trash_path'] ?? ''),
            RowCast::string($row['source_path'] ?? ''),
            RowCast::string($row['anchor_path'] ?? ''),
            RowCast::string($row['role'] ?? ''),
            RowCast::int($row['media_file_id'] ?? 0),
            RowCast::nullableString($row['original_path'] ?? null),
            RowCast::nullableString($row['held_title_path'] ?? null),
            RowCast::int($row['job_id'] ?? 0),
            RowCast::string($row['task_key'] ?? ''),
            RowCast::int($row['owner_pid'] ?? 0),
            RowCast::string($row['owner_start'] ?? ''),
            RowCast::string($row['created_at'] ?? ''),
            RowCast::nullableString($row['run_status'] ?? null),
            RowCast::string($row['run_task_key'] ?? ''),
            isset($row['video_size'], $row['video_mtime']) ? new FileStamp(
                RowCast::int($row['video_size']),
                RowCast::int($row['video_mtime']),
                RowCast::nullableInt($row['video_identity'] ?? null),
                RowCast::nullableString($row['video_edges'] ?? null),
            ) : null,
        );
    }
}
