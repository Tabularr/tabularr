<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

use App\Core\Utils\RowCast;

/**
 * A row of `mediamanager_owed_paths`: a title whose new folder its media manager has not taken.
 *
 * `fromPath` is the local folder the service held the item at when the title moved, and
 * `titlePath` is where the title is now, read from `media_titles`.
 */
final readonly class MediaManagerOwedPath
{
    public function __construct(
        public int     $mediaTitleId,
        public int     $connectionId,
        public int     $remoteId,
        public string  $fromPath,
        public string  $titlePath,
        public string  $owedAt,
        public ?string $lastError,
    ) {}

    /**
     * @param array<string, mixed> $row raw SQLite ASSOC row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            mediaTitleId: RowCast::int($row['media_title_id'] ?? null),
            connectionId: RowCast::int($row['connection_id'] ?? null),
            remoteId    : RowCast::int($row['remote_id'] ?? null),
            fromPath    : RowCast::string($row['from_path'] ?? null),
            titlePath   : RowCast::string($row['title_path'] ?? null),
            owedAt      : RowCast::string($row['owed_at'] ?? null),
            lastError   : RowCast::nullableString($row['last_error'] ?? null),
        );
    }
}
