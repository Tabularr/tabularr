<?php

declare(strict_types=1);

namespace App\Web\Services\FolderEvents;

use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;

/** One row of the durable per-file change log that names a file of the folder. */
final readonly class FolderFileChange
{
    /**
     * @param string $detail the task's one line about the file, or empty
     */
    public function __construct(
        public int $fileId,
        public ?int $newFileId,
        public ?int $jobId,
        public string $taskKey,
        public string $kind,
        public string $detail,
        public int $at,
    ) {}

    /**
     * @param array<array-key, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            fileId: RowCast::int($row['media_file_id'] ?? 0),
            newFileId: RowCast::nullableInt($row['new_media_file_id'] ?? null),
            jobId: RowCast::nullableInt($row['job_id'] ?? null),
            taskKey: RowCast::string($row['task_key'] ?? ''),
            kind: RowCast::string($row['kind'] ?? ''),
            detail: RowCast::string($row['detail'] ?? ''),
            at: DbClock::parse(RowCast::string($row['created_at'] ?? '')) ?? 0,
        );
    }
}
