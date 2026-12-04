<?php

declare(strict_types=1);

namespace Tests\Support\Sqlite;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatement;

/** An {@see SqliteConnection} that counts the rows every execution of a prepared statement hands back. */
final class RowCountingSqliteConnection extends SqliteConnection
{
    /** @var list<StatementCount> */
    public array $counts = [];

    public function prepare(string $query): SqliteStatement|false
    {
        $statement = parent::prepare($query);

        return $statement === false ? false : new RowCountingSqliteStatement($statement, $query, function (StatementCount $count): void {
            $this->counts[] = $count;
        });
    }

    /** Starts counting again. */
    public function forget(): void
    {
        $this->counts = [];
    }

    public function rows(): int
    {
        return array_sum(array_map(static fn(StatementCount $count): int => $count->rows, $this->counts));
    }
}
