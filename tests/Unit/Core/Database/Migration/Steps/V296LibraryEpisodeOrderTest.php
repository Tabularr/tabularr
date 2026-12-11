<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V296LibraryEpisodeOrder;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V296LibraryEpisodeOrder.php
 *
 * V296 gives the media server libraries of a database of V295 the column of their episode order,
 * as a fresh database has it, empty for each library until the next reading of the server, keeps
 * every row, and adds nothing on a second run.
 */
final class V296LibraryEpisodeOrderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('library-episode-order');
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

    public function testTheStepGivesADatabaseOfV295TheColumnAFreshOneHasAndKeepsEveryRow(): void
    {
        $fresh = $this->column();
        self::assertSame('TEXT', $fresh, 'A fresh database has the column.');
        // A database of V295 counts no change to the column, which V320 adds to the update trigger, so the trigger goes with it.
        $this->exec('DROP TRIGGER app_table_changes_mediaserver_libraries_updated');
        $this->exec('ALTER TABLE mediaserver_libraries DROP COLUMN episode_order');
        $this->exec("INSERT INTO connections (id, config_key, name, type, created_at, updated_at) VALUES (4, 'plex_main', 'Plex', 'plex', '2026-12-01 00:00:00', '2026-12-01 00:00:00')");
        $this->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, library_type, last_walked_at, created_at, updated_at)
                     VALUES (4, 'plex', '2', 'Series', 'show', '2026-12-01 00:00:00', '2026-12-01 00:00:00', '2026-12-01 00:00:00')");
        $step = new V296LibraryEpisodeOrder();
        self::assertSame(296, $step->targetVersion());

        self::assertTrue($this->apply($step));
        self::assertSame($fresh, $this->column());
        $result = $this->db->query('SELECT title, episode_order FROM mediaserver_libraries');
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertSame(['title' => 'Series', 'episode_order' => null], $row, 'The row is kept, and its order waits for the next reading.');

        self::assertTrue($this->apply($step), 'A second run adds nothing.');
        self::assertSame($fresh, $this->column());
    }

    /** The type of the column, or null where the table has none. */
    private function column(): ?string
    {
        $result = $this->db->query("SELECT type FROM pragma_table_info('mediaserver_libraries') WHERE name = 'episode_order'");
        $row = $result === false ? false : $result->fetchArray(SQLITE3_ASSOC);

        return is_array($row) ? RowCast::string($row['type'] ?? null) : null;
    }

    private function apply(V296LibraryEpisodeOrder $step): bool
    {
        $logger = self::createStub(LoggerInterface::class);

        return $step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess();
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
