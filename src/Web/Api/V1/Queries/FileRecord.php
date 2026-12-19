<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

use App\Core\Utils\RowCast;

/**
 * One version of a file, a `media_files` row, as v1 reads it with its item.
 *
 * The id names one path with one size, modification time and content sample. A rename, a
 * move, a task's rewrite or a change on disk ends the row and appends another, so the next
 * version has another id and the same item. See docs/MEDIA_IDENTITY.md.
 */
final readonly class FileRecord
{
    /**
     * The columns {@see fromRow()} reads, with `f` for the file and `mi` for its item. The role keeps
     * the values `api/openapi.yaml` publishes, read from the line: a film's extra and its side files
     * are `extra`, a line that links an episode or a track is `entry`, a film's own line and a side
     * file that links nothing are `title`, and a video that links nothing outside a film is
     * `dedicated`.
     */
    public const string COLUMNS = "f.id, f.media_item_id, f.library_id, f.file_path, f.filename, f.file_extension,
        f.file_size, f.file_mtime, f.created_at, f.deleted_at, f.deleted_reason,
        mi.media_title_id, mi.part_number,
        CASE WHEN mi.id IS NULL THEN NULL
             WHEN mi.media_title_extra_id IS NOT NULL THEN 'extra'
             WHEN EXISTS (SELECT 1 FROM media_entry_items mei WHERE mei.media_item_id = mi.id) THEN 'entry'
             WHEN mi.kind = 'companion' OR (SELECT t.kind FROM media_titles t WHERE t.id = mi.media_title_id) = 'movie' THEN 'title'
             ELSE 'dedicated' END AS item_kind,
        (SELECT l.config_key FROM libraries l WHERE l.id = f.library_id) AS library_key";

    /** The FROM clause {@see COLUMNS} reads. */
    public const string FROM = 'media_files f LEFT JOIN media_items mi ON mi.id = f.media_item_id';

    /** @param list<int> $entryIds */
    public function __construct(
        public int $id,
        public ?int $itemId,
        public ?int $titleId,
        public ?int $libraryId,
        public ?string $role,
        public ?int $partNumber,
        public array $entryIds,
        public string $path,
        public string $name,
        public string $extension,
        public int $sizeBytes,
        public int $modifiedAt,
        public string $createdAt,
        public ?string $deletedAt,
        public ?string $deletedReason,
        public ?string $libraryKey = null,
    ) {}

    /**
     * @param array<string, mixed> $row
     * @param list<int> $entryIds
     */
    public static function fromRow(array $row, array $entryIds): self
    {
        return new self(
            id: RowCast::int($row['id'] ?? null),
            itemId: RowCast::nullableInt($row['media_item_id'] ?? null),
            titleId: RowCast::nullableInt($row['media_title_id'] ?? null),
            libraryId: RowCast::nullableInt($row['library_id'] ?? null),
            role: RowCast::nullableString($row['item_kind'] ?? null),
            partNumber: RowCast::nullableInt($row['part_number'] ?? null),
            entryIds: $entryIds,
            path: RowCast::string($row['file_path'] ?? null),
            name: RowCast::string($row['filename'] ?? null),
            extension: RowCast::string($row['file_extension'] ?? null),
            sizeBytes: RowCast::int($row['file_size'] ?? null),
            modifiedAt: RowCast::int($row['file_mtime'] ?? null),
            createdAt: RowCast::string($row['created_at'] ?? null),
            deletedAt: RowCast::nullableString($row['deleted_at'] ?? null),
            deletedReason: RowCast::nullableString($row['deleted_reason'] ?? null),
            libraryKey: RowCast::nullableString($row['library_key'] ?? null),
        );
    }
}
