<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V298FileNameSearchIndex;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V298FileNameSearchIndex.php
 *
 * V298 gives a database of V297 the trigram index of the file names and its triggers, as a fresh
 * database has them, fills it with every file it holds, and keeps every row. The triggers keep the
 * index in step with each insert, rename, and delete of a file. A second run fills nothing again.
 */
final class V298FileNameSearchIndexTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const array OBJECTS = ['fts5_search_file_names', 'fts5_search_file_names_ad', 'fts5_search_file_names_ai', 'fts5_search_file_names_au'];

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('file-name-search-index');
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

    public function testTheStepNamesItsOwnIndexAndTriggers(): void
    {
        $file = (new \ReflectionClass(V298FileNameSearchIndex::class))->getFileName();
        self::assertIsString($file);
        $source = (string) file_get_contents($file);

        self::assertStringNotContainsString('GeneralSearchIndexSchema::fileNameDdl()', preg_replace('/\/\*\*.*?\*\//s', '', $source) ?? '', 'The step reads the live DDL.');
        self::assertStringContainsString('private const string INDEX', $source);
        self::assertStringContainsString('private const array TRIGGERS', $source);
    }

    public function testTheStepGivesADatabaseOfV297TheIndexAFreshOneHasFilledWithEveryFileAndKeepsEveryRow(): void
    {
        $fresh = $this->objects();
        self::assertSame(self::OBJECTS, array_keys($fresh), 'A fresh database has the index and its triggers.');
        $this->insertFiles();
        foreach (self::OBJECTS as $name) {
            $this->exec(str_starts_with($name, 'fts5_search_file_names_') ? 'DROP TRIGGER ' . $name : 'DROP TABLE ' . $name);
        }
        self::assertSame([], $this->objects());
        $rows = $this->rows();
        $logger = self::createStub(LoggerInterface::class);
        $step = new V298FileNameSearchIndex();
        self::assertSame(298, $step->targetVersion());

        self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess());
        self::assertSame(self::squeezed($fresh), self::squeezed($this->objects()));
        self::assertSame($rows, $this->rows(), 'No row changed.');
        self::assertSame([1, 3], $this->found('"batman"'), 'The step filled the index with the files it found.');
        self::assertSame([2], $this->found('"office"'));
        self::assertSame('ok', $this->db->querySingle('PRAGMA integrity_check'));
        $this->exec("INSERT INTO fts5_search_file_names(fts5_search_file_names, rank) VALUES ('integrity-check', 1)");

        $this->exec("DELETE FROM media_files WHERE id = 3");
        self::assertTrue($step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess());
        self::assertSame([1], $this->found('"batman"'), 'A second run fills nothing again, and the trigger took the file out.');
        self::assertFalse($this->db->inTransaction());
    }

    public function testTheTriggersKeepTheIndexInStepWithEachInsertRenameAndDelete(): void
    {
        $this->insertFiles();
        self::assertSame([1, 3], $this->found('"batman"'));

        $this->exec("UPDATE media_files SET filename = 'Superman (1978).mkv' WHERE id = 1");
        $this->exec('UPDATE media_files SET file_size = 2048 WHERE id = 3');
        self::assertSame([3], $this->found('"batman"'), 'A renamed file leaves the words of its old name.');
        self::assertSame([1], $this->found('"superman"'));

        $this->exec('DELETE FROM media_files WHERE id = 3');
        self::assertSame([], $this->found('"batman"'));
        self::assertSame([2], $this->found('"the office" AND "s01e01"'), 'A phrase of a name is found whole.');
        self::assertSame([], $this->found('"office s01"'), 'A phrase is found only as the name spells it.');
        $this->exec("INSERT INTO fts5_search_file_names(fts5_search_file_names, rank) VALUES ('integrity-check', 1)");
    }

    private function insertFiles(): void
    {
        $this->exec("INSERT INTO libraries (id, name) VALUES (1, 'Videos')");
        $this->exec("INSERT INTO media_files (id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (1, 1, '/m/Batman (1989)/Batman (1989).mkv', 'Batman (1989).mkv', 'mkv', 1, 1, 'now'),
            (2, 1, '/m/The Office/The Office - S01E01.mkv', 'The Office - S01E01.mkv', 'mkv', 1, 1, 'now'),
            (3, 1, '/m/Batman Begins (2005)/Batman Begins (2005).mkv', 'Batman Begins (2005).mkv', 'mkv', 1, 1, 'now')");
    }

    /** @return list<int> The files whose name the index finds for `$query`, by id. */
    private function found(string $query): array
    {
        $statement = $this->db->prepare('SELECT rowid FROM fts5_search_file_names WHERE fts5_search_file_names MATCH :query ORDER BY rowid');
        self::assertNotFalse($statement, $this->db->lastErrorMsg());
        $statement->bindValue(':query', $query, SQLITE3_TEXT);
        $rows = $statement->execute();
        self::assertNotFalse($rows, $this->db->lastErrorMsg());
        $out = [];
        while (($row = $rows->fetchArray(SQLITE3_NUM)) !== false) {
            $out[] = RowCast::int($row[0] ?? null);
        }

        return $out;
    }

    /** @return array<string, string> The index and its triggers, when they exist, by name, with their DDL. */
    private function objects(): array
    {
        $found = $this->db->query("SELECT name, sql FROM sqlite_master WHERE name IN ('" . implode("', '", self::OBJECTS) . "') ORDER BY name");
        self::assertNotFalse($found);
        $out = [];
        while (($row = $found->fetchArray(SQLITE3_NUM)) !== false) {
            $out[RowCast::string($row[0] ?? null)] = RowCast::string($row[1] ?? null);
        }

        return $out;
    }

    /**
     * The DDL with its runs of white space made one space, because the step's copy is indented as
     * its class is.
     *
     * @param array<string, string> $objects
     * @return array<string, string>
     */
    private static function squeezed(array $objects): array
    {
        return array_map(static fn(string $sql): string => (string) preg_replace('/\s+/', ' ', $sql), $objects);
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
