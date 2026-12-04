<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\SqliteConnection;
use App\Core\Utils\Cast;

/**
 * Counts every row a test's code inserts, updates, or deletes in the main database, table by
 * table, through TEMP triggers on each table of `main`.
 *
 * A trigger fires for every row a statement touches, including an UPDATE that writes the values
 * the row already held, so a pass that rewrites unchanged rows shows here although a comparison of
 * the tables before and after would show nothing. Virtual tables and the shadow tables of a
 * full-text index are left out, which {@see count()} says why.
 */
final class MainDatabaseWrites
{
    private function __construct(private readonly SqliteConnection $db) {}

    /** Starts counting the writes to every table of `main` from now on. */
    public static function count(SqliteConnection $db): self
    {
        $db->exec('CREATE TEMP TABLE IF NOT EXISTS main_database_writes (table_name TEXT NOT NULL, operation TEXT NOT NULL)');
        $db->exec('DELETE FROM temp.main_database_writes');
        // A shadow table of a full-text index is left out. SQLite lets it take a trigger, but the
        // index writes it from inside the statement that writes the index's own table, and a
        // PHP process that added a title or an entry with such a trigger in place ended without
        // a word. The index's own table is counted.
        $result = $db->query(
            "SELECT t.name FROM main.sqlite_master t WHERE t.type = 'table' AND t.name NOT LIKE 'sqlite_%' AND t.sql NOT LIKE 'CREATE VIRTUAL%'
                AND NOT EXISTS (SELECT 1 FROM main.sqlite_master v WHERE v.type = 'table' AND v.sql LIKE 'CREATE VIRTUAL%' AND substr(t.name, 1, length(v.name) + 1) = v.name || '_')",
        );
        $tables = [];
        if ($result !== false) {
            while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
                $tables[] = Cast::toString($row['name'] ?? '');
            }
            $result->finalize();
        }
        foreach ($tables as $table) {
            foreach (['INSERT', 'UPDATE', 'DELETE'] as $operation) {
                $trigger = 'count_' . strtolower($operation) . '_' . $table;
                @$db->exec(sprintf(
                    "CREATE TEMP TRIGGER IF NOT EXISTS \"%s\" AFTER %s ON main.\"%s\" BEGIN INSERT INTO temp.main_database_writes VALUES ('%s', '%s'); END",
                    $trigger,
                    $operation,
                    $table,
                    $table,
                    $operation,
                ));
            }
        }

        return new self($db);
    }

    /**
     * The rows written since counting started, by table and operation, such as
     * `['metadataprovider_titles UPDATE' => 2]`, in name order.
     *
     * @return array<string, int>
     */
    public function byTable(): array
    {
        $result = $this->db->query('SELECT table_name, operation, COUNT(*) AS n FROM temp.main_database_writes GROUP BY table_name, operation ORDER BY table_name, operation');
        $writes = [];
        if ($result !== false) {
            while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
                $writes[Cast::toString($row['table_name'] ?? '') . ' ' . Cast::toString($row['operation'] ?? '')] = Cast::toInt($row['n'] ?? 0);
            }
            $result->finalize();
        }

        return $writes;
    }
}
