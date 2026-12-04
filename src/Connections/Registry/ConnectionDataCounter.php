<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Database\SqliteStatementRunner;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/** Counts one connection's rows in the tables a deletion purge empties. */
final class ConnectionDataCounter
{
    /**
     * One count per kind, from queries that each select `row_count` and bind only
     * `:connection_id`.
     *
     * @param list<array{ConnectionDataKind, string}> $queries
     * @return Result<list<ConnectionDataCount>>
     */
    public static function count(SqliteStatementRunner $runner, int $connectionId, array $queries, string $category): Result
    {
        $counts = [];
        foreach ($queries as [$kind, $sql]) {
            /* sql-identifier: each query is a literal of the calling purge, and its one value is bound */
            $row = $runner->fetchOne($sql, [':connection_id' => [$connectionId, SQLITE3_INTEGER]], 'count connection ' . $kind->name, $category);
            if ($row->isFailure()) {
                return $row;
            }
            $found = $row->getValue();
            $counts[] = new ConnectionDataCount($kind, RowCast::int($found['row_count'] ?? null));
        }

        return Result::successWithArray($counts, 'Connection data counted.', LogLevel::Debug)->withCategory($category);
    }
}
