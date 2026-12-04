<?php

declare(strict_types=1);

namespace App\Library\Models;

use App\Core\Utils\RowCast;

/** Typed model for a row in the media_files table. */
final readonly class MediaFile
{
    public function __construct(
        public int     $id,
        public int     $mediaItemId,
        public ?int    $libraryId,
        public string  $filePath,
        public string  $filename,
        public string  $fileExtension,
        public int     $fileSize,
        public ?string $edgeHash,
        public int     $fileMtime,
        public ?string $deletedAt,
        public ?string $deletedReason,
        public string  $createdAt,
        /** Original language from the merged media title metadata authority. */
        public ?string $originalLanguage = null,
        /**
         * The absolute path this version's bytes were moved to when it was trashed, and the
         * durable way back for {@see \App\Library\Restore\FileRestoreService}. It is
         * null for a live row and for a deletion that kept nothing.
         */
        public ?string $trashedPath = null,
    ) {}

    /**
     * @param array<string, mixed> $row raw SQLite ASSOC row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id           : RowCast::int($row['id'] ?? null),
            mediaItemId  : RowCast::int($row['media_item_id'] ?? null),
            libraryId    : RowCast::nullableInt($row['library_id'] ?? null),
            filePath     : RowCast::string($row['file_path'] ?? null),
            filename     : RowCast::string($row['filename'] ?? null),
            fileExtension: RowCast::string($row['file_extension'] ?? null),
            fileSize     : RowCast::int($row['file_size'] ?? null),
            // Binary, so it is read as stored. A trim would strip a leading or trailing NUL byte.
            edgeHash     : is_string($row['edge_hash'] ?? null) && $row['edge_hash'] !== '' ? $row['edge_hash'] : null,
            fileMtime    : RowCast::int($row['file_mtime'] ?? null),
            deletedAt    : RowCast::nullableString($row['deleted_at'] ?? null),
            deletedReason: RowCast::nullableString($row['deleted_reason'] ?? null),
            createdAt    : RowCast::string($row['created_at'] ?? null),
            originalLanguage: RowCast::nullableString($row['original_language'] ?? null),
            trashedPath  : RowCast::nullableString($row['trashed_path'] ?? null),
        );
    }

    /**
     * The row as a flat `column => value` map matching the `SELECT *` column names, for the
     * diagnostic XML dump, which serializes rows generically.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'             => $this->id,
            'media_item_id'  => $this->mediaItemId,
            'library_id'     => $this->libraryId,
            'file_path'      => $this->filePath,
            'filename'       => $this->filename,
            'file_extension' => $this->fileExtension,
            'file_size'      => $this->fileSize,
            'edge_hash'      => $this->edgeHash,
            'file_mtime'     => $this->fileMtime,
            'deleted_at'     => $this->deletedAt,
            'deleted_reason' => $this->deletedReason,
            'trashed_path'   => $this->trashedPath,
            'created_at'     => $this->createdAt,
            'original_language' => $this->originalLanguage,
        ];
    }
}
