<?php

declare(strict_types=1);

namespace App\Library\History;

use App\Core\Utils\RowCast;

/**
 * One title as the library held it on a date, with what it holds now.
 *
 * `filesThen` and `sizeThen` count the versions present on the date, and `filesRemoved` those
 * of them whose logical file has no live version now. `filesNow` counts the title's live
 * files today in any library, so a file added after the date counts there, and
 * `filesInWorkFolders` its live files waiting in a work folder. `removedAt` is the latest
 * removal among the listed files. `heldByTitleId` is set on a removed title when another title
 * of the same kind with a live file shares one of its external ids.
 */
final readonly class HistoryTitle
{
    public function __construct(
        public HistoryTitleIdentity $title,
        public int $libraryId,
        public int $filesThen,
        public int $sizeThen,
        public int $filesRemoved,
        public int $filesNow,
        public int $filesInWorkFolders,
        public ?string $removedAt,
        public TitleHistoryStatus $status,
        public ?int $heldByTitleId,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $filesRemoved = RowCast::int($row['files_removed'] ?? null);
        $filesNow = RowCast::int($row['files_now'] ?? null);
        $filesInWorkFolders = RowCast::int($row['files_in_work_folders'] ?? null);

        return new self(
            HistoryTitleIdentity::fromRow($row),
            RowCast::int($row['library_id'] ?? null),
            RowCast::int($row['files_then'] ?? null),
            RowCast::int($row['size_then'] ?? null),
            $filesRemoved,
            $filesNow,
            $filesInWorkFolders,
            RowCast::nullableString($row['removed_at'] ?? null),
            TitleHistoryStatus::fromCounts($filesNow + $filesInWorkFolders, $filesRemoved, RowCast::int($row['files_library_removed'] ?? null)),
            RowCast::nullableInt($row['held_by_title_id'] ?? null),
        );
    }

    /** True when no library holds a live file of the title and a work folder does. */
    public function waitsInWorkFolder(): bool
    {
        return $this->filesNow === 0 && $this->filesInWorkFolders > 0;
    }
}
