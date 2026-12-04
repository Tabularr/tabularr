<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

use App\Core\Utils\RowCast;

/**
 * One active folder of a library, as v1 reads it.
 */
final readonly class LibraryPathRecord
{
    public function __construct(
        public int $id,
        public int $libraryId,
        public string $path,
        public string $mediaType,
        public int $titleDepth,
        public ?int $mediaManagerConnectionId,
        public string $libraryKey = '',
        public ?string $mediaManagerConnectionKey = null,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            id: RowCast::int($row['id'] ?? null),
            libraryId: RowCast::int($row['library_id'] ?? null),
            path: RowCast::string($row['path'] ?? null),
            mediaType: RowCast::string($row['media_type'] ?? null),
            titleDepth: RowCast::int($row['title_depth'] ?? null),
            mediaManagerConnectionId: RowCast::nullableInt($row['media_manager_connection_id'] ?? null),
            libraryKey: RowCast::string($row['library_key'] ?? null),
            mediaManagerConnectionKey: RowCast::nullableString($row['media_manager_connection_key'] ?? null),
        );
    }
}
