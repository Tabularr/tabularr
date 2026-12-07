<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V309EpisodeOrderReadAt;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V309EpisodeOrderReadAt.php
 *
 * V309 gives the media server titles of a database of V308 the column of when Tabularr last read
 * their episode order, as a fresh database has it, empty for each show until the next read, keeps
 * every row, and adds nothing on a second run.
 */
final class V309EpisodeOrderReadAtTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('episode-order-read-at');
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

    public function testTheStepGivesADatabaseOfV308TheColumnAFreshOneHasAndKeepsEveryRow(): void
    {
        $fresh = $this->column();
        self::assertSame('TEXT', $fresh, 'A fresh database has the column.');
        $this->exec('ALTER TABLE mediaserver_titles DROP COLUMN episode_order_read_at');
        $this->exec("INSERT INTO connections (id, config_key, name, type, created_at, updated_at) VALUES (4, 'plex_main', 'Plex', 'plex', '2026-12-01 00:00:00', '2026-12-01 00:00:00')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '/tv/Show', 'series', '2026-12-01 00:00:00', '2026-12-01 00:00:00')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, title, remote_episode_order, created_at, updated_at)
                     VALUES (1, 4, 'plex', '900', 'Show', 'tmdbAiring', '2026-12-01 00:00:00', '2026-12-01 00:00:00')");
        $step = new V309EpisodeOrderReadAt();
        self::assertSame(309, $step->targetVersion());

        self::assertTrue($this->apply($step));
        self::assertSame($fresh, $this->column());
        $result = $this->db->query('SELECT title, remote_episode_order, episode_order_read_at FROM mediaserver_titles');
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertSame(['title' => 'Show', 'remote_episode_order' => 'tmdbAiring', 'episode_order_read_at' => null], $row, 'The row is kept, and its read time waits for the next read.');

        self::assertTrue($this->apply($step), 'A second run adds nothing.');
        self::assertSame($fresh, $this->column());
    }

    /** The type of the column, or null where the table has none. */
    private function column(): ?string
    {
        $result = $this->db->query("SELECT type FROM pragma_table_info('mediaserver_titles') WHERE name = 'episode_order_read_at'");
        $row = $result === false ? false : $result->fetchArray(SQLITE3_ASSOC);

        return is_array($row) ? RowCast::string($row['type'] ?? null) : null;
    }

    private function apply(V309EpisodeOrderReadAt $step): bool
    {
        $logger = self::createStub(LoggerInterface::class);

        return $step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess();
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
