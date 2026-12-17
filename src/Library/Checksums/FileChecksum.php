<?php

declare(strict_types=1);

namespace App\Library\Checksums;

use App\Core\Utils\RowCast;

/**
 * One row of `media_file_checksums`: the checksum a read of a file gave, with the size and
 * modified time the file had then.
 *
 * `mediaFileId` is the row the checksum was recorded on, which is the file's own row or a row of
 * an earlier version of the same file, such as its name before a rename. `checkedAt` is when a
 * check last found the bytes the same, or null until one has.
 */
final readonly class FileChecksum
{
    public function __construct(
        public int     $mediaFileId,
        public string  $kind,
        public string  $checksum,
        public int     $fileSize,
        public int     $fileMtime,
        public string  $recordedAt,
        public ?string $checkedAt,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $checkedAt = RowCast::nullableString($row['checked_at'] ?? null);

        return new self(
            mediaFileId: RowCast::int($row['media_file_id'] ?? null),
            kind: RowCast::string($row['kind'] ?? null),
            checksum: RowCast::string($row['checksum'] ?? null),
            fileSize: RowCast::int($row['file_size'] ?? null),
            fileMtime: RowCast::int($row['file_mtime'] ?? null),
            recordedAt: RowCast::string($row['recorded_at'] ?? null),
            checkedAt: $checkedAt === '' ? null : $checkedAt,
        );
    }

    /** Whether the file has the size and modified time it had when this checksum was read. */
    public function describes(int $fileSize, int $fileMtime): bool
    {
        return $this->fileSize === $fileSize && $this->fileMtime === $fileMtime;
    }
}
