<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V320MediaServerLibraryOrdersCounted;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Utils\RowCast;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V320MediaServerLibraryOrdersCounted.php
 *
 * V320 counts a change to the episode order of a media server library in the change count of
 * `mediaserver_libraries`, as a fresh database does, so the halves of Media Server: No Match, which
 * read that order, are kept until it changes, and a write of the order a library already holds
 * moves nothing. A second run changes nothing.
 */
final class V320MediaServerLibraryOrdersCountedTest extends LibraryMutationDatabaseTest
{
    public function testTheStepCountsTheTableAsAFreshDatabaseDoes(): void
    {
        $tables = (new \ReflectionClassConstant(V320MediaServerLibraryOrdersCounted::class, 'TABLES'))->getValue();
        self::assertIsArray($tables);
        self::assertSame(TableChangeCounts::MAIN['mediaserver_libraries'], $tables['mediaserver_libraries'] ?? null);
        self::assertSame(SchemaMigrator::SCHEMA_VERSION, (new V320MediaServerLibraryOrdersCounted())->targetVersion(), 'The step is the newest, so the schema version is its own.');
    }

    public function testAChangeToALibrarysEpisodeOrderMovesTheCount(): void
    {
        $fresh = $this->objects();
        $old = "'connection_id,service,remote_library_id,uuid,title,library_type,created_at,reads_nfo'";
        $this->exec('DROP TRIGGER app_table_changes_mediaserver_libraries_updated');
        $this->exec('CREATE TRIGGER app_table_changes_mediaserver_libraries_updated AFTER UPDATE OF connection_id ON mediaserver_libraries BEGIN UPDATE app_table_changes SET changes = changes + 1 WHERE name = \'mediaserver_libraries\'; END');
        $this->exec('UPDATE app_table_changes SET columns = ' . $old . " WHERE name = 'mediaserver_libraries'");
        self::assertNotSame($fresh, $this->objects());

        $step = new V320MediaServerLibraryOrdersCounted();
        foreach ([1, 2] as $run) {
            $count = $this->changes();
            self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isSuccess(), 'Run ' . $run);
            self::assertSame($fresh, $this->objects(), 'Run ' . $run);
            self::assertSame($run === 1 ? $count + 1 : $count, $this->changes(), $run === 1 ? 'The first run moves the count once, so no value read under the old columns is kept.' : 'A second run changes nothing.');
        }

        $this->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, last_walked_at, created_at, updated_at) VALUES (2, 'plex', '7', 'now', 'now', 'now')");
        $count = $this->changes();
        $this->exec("UPDATE mediaserver_libraries SET episode_order = NULL, updated_at = 'later' WHERE remote_library_id = '7'");
        self::assertSame($count, $this->changes(), 'A write of the order the library already holds moves nothing.');
        $this->exec("UPDATE mediaserver_libraries SET episode_order = 'tvdbAiring' WHERE remote_library_id = '7'");
        self::assertSame($count + 1, $this->changes(), 'A new order moves the count.');
    }

    private function changes(): int
    {
        return RowCast::int($this->db->querySingle("SELECT changes FROM app_table_changes WHERE name = 'mediaserver_libraries'"));
    }

    /** @return list<string> */
    private function objects(): array
    {
        return array_map(
            static fn(array $row): string => RowCast::string($row['name'] ?? null) . ' ' . RowCast::string($row['sql'] ?? null),
            $this->rows("SELECT name, sql FROM sqlite_master WHERE name LIKE 'app_table_changes_mediaserver_libraries%' UNION ALL SELECT name, columns FROM app_table_changes WHERE name = 'mediaserver_libraries' ORDER BY 1"),
        );
    }
}
