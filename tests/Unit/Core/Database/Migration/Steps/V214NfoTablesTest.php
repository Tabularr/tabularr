<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V214NfoTables;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\GeneralSearchIndexSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/**
 * V214 adds the NFO tables, and lets a title's name have no connection. Every name, id, statistic,
 * and sequence stays, and the search index still follows the names.
 */
final class V214NfoTablesTest extends TestCase
{
    private SqliteConnection $db;
    private SchemaDdlOperations $ddl;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->ddl = new SchemaDdlOperations($main, self::createStub(LoggerInterface::class));
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY)');
        $this->db->exec('CREATE TABLE media_entries (id INTEGER PRIMARY KEY)');
        $this->db->exec('CREATE TABLE people (id INTEGER PRIMARY KEY)');
        $this->db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY)');
        $this->db->exec('INSERT INTO media_titles VALUES (1), (2)');
        $this->db->exec('INSERT INTO connections VALUES (3)');
        // The V205 shape.
        $this->db->exec("CREATE TABLE media_title_names (id INTEGER PRIMARY KEY AUTOINCREMENT, media_title_id INTEGER NOT NULL, connection_id INTEGER NOT NULL,
            kind TEXT NOT NULL CHECK (kind IN ('original', 'alternate', 'translation')), language TEXT, name TEXT NOT NULL, name_normalized TEXT NOT NULL,
            FOREIGN KEY(media_title_id) REFERENCES media_titles(id), FOREIGN KEY(connection_id) REFERENCES connections(id))");
        foreach (CurrentSchema::TITLE_NAME_INDEXES as $sql) {
            $this->db->exec($sql);
        }
        foreach (GeneralSearchIndexSchema::ddl() as $sql) {
            if (str_contains($sql, 'title_names')) {
                $this->db->exec($sql);
            }
        }
        $this->db->exec("INSERT INTO media_title_names (id, media_title_id, connection_id, kind, language, name, name_normalized)
            VALUES (5, 1, 3, 'original', NULL, 'Amélie', 'amelie'), (6, 2, 3, 'alternate', 'fr', 'Le Fabuleux', 'le fabuleux'), (40, 1, 3, 'alternate', NULL, 'Gone', 'gone')");
        $this->db->exec('DELETE FROM media_title_names WHERE id = 40');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEveryNameStaysAndANameMayHaveNoConnection(): void
    {
        $this->db->exec('ANALYZE');
        $names = $this->rows('SELECT * FROM media_title_names ORDER BY id');
        $statistics = $this->rows("SELECT idx, stat FROM sqlite_stat1 WHERE tbl = 'media_title_names' ORDER BY idx");
        self::assertNotSame([], $statistics);

        $this->apply();
        $this->apply();

        self::assertSame($names, $this->rows('SELECT * FROM media_title_names ORDER BY id'));
        self::assertSame($statistics, $this->rows("SELECT idx, stat FROM sqlite_stat1 WHERE tbl = 'media_title_names' ORDER BY idx"));
        self::assertTrue($this->db->exec("INSERT INTO media_title_names (media_title_id, connection_id, kind, name, name_normalized) VALUES (1, NULL, 'original', 'Neu', 'neu')"));
        self::assertSame(41, $this->db->lastInsertRowID(), 'The sequence stays past an id that was used.');
    }

    public function testTheSearchIndexFollowsTheNames(): void
    {
        $this->apply();

        $this->db->exec("INSERT INTO media_title_names (media_title_id, connection_id, kind, name, name_normalized) VALUES (2, NULL, 'original', 'Neu', 'neu')");
        $this->db->exec("UPDATE media_title_names SET name_normalized = 'amelia' WHERE id = 5");
        $this->db->exec('DELETE FROM media_title_names WHERE id = 6');

        self::assertSame([5], $this->nameIds('amelia'));
        self::assertSame([], $this->nameIds('amelie'));
        self::assertSame([], $this->nameIds('fabuleux'));
        self::assertSame([41], $this->nameIds('neu'));
    }

    public function testADatabaseNeverAnalyzedIsRebuiltToo(): void
    {
        $this->apply();

        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM media_title_names'));
        self::assertSame(0, $this->db->querySingle("SELECT \"notnull\" FROM pragma_table_info('media_title_names') WHERE name = 'connection_id'"));
    }

    public function testTheTablesArriveEmpty(): void
    {
        $this->apply();

        foreach (['nfo_files', 'nfo_titles', 'nfo_volumes', 'nfo_entries', 'nfo_people'] as $table) {
            self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM ' . $table), $table);
        }
    }

    public function testATitleHasOneWinnerAndAPurgedEpisodeLeavesItsBlock(): void
    {
        $this->apply();
        $this->db->exec('INSERT INTO media_entries VALUES (9)');
        $this->db->exec("INSERT INTO nfo_files (id, file_path, role_kind, file_size, file_mtime, created_at, updated_at) VALUES
            (1, '/a/a.nfo', 'movie', 1, 1, 'c', 'u'), (2, '/a/movie.nfo', 'movie', 1, 1, 'c', 'u'), (3, '/b/b.nfo', 'episode', 1, 1, 'c', 'u')");
        self::assertTrue($this->db->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, created_at, updated_at) VALUES (1, 1, 1, 'c', 'u'), (2, 1, 0, 'c', 'u')"));
        self::assertFalse(@$this->db->exec('UPDATE nfo_titles SET is_winner = 1'));
        $this->db->exec("INSERT INTO nfo_entries (nfo_file_id, position, media_entry_id, created_at, updated_at) VALUES (3, 1, 9, 'c', 'u')");

        self::assertTrue($this->db->exec('DELETE FROM media_entries WHERE id = 9'));

        self::assertSame([['media_entry_id' => null]], $this->rows('SELECT media_entry_id FROM nfo_entries'));
    }

    private function apply(): void
    {
        $step = new V214NfoTables();
        self::assertSame(214, $step->targetVersion());
        $result = $step->apply($this->db, $this->ddl, self::createStub(LoggerInterface::class));
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return list<int> */
    private function nameIds(string $word): array
    {
        return array_map(
            static fn(array $row): int => RowCast::int($row['rowid'] ?? null),
            $this->rows("SELECT rowid FROM fts5_search_title_names WHERE fts5_search_title_names MATCH '" . $word . "' ORDER BY rowid"),
        );
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = $result->fetchAll(SQLITE3_ASSOC);
        self::assertNotFalse($rows);

        return $rows;
    }
}
