<?php

declare(strict_types=1);

namespace App\Core\Database\Changes;

/**
 * What {@see ConnectionChangeProbe::read()} saw: the data version of the main database and
 * runtime.db together, this
 * connection's change count and the number of TEMP tables carrying a materializer's prefix, and,
 * for a caller that asked for them, the change count of each table `app_table_changes` watches,
 * as {@see ConnectionChangeProbe::changeCounts()} reads them.
 */
final readonly class ConnectionChangeMarks
{
    /**
     * @param array<string, array{count: int, columns: list<string>|null}>|null $counts
     */
    public function __construct(
        public int $dataVersion,
        public int $totalChanges,
        public int $tables,
        public ?array $counts = null,
    ) {}

    /**
     * These marks with the change counts read beside them, or with none when the read failed.
     *
     * @param array<string, array{count: int, columns: list<string>|null}>|null $counts
     */
    public function withCounts(?array $counts): self
    {
        return new self($this->dataVersion, $this->totalChanges, $this->tables, $counts);
    }

    /**
     * Whether the database or the TEMP schema changed since a materializer recorded
     * `$dataVersion` and `$totalChanges` while it kept `$keptTables` tables. A null mark was
     * never recorded, so it counts as a change.
     */
    public function changedSince(?int $dataVersion, ?int $totalChanges, int $keptTables): bool
    {
        return $this->dataVersion !== $dataVersion
            || $this->totalChanges !== $totalChanges
            || $this->tables !== $keptTables;
    }
}
