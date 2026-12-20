<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Core\Utils\RowCast;

/** File history counts and the stored values used to estimate its database space. */
final readonly class FileHistoryStorage
{
    /**
     * Four records hold at most 64 integer bytes, 58 record-header bytes and 53 cell-header bytes per file.
     * These are SQLite format bounds for the table and the three indexes that hold every history entry.
     * Page slack and related tables are excluded, so the sum remains an estimate of disk space.
     */
    private const int OVERHEAD_BYTES_PER_FILE = 64 + 58 + 53;

    public function __construct(
        public int $totalCount,
        public int $historyCount,
        public int $rowValueBytes,
        public int $indexValueBytes,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::int($row['total_count']),
            RowCast::int($row['history_count']),
            RowCast::int($row['row_value_bytes']),
            RowCast::int($row['index_value_bytes']),
        );
    }

    public function estimatedBytes(): int
    {
        return $this->rowValueBytes + $this->indexValueBytes + $this->historyCount * self::OVERHEAD_BYTES_PER_FILE;
    }

    public function sharePercent(): float
    {
        return $this->totalCount === 0 ? 0.0 : $this->historyCount * 100.0 / $this->totalCount;
    }
}
