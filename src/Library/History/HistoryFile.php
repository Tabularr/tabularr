<?php

declare(strict_types=1);

namespace App\Library\History;

use App\Core\Utils\RowCast;

/**
 * One version of a file as the history lists it, with its title and whether it is still here.
 *
 * The path, size and modification time are the version's own and never change. `indexedAt`
 * is when a scan first recorded the version, naive UTC. The volume and entry numbers are the
 * season and episode, or the disc and track, of the item's first entry, and `lastEntryNumber`
 * is set when the file holds more than one entry. `liveFileId` is the live file at the
 * version's path now: the version itself while it is live, or the same item's replacement
 * after a file was replaced in place, else null.
 */
final readonly class HistoryFile
{
    public function __construct(
        public int $mediaFileId,
        public int $mediaItemId,
        public int $libraryId,
        public string $path,
        public ?int $liveFileId,
        public string $filename,
        public int $size,
        public ?int $mtime,
        public string $indexedAt,
        public string $itemKind,
        public int $partNumber,
        public ?int $volumeNumber,
        public ?int $entryNumber,
        public ?int $lastEntryNumber,
        public HistoryTitleIdentity $title,
        public FileHistoryStatus $status,
        public ?FileRemoval $removal,
    ) {}

    /**
     * The file row a task run lists for this version: the live file at its path while one is
     * there, so a replaced file lists as the version there now, else the removed version.
     */
    public function listedFileId(): int
    {
        return $this->removal === null ? ($this->liveFileId ?? $this->mediaFileId) : $this->mediaFileId;
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $removal = FileRemoval::fromRow($row);

        return new self(
            RowCast::int($row['media_file_id'] ?? null),
            RowCast::int($row['media_item_id'] ?? null),
            RowCast::int($row['library_id'] ?? null),
            RowCast::string($row['file_path'] ?? null),
            RowCast::nullableInt($row['live_media_file_id'] ?? null),
            RowCast::string($row['filename'] ?? null),
            RowCast::int($row['file_size'] ?? null),
            RowCast::nullableInt($row['file_mtime'] ?? null),
            RowCast::string($row['indexed_at'] ?? null),
            RowCast::string($row['item_kind'] ?? null),
            RowCast::int($row['part_number'] ?? null),
            RowCast::nullableInt($row['volume_number'] ?? null),
            RowCast::nullableInt($row['entry_number'] ?? null),
            RowCast::nullableInt($row['last_entry_number'] ?? null),
            HistoryTitleIdentity::fromRow($row),
            match (true) {
                $removal === null => FileHistoryStatus::Here,
                $removal->isLibraryRemoval() => FileHistoryStatus::LibraryRemoved,
                default => FileHistoryStatus::Removed,
            },
            $removal,
        );
    }
}
