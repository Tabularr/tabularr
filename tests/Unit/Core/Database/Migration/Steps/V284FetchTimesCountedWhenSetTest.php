<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V284FetchTimesCountedWhenSet;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\EpisodeMapOnTheProviderRow;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V284FetchTimesCountedWhenSet.php
 *
 * V284 gives a database of V283, whose three provider tables count every update and whose
 * provider titles have no `fetched` or `episodes_fetched`, the columns, the counted columns, and
 * the triggers a fresh database has. It moves the count of each of the three tables once, so no
 * worker keeps a value read under the old columns, and a second run changes nothing.
 */
final class V284FetchTimesCountedWhenSetTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const array TABLES = ['metadataprovider_titles', 'metadataprovider_episode_orders', 'metadataprovider_volumes'];

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('fetch-times-counted-when-set');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
        // The step was written against the provider row that held the episode map's counts until V373.
        EpisodeMapOnTheProviderRow::whole($this->db);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheStepNamesItsOwnTablesAndColumns(): void
    {
        $file = (new \ReflectionClass(V284FetchTimesCountedWhenSet::class))->getFileName();
        self::assertIsString($file);
        $source = (string) file_get_contents($file);

        self::assertStringNotContainsString('TableChangeCounts::MAIN', $source, 'The step reads the live list of watched tables.');
        self::assertStringNotContainsString('CurrentSchema::PROVIDER_FETCHED_COLUMNS,', $source, 'The step reads the live list of generated columns.');
        self::assertStringContainsString('private const array TABLES', $source);
    }

    public function testTheStepGivesADatabaseOfV283WhatAFreshOneHas(): void
    {
        $fresh = ['objects' => $this->countObjects(), 'columns' => $this->titleColumns()];
        $this->becomeV283();
        self::assertNotSame($fresh['columns'], $this->titleColumns());
        $before = $this->counts();
        $logger = self::createStub(LoggerInterface::class);
        $step = new V284FetchTimesCountedWhenSet();
        self::assertSame(284, $step->targetVersion());

        self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess());
        $after = $this->counts();
        self::assertSame($fresh, ['objects' => $this->countObjects(), 'columns' => $this->titleColumns()]);
        foreach (self::TABLES as $table) {
            self::assertSame($before[$table]['changes'] + 1, $after[$table]['changes'], $table . ' moved once.');
            self::assertSame(implode(',', $table === 'metadataprovider_titles' ? EpisodeMapOnTheProviderRow::COUNTED : TableChangeCounts::MAIN[$table]['columns']), $after[$table]['columns'], $table);
            unset($before[$table], $after[$table]);
        }
        self::assertSame($before, $after, 'No other table moved.');

        $counts = $this->counts();
        self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess());
        self::assertSame($counts, $this->counts(), 'A second run moves nothing.');
        self::assertSame($fresh['objects'], $this->countObjects());
    }

    /** Gives the fresh database the shape V279 left: every update of the three tables counted, and no generated columns. */
    private function becomeV283(): void
    {
        foreach (self::TABLES as $table) {
            self::assertTrue($this->db->exec('DROP TRIGGER app_table_changes_' . $table . '_updated'));
            self::assertTrue($this->db->exec("UPDATE app_table_changes SET columns = NULL WHERE name = '" . $table . "'"));
        }
        foreach (TableChangeCounts::statements(array_fill_keys(self::TABLES, ['columns' => null, 'inserts' => false])) as $sql) {
            self::assertTrue($this->db->exec($sql), $sql);
        }
        // V293's index of the fetched rows reads the generated column, and a database of V283 has
        // neither.
        self::assertTrue($this->db->exec('DROP INDEX idx_metadataprovider_titles_fetched'));
        foreach (array_keys(CurrentSchema::PROVIDER_FETCHED_COLUMNS) as $column) {
            self::assertTrue($this->db->exec('ALTER TABLE metadataprovider_titles DROP COLUMN ' . $column));
        }
    }

    /**
     * The columns of `metadataprovider_titles`, generated ones included, with their types. A column
     * a later step adds is left out, because the fresh database this test strips back to V283 has it
     * before the columns the step adds again, where a database that migrates has it after them.
     *
     * @return list<string>
     */
    private function titleColumns(): array
    {
        $rows = $this->db->query("SELECT name || ' ' || type || ' ' || hidden AS c, name FROM pragma_table_xinfo('metadataprovider_titles') ORDER BY cid");
        self::assertNotFalse($rows);
        $columns = [];
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            if (RowCast::string($row['name']) !== CurrentSchema::EPISODE_ORDER_SPECIALS_COLUMNS['metadataprovider_titles']) {
                $columns[] = RowCast::string($row['c']);
            }
        }
        $rows->finalize();
        // The episode map's columns come back after the generated ones in the database before V373, so
        // the columns are compared by name and type, not by their place.
        sort($columns);

        return $columns;
    }

    /** @return array<string, array{changes: int, columns: ?string}> Each watched table's count and counted columns. */
    private function counts(): array
    {
        $rows = $this->db->query('SELECT name, changes, columns FROM app_table_changes ORDER BY name');
        self::assertNotFalse($rows);
        $counts = [];
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $counts[RowCast::string($row['name'])] = ['changes' => RowCast::int($row['changes']), 'columns' => RowCast::nullableString($row['columns'])];
        }
        $rows->finalize();

        return $counts;
    }

    /** @return array<string, string> The SQL of the counting table and its triggers, by name. */
    private function countObjects(): array
    {
        $rows = $this->db->query("SELECT name, sql FROM sqlite_master WHERE name = 'app_table_changes' OR name GLOB 'app_table_changes_*' ORDER BY name");
        self::assertNotFalse($rows);
        $objects = [];
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $objects[RowCast::string($row['name'])] = RowCast::string($row['sql']);
        }
        $rows->finalize();

        return $objects;
    }
}
