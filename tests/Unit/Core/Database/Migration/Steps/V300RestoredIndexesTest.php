<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V300RestoredIndexes;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V300RestoredIndexes.php
 *
 * V300 gives a database of V299 the three indexes a fresh database has again, each analyzed, and keeps
 * every row. A second run makes no index again.
 */
final class V300RestoredIndexesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const array INDEXES = [
        'idx_media_files_fast_live',
        'idx_mediainfo_audio_tracks_media_file_id',
        'idx_ui_presets_kind_hidden',
    ];

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('restored-indexes');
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
        $file = (new \ReflectionClass(V300RestoredIndexes::class))->getFileName();
        self::assertIsString($file);

        self::assertStringContainsString('private const array INDEXES', (string) file_get_contents($file));
    }

    public function testTheStepGivesADatabaseOfV299TheIndexesAFreshOneHasWithTheirStatisticsAndKeepsEveryRow(): void
    {
        $fresh = $this->indexes();
        self::assertSame(self::INDEXES, array_keys($fresh), 'A fresh database has the indexes.');
        $this->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (1, '/m/A/a.mkv', 'a.mkv', 'mkv', 10, 100, 'now'), (2, '/m/B/b.mkv', 'b.mkv', 'mkv', 20, 200, 'now')");
        foreach (self::INDEXES as $index) {
            $this->exec('DROP INDEX ' . $index);
        }
        self::assertSame([], $this->indexes());
        $rows = $this->rows();
        $logger = self::createStub(LoggerInterface::class);
        $step = new V300RestoredIndexes();
        self::assertSame(300, $step->targetVersion());

        self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess());
        self::assertSame($fresh, $this->indexes());
        self::assertSame($rows, $this->rows(), 'No row changed.');
        self::assertSame('2 1 1 1', $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE idx = 'idx_media_files_fast_live'"), 'The step analyzed the index of the two live files.');
        self::assertSame('ok', $this->db->querySingle('PRAGMA integrity_check'));

        $pages = $this->rootPages();
        self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess());
        self::assertSame($pages, $this->rootPages(), 'A second run makes no index again.');
        self::assertFalse($this->db->inTransaction());
    }

    /** @return array<string, string> Each index that exists, by name, with its DDL. */
    private function indexes(): array
    {
        $out = [];
        foreach ($this->named('sql') as $name => $sql) {
            $out[$name] = RowCast::string($sql);
        }

        return $out;
    }

    /** @return array<string, int> Each index's root page, which moves only when the index is made again. */
    private function rootPages(): array
    {
        $out = [];
        foreach ($this->named('rootpage') as $name => $page) {
            $out[$name] = RowCast::int($page);
        }

        return $out;
    }

    /** @return array<string, mixed> The column `$column` of each index of the step, by name. */
    private function named(string $column): array
    {
        $found = $this->db->query("SELECT name, {$column} FROM sqlite_master WHERE type = 'index' AND name IN ('" . implode("', '", self::INDEXES) . "') ORDER BY name");
        self::assertNotFalse($found);
        $out = [];
        while (($row = $found->fetchArray(SQLITE3_NUM)) !== false) {
            $out[RowCast::string($row[0] ?? null)] = $row[1] ?? null;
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
