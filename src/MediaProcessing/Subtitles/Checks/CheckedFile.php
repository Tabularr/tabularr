<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

use App\Core\Utils\RowCast;

/**
 * One `media_files` row as the subtitle checks read it: a subtitle file, or the video a subtitle
 * belongs to through the media item they share.
 */
final readonly class CheckedFile
{
    public function __construct(
        public int $id,
        public ?int $mediaItemId,
        public string $path,
        public string $extension,
        public int $size,
        public ?string $edgeHash,
        public bool $live,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $edgeHash = $row['edge_hash'] ?? null;

        return new self(
            id: RowCast::int($row['id'] ?? null),
            mediaItemId: RowCast::nullableInt($row['media_item_id'] ?? null),
            path: RowCast::string($row['file_path'] ?? null),
            extension: strtolower(RowCast::string($row['file_extension'] ?? null)),
            size: RowCast::int($row['file_size'] ?? null),
            edgeHash: is_string($edgeHash) && $edgeHash !== '' ? $edgeHash : null,
            live: ($row['deleted_at'] ?? null) === null,
        );
    }
}
