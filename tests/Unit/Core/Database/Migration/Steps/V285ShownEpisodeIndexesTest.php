<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V285ShownEpisodeIndexes;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V285ShownEpisodeIndexes.php
 *
 * V285 gives a database of V284, whose two indexes of `mediaserver_entries` hold only the columns
 * they find rows by, the wider indexes a fresh database has, under the same names, and keeps every
 * row. A second run finds both in their new shape and makes neither again.
 */
final class V285ShownEpisodeIndexesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const array INDEXES = ['idx_mediaserver_entries_media_entry', 'idx_mediaserver_entries_shown_episode'];

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('shown-episode-indexes');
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

    public function testTheStepNamesItsOwnIndexes(): void
    {
        $file = (new \ReflectionClass(V285ShownEpisodeIndexes::class))->getFileName();
        self::assertIsString($file);
        $source = (string) file_get_contents($file);

        self::assertStringNotContainsString('CurrentSchema::SHOWN_EPISODE_INDEX,', $source, 'The step reads the live index.');
        self::assertStringNotContainsString('CurrentSchema::MEDIASERVER_ENTRY_INDEX,', $source, 'The step reads the live index.');
        self::assertStringContainsString('private const array INDEXES', $source);
    }

    public function testTheStepGivesADatabaseOfV284TheIndexesAFreshOneHasAndKeepsEveryRow(): void
    {
        $fresh = $this->indexes();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex-2', 'Plex', 'plex')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Some Show', '/tv/Some Show', 'series', 'now', 'now')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (11, 1, 1, 'now', 'now')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (101, 11, 1, 1, 'now', 'now'), (102, 11, 1, 2, 'now', 'now')");
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, shown_episode, shown_episode_since, created_at, updated_at)
            VALUES (101, 2, 'plex', '1', NULL, NULL, 'now', 'now'), (102, 2, 'plex', '2', 'another', '2026-12-03 10:00:00', 'now', 'now')");
        $this->becomeV284();
        self::assertNotSame($fresh, $this->indexes());
        $rows = $this->rows();
        $logger = self::createStub(LoggerInterface::class);
        $step = new V285ShownEpisodeIndexes();
        self::assertSame(285, $step->targetVersion());

        self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess());
        self::assertSame($fresh, $this->indexes());
        self::assertSame($rows, $this->rows(), 'No row changed.');
        self::assertSame('ok', $this->db->querySingle('PRAGMA integrity_check'));

        $pages = $this->rootPages();
        self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess());
        self::assertSame($pages, $this->rootPages(), 'A second run makes neither index again.');
        self::assertFalse($this->db->inTransaction());
    }

    /** Gives the fresh database the two indexes as V210 and V92 made them. */
    private function becomeV284(): void
    {
        $this->exec('DROP INDEX idx_mediaserver_entries_shown_episode');
        $this->exec('DROP INDEX idx_mediaserver_entries_media_entry');
        $this->exec('CREATE INDEX idx_mediaserver_entries_shown_episode
        ON mediaserver_entries(shown_episode, connection_id) WHERE shown_episode IS NOT NULL');
        $this->exec('CREATE INDEX idx_mediaserver_entries_media_entry ON mediaserver_entries(media_entry_id)');
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $sql);
    }

    /** @return array<string, string> The SQL of the two indexes, by name. */
    private function indexes(): array
    {
        return $this->column("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND name IN ('" . implode("', '", self::INDEXES) . "') ORDER BY name");
    }

    /** @return array<string, string> The first page of each of the two indexes, which moves when an index is made again. */
    private function rootPages(): array
    {
        return $this->column("SELECT name, rootpage FROM sqlite_master WHERE type = 'index' AND name IN ('" . implode("', '", self::INDEXES) . "') ORDER BY name");
    }

    /** @return array<string, string> Each row of `mediaserver_entries` by id, as text. */
    private function rows(): array
    {
        return $this->column("SELECT id, media_entry_id || ' ' || connection_id || ' ' || COALESCE(shown_episode, '') || ' ' || COALESCE(shown_episode_since, '') FROM mediaserver_entries ORDER BY id");
    }

    /** @return array<string, string> */
    private function column(string $sql): array
    {
        $rows = $this->db->query($sql);
        self::assertNotFalse($rows);
        $out = [];
        while ($row = $rows->fetchArray(SQLITE3_NUM)) {
            $out[RowCast::string($row[0])] = RowCast::string($row[1]);
        }
        $rows->finalize();

        return $out;
    }
}
