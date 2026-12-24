<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Schema;

use App\Core\Database\MainConnection;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\Schema\SchemaDraft;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/**
 * A new database gets each table whole.
 *
 * SQLite reads the whole schema again for each column added to a table, so a new database that
 * added 170 of them took 0.86 s where it takes 0.05 s now. Every test that builds a database paid
 * it, and the tests grew dearer with each column a schema step added.
 */
final class SchemaDraftTest extends TestCase
{
    public function testANewDatabaseAddsNoColumnToATable(): void
    {
        [$db, $schema] = $this->schema();

        [, $statements] = $db->recordingStatements($schema->create(...));

        self::assertGreaterThan(500, count($statements), 'the build ran too few statements to say anything');
        self::assertSame([], array_values(preg_grep('/^\s*ALTER TABLE/i', $statements) ?: []));
    }

    /** `ensure()` makes the tables as they were first and adds each column, as an update leaves them. */
    public function testTheTablesAreWordForWordTheOnesThatGrewColumnByColumn(): void
    {
        [$grown, $schema] = $this->schema();
        $schema->ensure();
        [$whole, $schema] = $this->schema();
        $schema->create();

        self::assertSame(self::objects($grown), self::objects($whole));
    }

    public function testItNamesOnlyTheTablesThatGetAColumnAndMakesEachOnce(): void
    {
        [, , $ddl] = $this->schema();

        $tables = array_map(
            static fn(string $sql): string => preg_match('/^CREATE TABLE IF NOT EXISTS "?(\w+)/', $sql, $match) === 1 ? $match[1] : $sql,
            SchemaDraft::wholeTables($ddl),
        );

        self::assertContains('media_titles', $tables);
        self::assertNotContains('job_inputs', $tables);
        self::assertSame($tables, array_values(array_unique($tables)));
    }

    /** @return array{SqliteConnection, CurrentSchema, SchemaDdlOperations} */
    private function schema(): array
    {
        $db = new SqliteConnection(':memory:');
        $main = self::createStub(MainConnection::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, self::createStub(LoggerInterface::class));

        return [$db, new CurrentSchema($main, $ddl), $ddl];
    }

    /** @return array<string, string> */
    private static function objects(SqliteConnection $db): array
    {
        $result = $db->query("SELECT type || ' ' || name, COALESCE(sql, '') FROM sqlite_master ORDER BY 1");
        self::assertNotFalse($result);
        $objects = [];
        while ($row = $result->fetchArray(SQLITE3_NUM)) {
            $objects[RowCast::string($row[0] ?? null)] = RowCast::string($row[1] ?? null);
        }

        return $objects;
    }
}
