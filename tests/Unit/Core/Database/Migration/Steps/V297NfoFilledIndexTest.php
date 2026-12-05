<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V297NfoFilledIndex;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V297NfoFilledIndex.php
 *
 * V297 gives a database of V296 the index of the filled NFO files, as a fresh database has it, with
 * its statistics, and keeps every row. A second run makes the index no second time.
 */
final class V297NfoFilledIndexTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const array INDEXES = ['idx_nfo_files_filled'];

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('nfo-filled-index');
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

    public function testTheStepNamesItsOwnIndex(): void
    {
        $file = (new \ReflectionClass(V297NfoFilledIndex::class))->getFileName();
        self::assertIsString($file);
        $source = (string) file_get_contents($file);

        self::assertStringNotContainsString('NfoSchema::FILLED_INDEX;', $source, 'The step reads the live index.');
        self::assertStringContainsString('private const string INDEX', $source);
    }

    public function testTheStepGivesADatabaseOfV296TheIndexAFreshOneHasWithItsStatisticsAndKeepsEveryRow(): void
    {
        $fresh = $this->indexes();
        self::assertSame(self::INDEXES, array_keys($fresh), 'A fresh database has the index.');
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, file_size, file_mtime, created_at, updated_at) VALUES
            (1, '/m/A/movie.nfo', 'movie', 1, 1, 'now', 'now'), (2, '/m/B/movie.nfo', 'movie', 1, 1, 'now', 'now')");
        $this->exec("UPDATE nfo_files SET filled_json = '[{}]' WHERE id = 2");
        $this->exec('DROP INDEX idx_nfo_files_filled');
        self::assertSame([], $this->indexes());
        $rows = $this->rows();
        $logger = self::createStub(LoggerInterface::class);
        $step = new V297NfoFilledIndex();
        self::assertSame(297, $step->targetVersion());

        self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess());
        self::assertSame($fresh, $this->indexes());
        self::assertSame($rows, $this->rows(), 'No row changed.');
        self::assertSame('1 1', $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE idx = 'idx_nfo_files_filled'"), 'The step analyzed the index, which holds the one filled file.');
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
        $found = $this->db->query('SELECT * FROM nfo_files ORDER BY id');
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
