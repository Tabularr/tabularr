<?php

declare(strict_types=1);

namespace App\Core\Database\Schema;

use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * Renames tables, columns, and indexes of one schema in place, in one transaction, for a
 * migration step. A failure leaves every name as it was.
 *
 * A name that is already new is left alone, and one that is not there is skipped, so a step
 * runs again harmlessly. A table whose new name is taken by an empty table takes its place.
 *
 * `ALTER TABLE ... RENAME TO` keeps the rows, the foreign keys that name the table, and the
 * definition of its indexes. SQLite cannot rename an index, so each is dropped and made again.
 * The planner's statistics keep the old names through both, so they are moved here. Without
 * them the planner treats the table as never analyzed.
 */
final class SchemaRenames
{
    /**
     * @param string $schema `main` or the alias of an attached file
     * @param array<string, string> $tables old name to new name
     * @param array<string, array<string, string>> $columns new table name to its columns, old name to new name
     * @param array<string, array{name: string, create: string}> $indexes old name to the new index
     * @return Result<null>
     */
    public function apply(SqliteConnection $db, string $schema, array $tables, array $columns, array $indexes): Result
    {
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return self::failure($db, 'Could not begin the transaction');
        }
        $applied = self::applyInTransaction($db, $schema, $tables, $columns, $indexes);
        if ($applied->isFailure()) {
            $db->exec('ROLLBACK');

            return $applied;
        }
        if (!$db->exec('COMMIT')) {
            $failure = self::failure($db, 'Could not commit the renames');
            $db->exec('ROLLBACK');

            return $failure;
        }

        return Result::success('Schema names changed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<string, string> $tables
     * @param array<string, array<string, string>> $columns
     * @param array<string, array{name: string, create: string}> $indexes
     * @return Result<null>
     */
    private static function applyInTransaction(SqliteConnection $db, string $schema, array $tables, array $columns, array $indexes): Result
    {
        $statistics = self::statistics($db, $schema);
        foreach ($tables as $old => $new) {
            if (!self::exists($db, $schema, 'table', $old)) {
                continue;
            }
            if (self::exists($db, $schema, 'table', $new)) {
                $given = self::giveWay($db, $schema, $old, $new);
                if ($given->isFailure()) {
                    return $given;
                }
            }
            if (!$db->exec('ALTER TABLE ' . self::quoted($schema, $old) . ' RENAME TO ' . SqlIdentifier::quote($new))) {
                return self::failure($db, 'Could not rename ' . $old . ' to ' . $new);
            }
        }
        foreach ($columns as $table => $names) {
            foreach ($names as $old => $new) {
                if (!self::hasColumn($db, $schema, $table, $old)) {
                    continue;
                }
                if (!$db->exec('ALTER TABLE ' . self::quoted($schema, $table) . ' RENAME COLUMN ' . SqlIdentifier::quote($old) . ' TO ' . SqlIdentifier::quote($new))) {
                    return self::failure($db, 'Could not rename ' . $table . '.' . $old . ' to ' . $new);
                }
            }
        }
        foreach ($indexes as $old => $index) {
            if (!self::exists($db, $schema, 'index', $old)) {
                continue;
            }
            /* sql-identifier: the caller's literal CREATE INDEX statement */
            if (!$db->exec('DROP INDEX ' . self::quoted($schema, $old)) || !$db->exec($index['create'])) {
                return self::failure($db, 'Could not make ' . $index['name'] . ' in place of ' . $old);
            }
        }

        return self::moveStatistics($db, $schema, $statistics, $tables, array_map(static fn(array $index): string => $index['name'], $indexes));
    }

    /**
     * Drops a table under the new name that holds no row, so the old one takes its place. An
     * earlier step that swept today's whole schema made it empty, and the rows are in the old.
     * A new table that holds rows fails the run, because one of the two would be lost.
     *
     * @return Result<null>
     */
    private static function giveWay(SqliteConnection $db, string $schema, string $old, string $new): Result
    {
        if ($db->querySingle('SELECT EXISTS (SELECT 1 FROM ' . self::quoted($schema, $new) . ')') !== 0) {
            return Result::databaseFailure('Both ' . $old . ' and ' . $new . ' exist in ' . $schema . ', and ' . $new . ' holds rows.')
                ->withCategory(LogCategory::forClass(self::class));
        }
        if (!$db->exec('DROP TABLE ' . self::quoted($schema, $new))) {
            return self::failure($db, 'Could not drop the empty ' . $new);
        }
        if (!self::exists($db, $schema, 'table', 'sqlite_stat1')) {
            return Result::success('The empty table gave way.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return self::write($db, 'DELETE FROM ' . self::quoted($schema, 'sqlite_stat1') . ' WHERE tbl = :tbl', [':tbl' => $new]);
    }

    /**
     * Every row of the planner's statistics, read before the drop of an index deletes its row.
     *
     * @return list<array{table: string, index: ?string, stat: string}>
     */
    private static function statistics(SqliteConnection $db, string $schema): array
    {
        if (!self::exists($db, $schema, 'table', 'sqlite_stat1')) {
            return [];
        }
        $result = $db->query('SELECT tbl, idx, stat FROM ' . self::quoted($schema, 'sqlite_stat1'));
        if ($result === false) {
            return [];
        }
        $rows = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = [
                'table' => RowCast::string($row['tbl'] ?? null),
                'index' => RowCast::nullableString($row['idx'] ?? null),
                'stat'  => RowCast::string($row['stat'] ?? null),
            ];
        }
        $result->finalize();

        return $rows;
    }

    /**
     * Writes each row of a renamed table or index back under its new names, in place of any row
     * that is there.
     *
     * @param list<array{table: string, index: ?string, stat: string}> $statistics
     * @param array<string, string> $tables
     * @param array<string, string> $indexes
     * @return Result<null>
     */
    private static function moveStatistics(SqliteConnection $db, string $schema, array $statistics, array $tables, array $indexes): Result
    {
        $sqliteStat = self::quoted($schema, 'sqlite_stat1');
        foreach ($statistics as $row) {
            $table = $tables[$row['table']] ?? $row['table'];
            $index = $row['index'] === null ? null : self::newIndexName($row['index'], $tables, $indexes);
            if ($table === $row['table'] && $index === $row['index']) {
                continue;
            }
            foreach ([
                ['DELETE FROM ' . $sqliteStat . ' WHERE tbl = :tbl AND idx IS :idx', [':tbl' => $row['table'], ':idx' => $row['index']]],
                ['DELETE FROM ' . $sqliteStat . ' WHERE tbl = :tbl AND idx IS :idx', [':tbl' => $table, ':idx' => $index]],
                ['INSERT INTO ' . $sqliteStat . ' (tbl, idx, stat) VALUES (:tbl, :idx, :stat)', [':tbl' => $table, ':idx' => $index, ':stat' => $row['stat']]],
            ] as [$sql, $bindings]) {
                $written = self::write($db, $sql, $bindings);
                if ($written->isFailure()) {
                    return $written;
                }
            }
        }

        return Result::success('Statistics moved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A table with no rowid has a row under its own name, and the index of a UNIQUE constraint
     * carries its table's name.
     *
     * @param array<string, string> $tables
     * @param array<string, string> $indexes
     */
    private static function newIndexName(string $index, array $tables, array $indexes): string
    {
        if (preg_match('/^sqlite_autoindex_(.+)_(\d+)$/D', $index, $match) === 1 && isset($tables[$match[1]])) {
            return 'sqlite_autoindex_' . $tables[$match[1]] . '_' . $match[2];
        }

        return $indexes[$index] ?? $tables[$index] ?? $index;
    }

    /**
     * Runs one statement with its values bound as text, or as NULL.
     *
     * @param array<string, ?string> $bindings
     * @return Result<null>
     */
    private static function write(SqliteConnection $db, string $sql, array $bindings): Result
    {
        /* sql-identifier: the caller's literal statement over the quoted statistics table */
        $statement = $db->prepare($sql);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare a statistics write: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($bindings as $name => $value) {
            $statement->bindValue($name, $value, $value === null ? SQLITE3_NULL : SQLITE3_TEXT);
        }
        $written = $statement->execute() !== false;
        $statement->close();
        if (!$written) {
            return self::failure($db, 'Could not write the statistics');
        }

        return Result::success('Statistics written.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Whether the schema holds an object of this type under this name. */
    private static function exists(SqliteConnection $db, string $schema, string $type, string $name): bool
    {
        $result = $db->query('SELECT type, name FROM ' . self::quoted($schema, 'sqlite_master'));
        if ($result === false) {
            return false;
        }
        $found = false;
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $found = $found || (($row['type'] ?? null) === $type && ($row['name'] ?? null) === $name);
        }
        $result->finalize();

        return $found;
    }

    private static function hasColumn(SqliteConnection $db, string $schema, string $table, string $column): bool
    {
        $result = $db->query('PRAGMA ' . SqlIdentifier::quote($schema) . '.table_xinfo(' . SqlIdentifier::quote($table) . ')');
        if ($result === false) {
            return false;
        }
        $found = false;
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $found = $found || ($row['name'] ?? null) === $column;
        }
        $result->finalize();

        return $found;
    }

    private static function quoted(string $schema, string $name): SqlIdentifier
    {
        return SqlIdentifier::quote($schema . '.' . $name);
    }

    /** @return Result<null> */
    private static function failure(SqliteConnection $db, string $message): Result
    {
        return Result::databaseFailure($message . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
    }
}
