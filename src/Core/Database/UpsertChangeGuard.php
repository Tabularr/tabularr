<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * The `DO UPDATE` clause of an upsert that writes an existing row only when a value differs.
 *
 * SQLite writes a row for every `DO UPDATE` it runs, even when each new value equals the
 * stored one, so a repeat sync that restamps a row with its own values grows the WAL, the
 * backup and the page cache. The clause this builds assigns each column, stamps the row's
 * change time, and carries a `WHERE` that lets the update run only when one assigned value
 * `IS NOT` the stored one. `IS NOT` compares NULL as a value, so NULL to NULL is no change.
 *
 * The assignments are SQL expressions over literal column names, `excluded.` and bound
 * placeholders, never values. A skipped update reports no change, so `changes()` is 0.
 */
final class UpsertChangeGuard
{
    /**
     * The `SET ... WHERE ...` text that follows `ON CONFLICT(...) DO UPDATE`.
     *
     * @param string $table the conflicting table's name, which qualifies the stored columns
     * @param non-empty-array<string, string> $assignments column name to its new-value expression
     * @param string $stamp the assignment that stamps a changed row, written only with a change
     * @param string|null $onlyWhen a further condition the update needs, such as a bound flag
     */
    public static function set(string $table, array $assignments, string $stamp = 'updated_at = excluded.updated_at', ?string $onlyWhen = null): string
    {
        $set = [];
        $differs = [];
        foreach ($assignments as $column => $expression) {
            $set[] = $column . ' = ' . $expression;
            $differs[] = '(' . $expression . ') IS NOT ' . $table . '.' . $column;
        }
        $set[] = $stamp;

        $differ = implode(' OR ', $differs);

        return 'SET ' . implode(', ', $set) . ' WHERE ' . ($onlyWhen === null ? $differ : '(' . $onlyWhen . ') AND (' . $differ . ')');
    }

    /**
     * The `excluded.` assignment of each named column, the common case of an upsert that
     * takes the incoming value of every column it names.
     *
     * @param non-empty-list<string> $columns
     * @return non-empty-array<string, string>
     */
    public static function incoming(array $columns): array
    {
        $assignments = [];
        foreach ($columns as $column) {
            $assignments[$column] = 'excluded.' . $column;
        }

        return $assignments;
    }
}
