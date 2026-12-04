<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Schema;

use App\Core\Database\Schema\SchemaRenames;
use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\TestCase;

/** {@see SchemaRenames} renames in one transaction, keeps rows and links, and refuses to lose a row. */
final class SchemaRenamesTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        self::assertTrue($this->db->exec('CREATE TABLE parents (id INTEGER PRIMARY KEY, old_key TEXT UNIQUE)'));
        self::assertTrue($this->db->exec('CREATE TABLE old_children (id INTEGER PRIMARY KEY, parent_id INTEGER REFERENCES parents(id), note TEXT)'));
        self::assertTrue($this->db->exec('CREATE UNIQUE INDEX idx_old_children_note ON old_children(note) WHERE note IS NOT NULL'));
        self::assertTrue($this->db->exec("INSERT INTO parents VALUES (1, 'k'), (2, 'j')"));
        self::assertTrue($this->db->exec("INSERT INTO old_children VALUES (10, 1, 'a'), (11, 2, NULL)"));
        self::assertTrue($this->db->exec('ANALYZE'));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTablesColumnsIndexesAndStatisticsMoveTogether(): void
    {
        $stat = $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE idx = 'idx_old_children_note'");

        $result = $this->rename();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM new_children'));
        self::assertSame('k', $this->db->querySingle('SELECT new_key FROM parents WHERE id = 1'));
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name IN ('old_children', 'idx_old_children_note')"));
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'idx_new_children_note' AND sql LIKE 'CREATE UNIQUE INDEX%'"));
        self::assertSame($stat, $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE tbl = 'new_children' AND idx = 'idx_new_children_note'"));
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_stat1 WHERE tbl = 'old_children'"));
        self::assertFalse($this->db->exec("INSERT INTO new_children VALUES (12, 99, 'b')"), 'The foreign key still holds.');
    }

    public function testASecondRunChangesNothing(): void
    {
        self::assertTrue($this->rename()->isSuccess());
        $schema = $this->db->querySingle("SELECT group_concat(sql, ';') FROM sqlite_master");

        self::assertTrue($this->rename()->isSuccess());

        self::assertSame($schema, $this->db->querySingle("SELECT group_concat(sql, ';') FROM sqlite_master"));
    }

    public function testAnEmptyTableUnderTheNewNameGivesWay(): void
    {
        self::assertTrue($this->db->exec('CREATE TABLE new_children (id INTEGER PRIMARY KEY, parent_id INTEGER, note TEXT)'));

        self::assertTrue($this->rename()->isSuccess());

        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM new_children'));
    }

    public function testANewTableWithRowsFailsAndEveryNameStays(): void
    {
        self::assertTrue($this->db->exec('CREATE TABLE new_children (id INTEGER PRIMARY KEY, parent_id INTEGER, note TEXT)'));
        self::assertTrue($this->db->exec('INSERT INTO new_children VALUES (1, 1, NULL)'));

        $result = $this->rename();

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('holds rows', $result->getMessage());
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM old_children'));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM new_children'));
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM pragma_table_info('parents') WHERE name = 'old_key'"), 'The column renamed before the failure is renamed back.');
    }

    public function testAFailedIndexRollsEverythingBack(): void
    {
        $result = (new SchemaRenames())->apply(
            $this->db,
            'main',
            ['old_children' => 'new_children'],
            [],
            ['idx_old_children_note' => ['name' => 'idx_new_children_note', 'create' => 'CREATE INDEX idx_new_children_note ON missing_table(note)']],
        );

        self::assertTrue($result->isFailure());
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM old_children'));
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'idx_old_children_note'"));
    }

    /** @return \App\Core\Models\Result<null> */
    private function rename(): \App\Core\Models\Result
    {
        return (new SchemaRenames())->apply(
            $this->db,
            'main',
            ['old_children' => 'new_children'],
            ['parents' => ['old_key' => 'new_key']],
            ['idx_old_children_note' => ['name' => 'idx_new_children_note', 'create' => 'CREATE UNIQUE INDEX idx_new_children_note ON new_children(note) WHERE note IS NOT NULL']],
        );
    }
}
