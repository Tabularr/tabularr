<?php

declare(strict_types=1);

namespace App\Library\History;

use App\Core\Utils\RowCast;

/**
 * One version of a file as the history lists it, with its title and whether it is still here.
 *
 * The path, size and modification time are the version's own and never change. `indexedAt`
 * is when a scan first recorded the version, naive UTC. `episodes` are the episodes or tracks the
 * file holds, and `missingEpisodes` the ones of a removed file that no file holds now, where other
 * files hold the rest, so it is empty for a file whose every episode is gone. `liveFileId` is the
 * live file at the version's path now: the version itself while it is live, or the same item's
 * replacement after a file was replaced in place, else null.
 */
final readonly class HistoryFile
{
    /**
     * @param list<array{int|null, int}> $episodes The season and the number of each episode, or the disc and the number of each track.
     * @param list<array{int|null, int}> $missingEpisodes
     */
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
        public array $episodes,
        public array $missingEpisodes,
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
        $volume = RowCast::nullableInt($row['volume_number'] ?? null);
        $entry = RowCast::nullableInt($row['entry_number'] ?? null);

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
            self::pairs($row['held_episodes'] ?? null) ?: ($entry === null ? [] : [[$volume, $entry]]),
            self::pairs($row['missing_episodes'] ?? null),
            HistoryTitleIdentity::fromRow($row),
            match (true) {
                $removal === null => FileHistoryStatus::Here,
                $removal->isLibraryRemoval() => FileHistoryStatus::LibraryRemoved,
                default => FileHistoryStatus::Removed,
            },
            $removal,
        );
    }

    /**
     * The season and number pairs a history read writes, as "1:2,1:3".
     *
     * @return list<array{int, int}>
     */
    private static function pairs(mixed $value): array
    {
        $text = RowCast::string($value);
        $pairs = [];
        foreach ($text === '' ? [] : explode(',', $text) as $pair) {
            [$volume, $entry] = explode(':', $pair . ':');
            $pairs[] = [(int) $volume, (int) $entry];
        }

        return $pairs;
    }
}
