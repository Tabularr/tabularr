<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Core\Utils\RowCast;

/** A Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection a tag sync can serve, with its settings. */
final readonly class TagSyncConnection
{
    public function __construct(
        public int $connectionId,
        public string $name,
        public string $type,
        public TagSyncSettings $settings,
    ) {}

    /**
     * Decodes the connection columns of one row of the connection list.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row, TagSyncSettings $settings): self
    {
        return new self(
            connectionId: RowCast::int($row['id'] ?? null),
            name: RowCast::string($row['name'] ?? null),
            type: RowCast::string($row['type'] ?? null),
            settings: $settings,
        );
    }

    /** A copy carrying `$settings`. */
    public function withSettings(TagSyncSettings $settings): self
    {
        return new self($this->connectionId, $this->name, $this->type, $settings);
    }
}
