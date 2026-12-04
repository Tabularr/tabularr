<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

use App\Core\Utils\RowCast;

/**
 * A connection as v1 reads it. The record holds no address, key or property, so nothing a
 * connection authenticates with can reach a response.
 */
final readonly class ConnectionRecord
{
    public const string COLUMNS = 'c.id, c.config_key, c.name, c.type, c.enabled, c.created_at, c.updated_at';

    public function __construct(
        public int $id,
        public string $key,
        public string $name,
        public string $type,
        public bool $enabled,
        public string $createdAt,
        public string $updatedAt,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            id: RowCast::int($row['id'] ?? null),
            key: RowCast::string($row['config_key'] ?? null),
            name: RowCast::string($row['name'] ?? null),
            type: RowCast::string($row['type'] ?? null),
            enabled: RowCast::bool($row['enabled'] ?? 0),
            createdAt: RowCast::string($row['created_at'] ?? null),
            updatedAt: RowCast::string($row['updated_at'] ?? null),
        );
    }
}
