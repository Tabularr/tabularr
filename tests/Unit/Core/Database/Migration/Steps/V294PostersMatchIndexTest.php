<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V294PostersMatchIndex;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V294PostersMatchIndex.php
 *
 * V294 gives a database of V293 the index of the live files by media item, as a fresh database has
 * it, with its statistics, and keeps every row. The Posters view's match reads that index alone,
 * and a second run makes the index no second time.
 */
final class V294PostersMatchIndexTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const array INDEXES = ['idx_media_files_item_live'];

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('posters-match-index');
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
        $file = (new \ReflectionClass(V294PostersMatchIndex::class))->getFileName();
        self::assertIsString($file);
        $source = (string) file_get_contents($file);

        self::assertStringNotContainsString('INDEXES = CurrentSchema', $source, 'The step reads the live indexes.');
        self::assertStringNotContainsString('CurrentSchema::POSTERS_MATCH_INDEX;', $source, 'The step reads the live index.');
        self::assertStringContainsString('private const string INDEX', $source);
    }

    public function testTheStepGivesADatabaseOfV293TheIndexAFreshOneHasWithItsStatisticsAndKeepsEveryRow(): void
    {
        $fresh = $this->indexes();
        self::assertSame(self::INDEXES, array_keys($fresh), 'A fresh database has the index.');
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Beta', '/m/Beta', 'movie', 'now', 'now')");
        $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (1, 1, 'now', 'now')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (1, 1, '/m/Beta/a.mkv', 'a.mkv', 'mkv', 1, 1, 'now'), (2, 1, '/m/Beta/b.mkv', 'b.mkv', 'mkv', 1, 1, 'now')");
        $this->exec("UPDATE media_files SET deleted_at = 'now' WHERE id = 2");
        $this->exec('DROP INDEX idx_media_files_item_live');
        self::assertSame([], $this->indexes());
        $rows = $this->rows();
        $logger = self::createStub(LoggerInterface::class);
        $step = new V294PostersMatchIndex();
        self::assertSame(294, $step->targetVersion());

        self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess());
        self::assertSame($fresh, $this->indexes());
        self::assertSame($rows, $this->rows(), 'No row changed.');
        self::assertSame('1 1 1', $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE idx = 'idx_media_files_item_live'"), 'The step analyzed the index, which holds the one live file.');
        self::assertSame('ok', $this->db->querySingle('PRAGMA integrity_check'));

        $pages = $this->rootPages();
        self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess());
        self::assertSame($pages, $this->rootPages(), 'A second run makes no index again.');
        self::assertFalse($this->db->inTransaction());
    }

    /** @return array<string, string> The index, when it exists, by name, with its DDL. */
    private function indexes(): array
    {
        $found = $this->db->query("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND name IN ('" . implode("', '", self::INDEXES) . "') ORDER BY name");
        self::assertNotFalse($found);
        $out = [];
        while (($row = $found->fetchArray(SQLITE3_NUM)) !== false) {
            $out[RowCast::string($row[0] ?? null)] = RowCast::string($row[1] ?? null);
        }

        return $out;
    }

    /** @return array<string, int> Each index's root page, which moves only when the index is made again. */
    private function rootPages(): array
    {
        $found = $this->db->query("SELECT name, rootpage FROM sqlite_master WHERE type = 'index' AND name IN ('" . implode("', '", self::INDEXES) . "') ORDER BY name");
        self::assertNotFalse($found);
        $out = [];
        while (($row = $found->fetchArray(SQLITE3_NUM)) !== false) {
            $out[RowCast::string($row[0] ?? null)] = RowCast::int($row[1] ?? null);
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        $found = $this->db->query('SELECT * FROM media_files ORDER BY id');
        self::assertNotFalse($found);
        $out = [];
        while (($row = $found->fetchArray(SQLITE3_ASSOC)) !== false) {
            $out[] = $row;
        }

        return $out;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
