<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Changes;

use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\Changes\UntilChangedMemo;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Changes/UntilChangedMemo.php
 *
 * A value is kept on a real database file until a write on this connection, a commit from another
 * connection, or a reopened connection, and a value read while the database changed is never kept.
 */
final class UntilChangedMemoTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $path;

    private SqliteConnection $db;

    private UntilChangedMemo $memo;

    private int $reads = 0;

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('until-changed') . '/library.db';
        $logger = self::createStub(LoggerInterface::class);
        $this->db = new SqliteConnection($this->path);
        (new SqliteConnectionFactory())->configure($this->db, $logger);
        self::assertTrue($this->db->exec('CREATE TABLE t (v INTEGER)'));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->memo = new UntilChangedMemo(new ConnectionChangeProbe($main, new SqliteRunnerFactory(), $logger, new ResultHandler($logger)));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAValueIsKeptWhileNothingChanges(): void
    {
        self::assertSame(1, $this->countThrough()->getValue());
        self::assertSame(1, $this->countThrough()->getValue());
        self::assertSame(1, $this->reads, 'The second read is answered from the memo.');
    }

    public function testAWriteOnThisConnectionReadsAgain(): void
    {
        self::assertSame(1, $this->countThrough()->getValue());
        self::assertTrue($this->db->exec('INSERT INTO t (v) VALUES (1)'));

        self::assertSame(2, $this->countThrough()->getValue());
        self::assertSame(2, $this->reads);
    }

    public function testACommitFromAnotherConnectionReadsAgain(): void
    {
        self::assertSame(1, $this->countThrough()->getValue());
        $other = new \SQLite3($this->path);
        $other->busyTimeout(2000);
        self::assertTrue($other->exec('INSERT INTO t (v) VALUES (1)'));
        $other->close();

        self::assertSame(2, $this->countThrough()->getValue());
        self::assertSame(2, $this->reads);
    }

    /** A connection opened again loses its TEMP tables, and so the marker the memo keeps beside its values. */
    public function testAConnectionThatLostItsTempTablesReadsAgain(): void
    {
        self::assertSame(1, $this->countThrough()->getValue());
        self::assertTrue($this->db->exec('DROP TABLE temp.' . UntilChangedMemo::MARKER_TABLE));

        self::assertSame(2, $this->countThrough()->getValue());
        self::assertSame(2, $this->reads);
    }

    public function testAValueReadWhileTheDatabaseChangedIsNotKept(): void
    {
        $during = fn(): Result => $this->db->exec('INSERT INTO t (v) VALUES (1)') ? Result::successWithInt(++$this->reads) : Result::databaseFailure('The write failed.');
        self::assertSame(1, $this->memo->remember('k', $during)->getValue());

        self::assertSame(2, $this->countThrough()->getValue(), 'The value read during a write is read again.');
        self::assertSame(2, $this->countThrough()->getValue(), 'The value read after it is kept.');
        self::assertSame(2, $this->reads);
    }

    public function testAFailedReadIsNotKept(): void
    {
        $failed = $this->memo->remember('k', function (): Result {
            $this->reads++;

            return Result::databaseFailure('The read failed.');
        });
        self::assertTrue($failed->isFailure());

        self::assertSame(2, $this->countThrough()->getValue());
    }

    public function testEachKeyKeepsItsOwnValue(): void
    {
        self::assertSame(1, $this->countThrough('a')->getValue());
        self::assertSame(2, $this->countThrough('b')->getValue());
        self::assertSame(1, $this->countThrough('a')->getValue());

        self::assertSame(2, $this->reads);
    }

    /** A value that read only counted tables stays kept across a commit to any other table. */
    public function testACommitToATableTheValueDidNotReadKeepsIt(): void
    {
        $this->countedTables();
        self::assertSame(0, $this->readThrough('SELECT COUNT(*) FROM a')->getValue());

        $this->commit('INSERT INTO w (n) VALUES (1)');

        self::assertSame(0, $this->readThrough('SELECT COUNT(*) FROM a')->getValue());
        self::assertSame(1, $this->reads, 'The commit to w moved no count of a.');
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function writesToTheTableRead(): iterable
    {
        yield 'an insert raises the sequence' => ['SELECT COALESCE(SUM(n), 0) FROM a', 'INSERT INTO a (n) VALUES (5)', 7];
        yield 'an update' => ['SELECT COALESCE(SUM(n), 0) FROM a', 'UPDATE a SET n = 10 WHERE n = 2', 10];
        yield 'a delete' => ['SELECT COALESCE(SUM(n), 0) FROM a', 'DELETE FROM a', 0];
        yield 'an insert into a table without a sequence' => ['SELECT COALESCE(SUM(n), 0) FROM s', "INSERT INTO s (k, n) VALUES ('y', 4)", 7];
        yield 'an upsert that updates' => ['SELECT COALESCE(SUM(n), 0) FROM s', "INSERT INTO s (k, n) VALUES ('x', 9) ON CONFLICT (k) DO UPDATE SET n = excluded.n", 9];
    }

    /** Every kind of write to a table the value read, committed by another connection, is counted again. */
    #[\PHPUnit\Framework\Attributes\DataProvider('writesToTheTableRead')]
    public function testAWriteToTheTableTheValueReadIsCountedAgain(string $read, string $write, int $after): void
    {
        $this->countedTables();
        $this->commit("INSERT INTO a (n) VALUES (2); INSERT INTO s (k, n) VALUES ('x', 3)");
        $before = $this->readThrough($read)->getValue();

        $this->commit($write);

        self::assertNotSame($after, $before);
        self::assertSame($after, $this->readThrough($read)->getValue());
        self::assertSame(2, $this->reads);
    }

    /** An update of a column the count leaves out keeps a value that read only counted columns, and one of a counted column does not. */
    public function testAnUpdateOfAColumnLeftOutMovesNoCount(): void
    {
        $this->countedTables();
        $this->commit('INSERT INTO a (n, note) VALUES (2, null)');
        self::assertSame(2, $this->readThrough('SELECT SUM(n) FROM a')->getValue());

        $this->commit("UPDATE a SET note = 'seen'");
        self::assertSame(2, $this->readThrough('SELECT SUM(n) FROM a')->getValue());
        self::assertSame(1, $this->reads);

        $this->commit('UPDATE a SET n = 6');
        self::assertSame(6, $this->readThrough('SELECT SUM(n) FROM a')->getValue());
        self::assertSame(2, $this->reads);
    }

    /** @return iterable<string, array{string}> */
    public static function readsNoCountCovers(): iterable
    {
        yield 'a column left out' => ['SELECT COUNT(note) FROM a'];
        yield 'a table without a count' => ['SELECT COUNT(*) FROM w'];
        yield 'a TEMP table' => ['SELECT COUNT(*) FROM temp.tmp'];
    }

    /** A value that read anything no count covers is read again after any commit, as before the counts. */
    #[\PHPUnit\Framework\Attributes\DataProvider('readsNoCountCovers')]
    public function testAValueThatReadWhatNoCountCoversFollowsEveryCommit(string $read): void
    {
        $this->countedTables();
        self::assertTrue($this->db->exec('CREATE TEMP TABLE tmp (n INTEGER)'));
        self::assertSame(0, $this->readThrough($read)->getValue());

        $this->commit("INSERT INTO s (k, n) VALUES ('z', 1)");

        self::assertSame(0, $this->readThrough($read)->getValue());
        self::assertSame(2, $this->reads);
    }

    /** A value kept inside the read of another tells the outer read what it read, so the outer one follows those tables. */
    public function testAValueKeptInsideAnotherReadMakesTheOuterFollowItsTables(): void
    {
        $this->countedTables();
        self::assertSame(0, $this->readThrough('SELECT COUNT(*) FROM a', 'inner')->getValue());
        $outer = fn(): Result => $this->memo->remember('outer', function (): Result {
            $this->reads++;

            return $this->readThrough('SELECT COUNT(*) FROM a', 'inner');
        });
        self::assertSame(0, $outer()->getValue());
        self::assertSame(2, $this->reads, 'The inner value came from the memo.');

        $this->commit('INSERT INTO w (n) VALUES (1)');
        self::assertSame(0, $outer()->getValue());
        self::assertSame(2, $this->reads, 'The outer value follows a, which w is not.');

        $this->commit('INSERT INTO a (n) VALUES (1)');
        self::assertSame(1, $outer()->getValue());
        self::assertSame(4, $this->reads, 'Both values were read again.');
    }

    /** A connection opened again drops every kept value, also those that read only counted tables. */
    public function testAConnectionThatLostItsTempTablesDropsEveryCountedValue(): void
    {
        $this->countedTables();
        self::assertSame(0, $this->readThrough('SELECT COUNT(*) FROM a', 'one')->getValue());
        self::assertSame(0, $this->readThrough('SELECT COUNT(*) FROM s', 'two')->getValue());
        self::assertTrue($this->db->exec('DROP TABLE temp.' . UntilChangedMemo::MARKER_TABLE));

        self::assertSame(0, $this->readThrough('SELECT COUNT(*) FROM a', 'one')->getValue());
        self::assertSame(0, $this->readThrough('SELECT COUNT(*) FROM s', 'two')->getValue());
        self::assertSame(4, $this->reads);
    }

    /** @return iterable<string, array{string, string, string, int}> */
    public static function writesATriggerNoLongerCounts(): iterable
    {
        yield 'an update after its trigger was dropped' => ['DROP TRIGGER app_table_changes_a_updated', 'SELECT SUM(n) FROM a', 'UPDATE a SET n = 6', 6];
        yield 'a delete after its trigger was dropped' => ['DROP TRIGGER app_table_changes_a_deleted', 'SELECT COUNT(*) FROM a', 'DELETE FROM a', 0];
        yield 'an insert after its trigger was dropped' => ['DROP TRIGGER app_table_changes_s_inserted', 'SELECT SUM(n) FROM s', "INSERT INTO s (k, n) VALUES ('y', 4)", 7];
        yield 'an insert into a table rebuilt without its sequence' => [
            'DROP TABLE a; CREATE TABLE a (id INTEGER PRIMARY KEY, n INTEGER, note TEXT); INSERT INTO a (id, n) VALUES (1, 2);
             CREATE TRIGGER app_table_changes_a_updated AFTER UPDATE OF id, n ON a BEGIN UPDATE app_table_changes SET changes = changes + 1 WHERE name = \'a\'; END;
             CREATE TRIGGER app_table_changes_a_deleted AFTER DELETE ON a BEGIN UPDATE app_table_changes SET changes = changes + 1 WHERE name = \'a\'; END;',
            'SELECT SUM(n) FROM a',
            'INSERT INTO a (n) VALUES (5)',
            7,
        ];
    }

    /**
     * A table whose counting triggers are gone, as a table a later step rebuilds or a runtime.db
     * whose step stopped partway leaves it, moves no count on a write, so a value that read it is
     * read again after any commit, as one no count covers.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('writesATriggerNoLongerCounts')]
    public function testATableWhoseWritesNoLongerMoveItsCountIsNotCounted(string $change, string $read, string $write, int $after): void
    {
        $this->countedTables();
        $this->commit("INSERT INTO a (n) VALUES (2); INSERT INTO s (k, n) VALUES ('x', 3)");
        $this->commit($change);
        $before = $this->readThrough($read)->getValue();

        $this->commit($write);

        self::assertNotSame($after, $before);
        self::assertSame($after, $this->readThrough($read)->getValue());
    }

    /**
     * A value read inside a transaction of this connection may count a write that is rolled back,
     * and a later write can bring the count back to the number it was kept under, so it is not
     * kept.
     */
    public function testAValueReadInsideATransactionThatRolledBackIsNotKept(): void
    {
        $this->countedTables();
        $this->commit("INSERT INTO s (k, n) VALUES ('x', 3)");
        self::assertSame(3, $this->readThrough('SELECT SUM(n) FROM s', 'earlier')->getValue());
        self::assertTrue($this->db->exec('BEGIN IMMEDIATE'));
        self::assertTrue($this->db->exec("INSERT INTO s (k, n) VALUES ('y', 4)"));
        self::assertSame(7, $this->readThrough('SELECT SUM(n) FROM s')->getValue());
        self::assertTrue($this->db->exec('ROLLBACK'));

        $this->commit("UPDATE s SET n = 5 WHERE k = 'x'");

        self::assertSame(5, $this->readThrough('SELECT SUM(n) FROM s')->getValue());
    }

    /**
     * A write of this connection to a table no value read, such as a TEMP table a media table view
     * fills or a row of bookkeeping, keeps a value that read only counted tables, and a write of
     * this connection to a table it read moves that table's count, so the value is read again.
     */
    public function testAWriteOfThisConnectionKeepsAValueOfOtherCountedTables(): void
    {
        $this->countedTables();
        self::assertTrue($this->db->exec('CREATE TEMP TABLE tmp (n INTEGER)'));
        self::assertSame(0, $this->readThrough('SELECT COUNT(*) FROM a')->getValue());

        self::assertTrue($this->db->exec('INSERT INTO temp.tmp (n) VALUES (1)'));
        self::assertTrue($this->db->exec('INSERT INTO w (n) VALUES (1)'));
        self::assertSame(0, $this->readThrough('SELECT COUNT(*) FROM a')->getValue());
        self::assertSame(1, $this->reads);

        self::assertTrue($this->db->exec('INSERT INTO a (n) VALUES (1)'));
        self::assertSame(1, $this->readThrough('SELECT COUNT(*) FROM a')->getValue());
        self::assertSame(2, $this->reads);
    }

    /**
     * Creates `a`, whose count leaves out its column `note` and whose inserts raise its sequence,
     * `s`, which has no sequence, and `w`, which has no count.
     */
    private function countedTables(): void
    {
        self::assertTrue($this->db->exec(
            'CREATE TABLE a (id INTEGER PRIMARY KEY AUTOINCREMENT, n INTEGER, note TEXT);
             CREATE TABLE s (k TEXT PRIMARY KEY, n INTEGER) WITHOUT ROWID;
             CREATE TABLE w (n INTEGER);',
        ));
        foreach (TableChangeCounts::statements(['a' => ['columns' => ['id', 'n'], 'inserts' => false], 's' => ['columns' => null, 'inserts' => true]]) as $sql) {
            self::assertTrue($this->db->exec($sql), $sql);
        }
    }

    /** Commits `$sql` from a connection of its own, as another worker or a task does. */
    private function commit(string $sql): void
    {
        $other = new \SQLite3($this->path);
        $other->busyTimeout(2000);
        self::assertTrue($other->exec($sql));
        $other->close();
    }

    /** @return Result<int> */
    private function readThrough(string $sql, string $key = 'k'): Result
    {
        return $this->memo->remember($key, function () use ($sql): Result {
            $this->reads++;

            return (new SqliteRunnerFactory())->createStatementRunner($this->db, self::createStub(LoggerInterface::class))->fetchScalarInt($sql, [], 'read');
        });
    }

    /** @return Result<int> */
    private function countThrough(string $key = 'k'): Result
    {
        return $this->memo->remember($key, fn(): Result => Result::successWithInt(++$this->reads));
    }
}
