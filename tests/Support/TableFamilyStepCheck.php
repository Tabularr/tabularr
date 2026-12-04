<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\Assert;

/**
 * What the tests of the two table family steps check: one row in each renamed table, the
 * planner's statistics of each, and the text of the tables and indexes against a fresh build.
 */
final class TableFamilyStepCheck
{
    /** @var array<string, string> Values a CHECK constraint allows, by column. */
    private const array ALLOWED = ['operation' => 'add'];

    /** Writes one row into the table, each column given a value its type takes. */
    public static function seedOneRow(SqliteConnection $db, string $schema, string $table): void
    {
        $columns = [];
        $values = [];
        $info = $db->query('SELECT name, type, hidden FROM pragma_table_xinfo(\'' . $table . '\', \'' . $schema . '\')');
        Assert::assertNotFalse($info);
        while ($column = $info->fetchArray(SQLITE3_ASSOC)) {
            if (RowCast::int($column['hidden'] ?? null) !== 0) {
                continue;
            }
            $name = RowCast::string($column['name'] ?? null);
            $type = strtoupper(RowCast::string($column['type'] ?? null));
            $columns[] = '"' . $name . '"';
            $values[] = match (true) {
                isset(self::ALLOWED[$name])  => "'" . self::ALLOWED[$name] . "'",
                str_contains($type, 'INT')   => '1',
                str_contains($type, 'REAL')  => '1.5',
                str_ends_with($name, '_json') => "'[]'",
                default                      => "'" . $name . "'",
            };
        }
        $info->finalize();
        Assert::assertNotSame([], $columns, $schema . '.' . $table . ' has columns.');
        Assert::assertTrue(
            $db->exec('INSERT INTO "' . $schema . '"."' . $table . '" (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . ')'),
            $table . ': ' . $db->lastErrorMsg(),
        );
    }

    /**
     * @param list<string> $tables
     * @return array<string, string> Each statistics row of the tables, `table/index` to stat.
     */
    public static function statistics(SqliteConnection $db, string $schema, array $tables): array
    {
        $rows = [];
        $result = $db->query('SELECT tbl, idx, stat FROM "' . $schema . '".sqlite_stat1 WHERE tbl IN (\'' . implode("', '", $tables) . '\') ORDER BY tbl, idx');
        Assert::assertNotFalse($result);
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows[RowCast::string($row['tbl'] ?? null) . '/' . RowCast::nullableString($row['idx'] ?? null)] = RowCast::string($row['stat'] ?? null);
        }
        $result->finalize();

        return $rows;
    }

    /**
     * The text of the tables and of their indexes, with quotes, `IF NOT EXISTS`, the schema's
     * name, and white space folded, by name.
     *
     * @param list<string> $tables
     * @return array<string, string>
     */
    public static function definitions(SqliteConnection $db, string $schema, array $tables): array
    {
        $definitions = [];
        $result = $db->query('SELECT name, sql FROM "' . $schema . '".sqlite_master WHERE tbl_name IN (\'' . implode("', '", $tables) . '\') AND sql IS NOT NULL ORDER BY name');
        Assert::assertNotFalse($result);
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $sql = str_replace(['"', 'IF NOT EXISTS ', $schema . '.'], '', RowCast::string($row['sql'] ?? null));
            $sql = (string) preg_replace('/\s+/', ' ', $sql);
            $definitions[RowCast::string($row['name'] ?? null)] = trim((string) preg_replace('/\s*([(),])\s*/', '$1', $sql));
        }
        $result->finalize();

        return $definitions;
    }
}
