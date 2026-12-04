<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

use App\Core\Utils\RowCast;

/**
 * A library or a work folder as v1 reads it, with its active paths.
 */
final readonly class LibraryRecord
{
    /** @param list<LibraryPathRecord> $paths */
    public function __construct(
        public int $id,
        public string $key,
        public string $name,
        public ?string $description,
        public string $kind,
        public string $createdAt,
        public string $updatedAt,
        public array $paths,
    ) {}

    /**
     * @param array<string, mixed> $row
     * @param list<LibraryPathRecord> $paths
     */
    public static function fromRow(array $row, array $paths): self
    {
        $description = RowCast::nullableString($row['description'] ?? null);

        return new self(
            id: RowCast::int($row['id'] ?? null),
            key: RowCast::string($row['config_key'] ?? null),
            name: RowCast::string($row['name'] ?? null),
            description: $description === null || trim($description) === '' ? null : $description,
            kind: RowCast::string($row['kind'] ?? null),
            createdAt: RowCast::string($row['created_at'] ?? null),
            updatedAt: RowCast::string($row['updated_at'] ?? null),
            paths: $paths,
        );
    }
}
