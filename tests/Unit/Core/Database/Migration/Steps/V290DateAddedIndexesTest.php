<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V290DateAddedIndexes;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V290DateAddedIndexes.php
 *
 * V290 gives a database of V289 the five indexes on the date a media server or a Servarr app added
 * a row, as a fresh database has them, and keeps every row. A second run makes none of them again.
 */
final class V290DateAddedIndexesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const array INDEXES = ['idx_mediamanager_files_added', 'idx_mediamanager_titles_added', 'idx_mediaserver_entries_added', 'idx_mediaserver_titles_added', 'idx_mediaserver_volumes_added'];

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('date-added-indexes');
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
        $file = (new \ReflectionClass(V290DateAddedIndexes::class))->getFileName();
        self::assertIsString($file);
        $source = (string) file_get_contents($file);

        self::assertStringNotContainsString('CurrentSchema::SERVER_ADDED_INDEXES,', $source, 'The step reads the live indexes.');
        self::assertStringContainsString('private const array INDEXES', $source);
    }

    public function testTheStepGivesADatabaseOfV289TheIndexesAFreshOneHasAndKeepsEveryRow(): void
    {
        $fresh = $this->indexes();
        self::assertSame(self::INDEXES, array_keys($fresh), 'A fresh database lacks an index of the dates added.');
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex-2', 'Plex', 'plex')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Some Show', '/tv/Some Show', 'series', 'now', 'now')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, remote_added_at, created_at, updated_at) VALUES (1, 2, 'plex', '1', '2026-12-01 10:00:00', 'now', 'now')");
        foreach (self::INDEXES as $index) {
            $this->exec('DROP INDEX ' . $index);
        }
        $rows = $this->rows();
        $logger = self::createStub(LoggerInterface::class);
        $step = new V290DateAddedIndexes();
        self::assertSame(290, $step->targetVersion());

        self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess());
        self::assertSame($fresh, $this->indexes());
        self::assertSame($rows, $this->rows(), 'No row changed.');

        $pages = $this->indexes(rootPage: true);
        self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess());
        self::assertSame($pages, $this->indexes(rootPage: true), 'A second run made an index again.');
        self::assertFalse($this->db->inTransaction());
    }

    /**
     * Each index of the dates added, by name, with its DDL or, with `$rootPage`, the page it starts
     * on, which a second build would move.
     *
     * @return array<string, string>
     */
    private function indexes(bool $rootPage = false): array
    {
        $result = $this->db->query("SELECT name, sql, rootpage FROM sqlite_master WHERE type = 'index' AND name LIKE 'idx_%_added' ORDER BY name");
        self::assertNotFalse($result);
        $indexes = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $indexes[RowCast::string($row['name'] ?? null)] = RowCast::string($rootPage ? ($row['rootpage'] ?? null) : ($row['sql'] ?? null));
        }

        return $indexes;
    }

    /** @return list<string> The server's title rows, as text. */
    private function rows(): array
    {
        $result = $this->db->query('SELECT id, media_title_id, connection_id, remote_added_at FROM mediaserver_titles ORDER BY id');
        self::assertNotFalse($result);
        $rows = [];
        while (is_array($row = $result->fetchArray(SQLITE3_NUM))) {
            $rows[] = implode('|', array_map(RowCast::string(...), $row));
        }

        return $rows;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
