<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V336SeriesTypes;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V336SeriesTypes.php
 *
 * V336 gives the media manager titles of a database of V335 the column of the type Sonarr gives a
 * series, as a fresh database has it, empty for each series until Sonarr is read, keeps every row,
 * and adds nothing on a second run.
 */
final class V336SeriesTypesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('series-types');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheStepGivesADatabaseOfV335TheColumnAFreshOneHasAndKeepsEveryRow(): void
    {
        $fresh = $this->column();
        self::assertSame('TEXT', $fresh, 'A fresh database has the column.');
        $this->exec('ALTER TABLE mediamanager_titles DROP COLUMN series_type');
        $this->exec("INSERT INTO connections (id, config_key, name, type, created_at, updated_at) VALUES (4, 'sonarr_main', 'Sonarr', 'sonarr', '2026-12-01 00:00:00', '2026-12-01 00:00:00')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '/tv/Show', 'series', '2026-12-01 00:00:00', '2026-12-01 00:00:00')");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, title, created_at, updated_at)
                     VALUES (1, 4, 'sonarr', '900', 'Show', '2026-12-01 00:00:00', '2026-12-01 00:00:00')");
        $step = new V336SeriesTypes();
        self::assertSame(336, $step->targetVersion());

        self::assertTrue($this->apply($step));
        self::assertSame($fresh, $this->column());
        $result = $this->db->query('SELECT title, remote_id, series_type FROM mediamanager_titles');
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertSame(['title' => 'Show', 'remote_id' => '900', 'series_type' => null], $row, 'The row is kept, and its type waits for the next read.');

        self::assertTrue($this->apply($step), 'A second run adds nothing.');
        self::assertSame($fresh, $this->column());
    }

    /** The type of the column, or null where the table has none. */
    private function column(): ?string
    {
        $result = $this->db->query("SELECT type FROM pragma_table_info('mediamanager_titles') WHERE name = 'series_type'");
        $row = $result === false ? false : $result->fetchArray(SQLITE3_ASSOC);

        return is_array($row) ? RowCast::string($row['type'] ?? null) : null;
    }

    private function apply(V336SeriesTypes $step): bool
    {
        $logger = self::createStub(LoggerInterface::class);

        return $step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess();
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
