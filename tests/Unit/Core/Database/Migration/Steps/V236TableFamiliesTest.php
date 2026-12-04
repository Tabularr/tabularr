<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V236TableFamilies;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\NamesBeforeTableFamilies;
use Tests\Support\TableFamilyStepCheck;

/** V236 renames the main tables and columns outside their family, and every row and statistic stays. */
final class V236TableFamiliesTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        NamesBeforeTableFamilies::main($this->db);
        $this->exec('PRAGMA foreign_keys = OFF');
        foreach (array_keys(V236TableFamilies::TABLES) as $table) {
            TableFamilyStepCheck::seedOneRow($this->db, 'main', $table);
        }
        $this->exec("INSERT INTO connection_versions (connection_key, version, met_refreshes_json, seen_at) VALUES ('sonarr', '4', '[]', 'now')");
        $this->exec("INSERT INTO people (name, plex_person_key, created_at, updated_at) VALUES ('A', '/library/people/1', 'now', 'now')");
        $this->exec('ANALYZE');
    }

    public function testItTargetsTwoHundredThirtySix(): void
    {
        self::assertSame(236, (new V236TableFamilies())->targetVersion());
        self::assertNotSame('', (new V236TableFamilies())->describe());
    }

    public function testEveryRowAndStatisticGoesWithItsTable(): void
    {
        $old = array_keys(V236TableFamilies::TABLES);
        $new = array_values(V236TableFamilies::TABLES);
        $statistics = TableFamilyStepCheck::statistics($this->db, 'main', [...$old, 'people']);
        self::assertNotSame([], $statistics);

        $this->apply();

        foreach (V236TableFamilies::TABLES as $was => $is) {
            self::assertSame([['n' => 1]], $this->rows("SELECT COUNT(*) AS n FROM {$is}"), $is);
            self::assertSame([], $this->rows("SELECT name FROM sqlite_master WHERE name = '{$was}'"));
        }
        self::assertSame([['remote_id' => 1]], $this->rows('SELECT remote_id FROM mediamanager_custom_formats'));
        self::assertSame([['owed_at' => 'recorded_at']], $this->rows('SELECT owed_at FROM scan_owed_merges'));
        self::assertSame([['connection_config_key' => 'sonarr']], $this->rows('SELECT connection_config_key FROM connection_versions'));
        self::assertSame([['mediaserver_person_key' => '/library/people/1']], $this->rows('SELECT mediaserver_person_key FROM people'));
        $renamed = [];
        foreach ($statistics as $key => $stat) {
            [$table, $index] = explode('/', $key, 2);
            $index = str_replace(['plex_person_key', ...$old], ['mediaserver_person_key', ...$new], $index);
            $renamed[(V236TableFamilies::TABLES[$table] ?? $table) . '/' . $index] = $stat;
        }
        ksort($renamed);
        self::assertSame($renamed, TableFamilyStepCheck::statistics($this->db, 'main', [...$new, 'people']));
    }

    public function testTheTablesAndIndexesReadAsAFreshBuildsDo(): void
    {
        $this->apply();

        $fresh = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($fresh);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $this->logger)))->create();
        $tables = [...array_values(V236TableFamilies::TABLES), ...array_keys(V236TableFamilies::COLUMNS)];

        self::assertSame(TableFamilyStepCheck::definitions($fresh, 'main', $tables), TableFamilyStepCheck::definitions($this->db, 'main', $tables));
        $fresh->close();
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->apply();
        $before = TableFamilyStepCheck::definitions($this->db, 'main', array_values(V236TableFamilies::TABLES));

        $this->apply();

        self::assertSame($before, TableFamilyStepCheck::definitions($this->db, 'main', array_values(V236TableFamilies::TABLES)));
    }

    private function apply(): void
    {
        $result = (new V236TableFamilies())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }
}
