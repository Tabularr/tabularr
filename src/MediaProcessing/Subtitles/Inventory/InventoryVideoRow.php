<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\Core\Utils\RowCast;

/** A live video's `media_files` row with its title's name, as the inventory reads it. */
final readonly class InventoryVideoRow
{
    public function __construct(
        public int $id,
        public string $filePath,
        public string $filename,
        public int $fileSize,
        public int $fileMtime,
        public string $titleName,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            id: RowCast::int($row['id'] ?? null),
            filePath: RowCast::string($row['file_path'] ?? null),
            filename: RowCast::string($row['filename'] ?? null),
            fileSize: RowCast::int($row['file_size'] ?? null),
            fileMtime: RowCast::int($row['file_mtime'] ?? null),
            titleName: RowCast::string($row['title'] ?? null),
        );
    }

    /** The folder holding the video, in the stored form. */
    public function folder(): string
    {
        return dirname($this->filePath);
    }
}
