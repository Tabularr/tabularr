<?php

declare(strict_types=1);

namespace Tests\Support\Sqlite;

use App\Core\Database\SqliteResultSet;

/** A result set that counts the rows it hands back, and passes everything on to the one it wraps. */
final class RowCountingSqliteResultSet extends SqliteResultSet
{
    public function __construct(private readonly SqliteResultSet $inner, private readonly StatementCount $count) {}

    public function __destruct() {}

    public function fetchArray(int $mode = SQLITE3_BOTH): array|false
    {
        $row = $this->inner->fetchArray($mode);
        $this->count->rows += $row === false ? 0 : 1;

        return $row;
    }

    public function fetchAll(int $mode = SQLITE3_BOTH): array|false
    {
        $rows = $this->inner->fetchAll($mode);
        $this->count->rows += $rows === false ? 0 : count($rows);

        return $rows;
    }

    public function finalize(): bool
    {
        return $this->inner->finalize();
    }

    public function release(): void
    {
        $this->inner->release();
    }
}
