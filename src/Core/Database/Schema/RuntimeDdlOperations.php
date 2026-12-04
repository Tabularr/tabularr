<?php

declare(strict_types=1);

namespace App\Core\Database\Schema;

use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;

/**
 * Idempotent DDL primitives against the attached `runtime` schema, for the runtime steps.
 *
 * Every table name is unqualified and resolves inside `runtime`. It is the runtime twin of
 * {@see SchemaDdlOperations}, which acts on the main schema.
 */
final class RuntimeDdlOperations
{
    /**
     * Adds a column to a `runtime.*` table when it is not already there, and returns whether
     * the column exists afterwards.
     */
    public function addColumnIfMissing(SqliteConnection $main, string $table, string $column, string $definition): bool
    {
        if ($this->columnExists($main, $table, $column)) {
            return true;
        }

        /* sql-identifier: the step's own literal column definition */
        $main->exec(
            'ALTER TABLE ' . SqlIdentifier::quote('runtime.' . $table) . ' ADD COLUMN '
            . SqlIdentifier::quote($column) . ' ' . $definition,
        );

        return $this->columnExists($main, $table, $column);
    }

    /**
     * Drops a column from a `runtime.*` table when it is there, and returns whether the column
     * is gone afterwards. SQLite rewrites the table to drop it.
     */
    public function dropColumnIfPresent(SqliteConnection $main, string $table, string $column): bool
    {
        if (!$this->columnExists($main, $table, $column)) {
            return true;
        }

        /* sql-identifier: the step's own literal table and column names */
        $main->exec(
            'ALTER TABLE ' . SqlIdentifier::quote('runtime.' . $table) . ' DROP COLUMN ' . SqlIdentifier::quote($column),
        );

        return !$this->columnExists($main, $table, $column);
    }

    /**
     * Whether a `runtime.*` table has the column.
     *
     * @phpstan-impure
     */
    public function columnExists(SqliteConnection $main, string $table, string $column): bool
    {
        $result = $main->query('PRAGMA "runtime".table_xinfo(' . SqlIdentifier::quote($table) . ')');
        if ($result === false) {
            return false;
        }

        $found = false;
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            if (($row['name'] ?? null) === $column) {
                $found = true;
                break;
            }
        }
        $result->finalize();

        return $found;
    }
}
