<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\Migration\RuntimeSteps\R60TableFamilies;
use App\Core\Database\Migration\Steps\V236TableFamilies;
use App\Core\Database\Schema\SchemaRenames;
use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\Assert;

/**
 * Gives a freshly built database the table, column, and index names it had before
 * {@see V236TableFamilies} and {@see R60TableFamilies}, so a test of an older step meets the
 * names that step was written against.
 */
final class NamesBeforeTableFamilies
{
    public static function main(SqliteConnection $db): void
    {
        // The merge debts had a table of their own until V350OwedWork moved them into the owed
        // work ledger, so an older database holds that table and none of the ledger's, and the owed
        // tables V363 moved into the ledger after it.
        OwedWorkViews::drop($db);
        OwedTablesBeforeTheLedger::create($db);
        foreach (['DROP TABLE IF EXISTS scan_owed_folders', 'DROP TABLE IF EXISTS scan_owed_work_items', 'DROP TABLE IF EXISTS scan_owed_sequences',
            'CREATE TABLE IF NOT EXISTS scan_owed_merges (job_id INTEGER PRIMARY KEY, owed_at TEXT NOT NULL)'] as $statement) {
            Assert::assertTrue($db->exec($statement), $statement);
        }
        self::reverse($db, 'main', V236TableFamilies::TABLES, V236TableFamilies::COLUMNS, V236TableFamilies::INDEXES);
    }

    public static function runtime(SqliteConnection $db): void
    {
        self::reverse($db, 'runtime', R60TableFamilies::TABLES, R60TableFamilies::COLUMNS, R60TableFamilies::INDEXES);
    }

    /**
     * @param array<string, string> $tables
     * @param array<string, array<string, string>> $columns
     * @param array<string, array{name: string, create: string}> $indexes
     */
    private static function reverse(SqliteConnection $db, string $schema, array $tables, array $columns, array $indexes): void
    {
        $oldTables = array_flip($tables);
        $back = [];
        foreach ($columns as $table => $names) {
            $back[$oldTables[$table] ?? $table] = array_flip($names);
        }
        $words = $oldTables;
        foreach ($columns as $names) {
            $words += array_flip($names);
        }
        foreach ($indexes as $old => $index) {
            $words[$index['name']] = $old;
        }
        uksort($words, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $pattern = '/\b(' . implode('|', array_map(static fn(string $word): string => preg_quote($word, '/'), array_keys($words))) . ')\b/';
        $oldIndexes = [];
        foreach ($indexes as $old => $index) {
            $oldIndexes[$index['name']] = [
                'name'   => $old,
                'create' => (string) preg_replace_callback($pattern, static fn(array $match): string => $words[$match[1]], $index['create']),
            ];
        }

        $reversed = (new SchemaRenames())->apply($db, $schema, $oldTables, $back, $oldIndexes);
        Assert::assertTrue($reversed->isSuccess(), $reversed->getMessage());
    }
}
