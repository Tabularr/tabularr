<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

use App\Core\Utils\RowCast;

/**
 * Typed model for a row in the mediamanager_custom_formats table.
 *
 * The table maps a media manager's custom format ids to names per connection.
 */
final readonly class MediaManagerCustomFormat
{
    public function __construct(
        public int    $id,
        public int    $connectionId,
        public int    $customFormatId,
        public string $name,
        public int    $includeWhenRenaming,
    ) {}

    /**
     * @param array<string, mixed> $row raw SQLite ASSOC row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id                 : RowCast::int($row['id'] ?? null),
            connectionId       : RowCast::int($row['connection_id'] ?? null),
            customFormatId     : RowCast::int($row['remote_id'] ?? null),
            name               : RowCast::string($row['name'] ?? null),
            includeWhenRenaming: RowCast::int($row['include_when_renaming'] ?? null) !== 0 ? 1 : 0,
        );
    }
}
