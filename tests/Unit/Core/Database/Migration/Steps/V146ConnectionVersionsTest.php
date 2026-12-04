<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V146ConnectionVersions;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Every live connection gets a row with no version seen, and a deleted one gets none. */
final class V146ConnectionVersionsTest extends TestCase
{
    use AssertsResults;

    public function testItSeedsEveryLiveConnectionOnceAndKeepsWhatAProbeWrote(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT NOT NULL, deleted_at TEXT)');
        $db->exec("INSERT INTO connections (config_key, deleted_at) VALUES ('sonarr_main', NULL), ('radarr_main', NULL), ('plex_old', '2026-01-01 00:00:00')");
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        $ddl = new SchemaDdlOperations($main, $logger);
        $step = new V146ConnectionVersions();

        self::assertSame(146, $step->targetVersion());
        self::assertSucceeded($step->apply($db, $ddl, $logger));
        $db->exec("UPDATE connection_versions SET version = '5.0.0.2742' WHERE connection_key = 'sonarr_main'");
        self::assertSucceeded($step->apply($db, $ddl, $logger));

        $rows = [];
        $result = $db->query('SELECT connection_key, version, met_refreshes_json FROM connection_versions ORDER BY connection_key');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = $row;
        }
        self::assertSame([['radarr_main', '', '[]'], ['sonarr_main', '5.0.0.2742', '[]']], $rows);
        $db->close();
    }

    public function testADatabaseWithNoConnectionsTableGetsTheEmptyTable(): void
    {
        $db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);

        self::assertSucceeded((new V146ConnectionVersions())->apply($db, new SchemaDdlOperations($main, $logger), $logger));
        self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM connection_versions'));
        $db->close();
    }
}
