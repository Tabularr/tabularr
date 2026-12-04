<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

use App\Core\Utils\RowCast;

/**
 * Typed model for a row in the mediamanager_tags table.
 *
 * The table maps a media manager's tag ids to names per connection. `service` is the
 * connection's type, and the id is TEXT because a manager outside Servarr issues strings.
 */
final readonly class MediaManagerTag
{
    public function __construct(
        public int    $id,
        public int    $connectionId,
        public string $service,
        public string $remoteTagId,
        public string $name,
    ) {}

    /**
     * @param array<string, mixed> $row raw SQLite ASSOC row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id          : RowCast::int($row['id'] ?? null),
            connectionId: RowCast::int($row['connection_id'] ?? null),
            service     : RowCast::string($row['service'] ?? null),
            remoteTagId : RowCast::string($row['remote_tag_id'] ?? null),
            name        : RowCast::string($row['name'] ?? null),
        );
    }
}
