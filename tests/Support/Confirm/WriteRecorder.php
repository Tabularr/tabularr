<?php

declare(strict_types=1);

namespace Tests\Support\Confirm;

use App\Core\Database\SqliteConnection;

/**
 * Records which tables an action deletes rows from and which columns it overwrites.
 *
 * SQLite asks the authorizer about every statement it compiles, so a delete or an update made
 * by a trigger or a foreign key action is recorded with the statement that fires it, whether or
 * not a row matched. A temporary table is not recorded.
 */
final class WriteRecorder
{
    /**
     * @param callable(): mixed $action
     * @return list<string> `table` for a delete and `table.column` for an overwrite, with
     *                      `runtime.` before a table of the runtime database
     */
    public static function during(SqliteConnection $db, callable $action): array
    {
        $writes = [];
        $db->setAuthorizer(static function (int $code, ?string $table, ?string $column, ?string $schema) use (&$writes): int {
            $name = ($schema === 'main' ? '' : $schema . '.') . $table;
            if ($schema !== 'temp' && !str_starts_with((string) $table, 'sqlite_') && !str_starts_with((string) $table, 'fts5_')) {
                if ($code === \SQLite3::DELETE) {
                    $writes[$name] = true;
                } elseif ($code === \SQLite3::UPDATE) {
                    $writes[$name . '.' . $column] = true;
                }
            }

            return \SQLite3::OK;
        });
        try {
            $action();
        } finally {
            $db->setAuthorizer(null);
        }
        $names = array_keys($writes);
        sort($names);

        return $names;
    }
}
