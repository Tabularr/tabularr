<?php

declare(strict_types=1);

namespace App\MediaInfo\History;

use App\Core\Utils\RowCast;

/** How many snapshots the database keeps, the space they take and when the oldest was taken. */
final readonly class MediaInfoSnapshotStorage
{
    /**
     * A row's id and its record and cell headers in the table and the `captured_at` index
     * stay under 32 bytes. Page slack is excluded, so the sum remains an estimate.
     */
    private const int OVERHEAD_BYTES_PER_SNAPSHOT = 32;

    public function __construct(
        public int     $count,
        public int     $valueBytes,
        public ?string $oldestCapturedAt,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::int($row['snapshot_count'] ?? null),
            RowCast::int($row['value_bytes'] ?? null),
            RowCast::nullableString($row['oldest_captured_at'] ?? null),
        );
    }

    public function estimatedBytes(): int
    {
        return $this->valueBytes + $this->count * self::OVERHEAD_BYTES_PER_SNAPSHOT;
    }
}
