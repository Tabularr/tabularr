<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V351LibrariesAndConnectionsKeepTheirSettings;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V351LibrariesAndConnectionsKeepTheirSettings.php
 *
 * The step gives the libraries, their paths, and the connections a place for every setting and an
 * order, keeps every row and its id, and deletes the app settings of the retired config.json sync
 * and no other. A second run changes nothing.
 */
final class V351LibrariesAndConnectionsKeepTheirSettingsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-12-18 00:00:00';

    private MainDatabase $main;

    private SqliteConnection $db;

    private SchemaDdlOperations $ddl;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('libraries-and-connections-keep-their-settings');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        $this->ddl = new SchemaDdlOperations($this->main, $logger);
        (new CurrentSchema($this->main, $this->ddl))->create();
        // The tables as schema 350 left them.
        foreach (V351LibrariesAndConnectionsKeepTheirSettings::TABLES as $table) {
            self::assertTrue($this->db->exec("ALTER TABLE {$table} DROP COLUMN settings_json"), $this->db->lastErrorMsg());
            self::assertTrue($this->db->exec("ALTER TABLE {$table} DROP COLUMN position"), $this->db->lastErrorMsg());
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheStepKeepsEveryRowInItsOrderAndDeletesOnlyTheRetiredSettings(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type, created_at, updated_at) VALUES (7, 'plex', 'Plex', 'plex', '" . self::NOW . "', '" . self::NOW . "'), (3, 'radarr', 'Radarr', 'radarr', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO libraries (id, config_key, name, created_at, updated_at) VALUES (5, 'movies', 'Movies', '" . self::NOW . "', '" . self::NOW . "'), (2, 'shows', 'Shows', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO library_paths (id, library_id, path, media_type, created_at, updated_at) VALUES (9, 5, '/media/Movies', 'movie', '" . self::NOW . "', '" . self::NOW . "')");
        foreach ([...V351LibrariesAndConnectionsKeepTheirSettings::RETIRED_SETTINGS, 'config_sync.path_choices_hash', 'backup.retention_count'] as $key) {
            $this->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('{$key}', '1')");
        }

        $first = (new V351LibrariesAndConnectionsKeepTheirSettings())->apply($this->db, $this->ddl, self::createStub(LoggerInterface::class));
        self::assertTrue($first->isSuccess(), $first->getMessage());
        $after = $this->state();
        $second = (new V351LibrariesAndConnectionsKeepTheirSettings())->apply($this->db, $this->ddl, self::createStub(LoggerInterface::class));
        self::assertTrue($second->isSuccess(), $second->getMessage());

        self::assertSame([
            'connections'   => ['3 radarr {} 3', '7 plex {} 7'],
            'libraries'     => ['2 shows {} 2', '5 movies {} 5'],
            'library_paths' => ['9 /media/Movies {} 9'],
            'settings'      => ['backup.retention_count', 'config_sync.path_choices_hash'],
        ], $after);
        self::assertSame($after, $this->state(), 'A second run changes nothing.');
    }

    /** @return array<string, list<string>> */
    private function state(): array
    {
        return [
            'connections'   => $this->rows("SELECT id || ' ' || config_key || ' ' || settings_json || ' ' || position FROM connections ORDER BY id"),
            'libraries'     => $this->rows("SELECT id || ' ' || config_key || ' ' || settings_json || ' ' || position FROM libraries ORDER BY id"),
            'library_paths' => $this->rows("SELECT id || ' ' || path || ' ' || settings_json || ' ' || position FROM library_paths ORDER BY id"),
            'settings'      => $this->rows("SELECT setting_key FROM app_settings WHERE setting_key LIKE 'config_sync.%' OR setting_key = 'backup.retention_count' ORDER BY setting_key"),
        ];
    }

    /** @return list<string> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = \App\Core\Utils\Cast::toString($row[0] ?? '');
        }

        return $rows;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg() . ' in ' . $sql);
    }
}
