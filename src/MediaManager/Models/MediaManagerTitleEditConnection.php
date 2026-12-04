<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

use App\Core\Utils\RowCast;

/** One enabled connection that holds a title with a `remote_id`, which the title actions menu offers Edit Title for. */
final readonly class MediaManagerTitleEditConnection
{
    public function __construct(
        public int    $connectionId,
        public string $name,
        public string $type,
    ) {}

    /** @param array<string, mixed> $row raw SQLite ASSOC row */
    public static function fromRow(array $row): self
    {
        return new self(
            connectionId: RowCast::int($row['connection_id'] ?? null),
            name        : RowCast::string($row['connection_name'] ?? null),
            type        : RowCast::string($row['type'] ?? null),
        );
    }

    /** @return array{connection_id: int, name: string, type: string} */
    public function toArray(): array
    {
        return ['connection_id' => $this->connectionId, 'name' => $this->name, 'type' => $this->type];
    }
}
