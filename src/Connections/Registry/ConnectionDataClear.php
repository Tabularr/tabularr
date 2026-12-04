<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Utils\RowCast;

/** One connection whose stored data is still being deleted, a `connection_data_clears` row. */
final readonly class ConnectionDataClear
{
    public function __construct(
        public int $connectionId,
        public string $configKey,
        public string $name,
        public string $type,
        public ConnectionDataClearReason $reason,
        public int $rowsTotal,
        public int $rowsDone,
        public string $requestedAt,
        /** Whether the connection is deleted, rather than one that stays. */
        public bool $deleted,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::int($row['connection_id'] ?? null),
            RowCast::string($row['config_key'] ?? null),
            RowCast::string($row['name'] ?? null),
            RowCast::string($row['type'] ?? null),
            ConnectionDataClearReason::tryFrom(RowCast::string($row['reason_kind'] ?? null)) ?? ConnectionDataClearReason::Cleared,
            RowCast::int($row['rows_total'] ?? null),
            RowCast::int($row['rows_done'] ?? null),
            RowCast::string($row['requested_at'] ?? null),
            RowCast::nullableString($row['deleted_at'] ?? null) !== null,
        );
    }

    /** How far it is, from 0 to 99, because only the row's removal says it is done. */
    public function percent(): int
    {
        return $this->rowsTotal < 1 ? 0 : min(99, intdiv($this->rowsDone * 100, $this->rowsTotal));
    }
}
