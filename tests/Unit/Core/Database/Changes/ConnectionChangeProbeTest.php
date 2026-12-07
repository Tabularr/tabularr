<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Changes;

use App\Core\Database\Changes\ConnectionChangeMarks;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Changes/ConnectionChangeProbe.php
 *
 * The probe reads each watched table's change count, with its sequence, in the main database and
 * in runtime.db, and learns from SQLite which tables and columns a statement reads, refusing a
 * statement whose reads no change count can cover.
 */
final class ConnectionChangeProbeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;

    private ConnectionChangeProbe $probe;

    protected function setUp(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec(
            "ATTACH DATABASE ':memory:' AS runtime;
             CREATE TABLE a (id INTEGER PRIMARY KEY AUTOINCREMENT, n INTEGER, note TEXT);
             CREATE TABLE b (k TEXT PRIMARY KEY, n INTEGER) WITHOUT ROWID;
             CREATE TABLE runtime.r (k TEXT PRIMARY KEY, n INTEGER) WITHOUT ROWID;
             CREATE VIEW v AS SELECT n FROM a;
             CREATE TEMP TABLE tmp (n INTEGER);",
        ));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->probe = new ConnectionChangeProbe($main, new SqliteRunnerFactory(), $logger, new ResultHandler($logger));
    }

    public function testNoDatabaseWithChangeCountsGivesNoCounts(): void
    {
        self::assertSame([], $this->probe->changeCounts());
    }

    /** A table's count is its changes plus its sequence, in each database that keeps counts. */
    public function testEachCountAddsTheTablesSequence(): void
    {
        $this->countTables();
        $start = $this->probe->changeCounts();
        self::assertNotNull($start);
        self::assertSame(['main.a', 'main.b', 'runtime.r'], array_keys($start));
        self::assertSame(['id', 'n'], $start['main.a']['columns']);
        self::assertNull($start['main.b']['columns']);

        self::assertTrue($this->db->exec("INSERT INTO a (n) VALUES (1), (2); INSERT INTO runtime.r (k, n) VALUES ('x', 1)"));
        $now = $this->probe->changeCounts();

        self::assertNotNull($now);
        self::assertSame($start['main.a']['count'] + 2, $now['main.a']['count'], 'Two inserts raised the sequence by two.');
        self::assertSame($start['main.b']['count'], $now['main.b']['count']);
        self::assertSame($start['runtime.r']['count'] + 1, $now['runtime.r']['count']);
    }

    public function testAStatementsReadsAreItsTablesAndColumns(): void
    {
        self::assertSame(
            ['main.a' => ['n' => true, 'id' => true], '.b' => ['' => true]],
            $this->probe->readsOf(['SELECT SUM(n) FROM a WHERE id > 1', 'SELECT COUNT(*) FROM b']),
        );
    }

    public function testAViewReadsAsItsTables(): void
    {
        self::assertSame(['main.a' => ['n' => true]], $this->probe->readsOf(['SELECT n FROM v']));
    }

    /** @return iterable<string, array{string}> */
    public static function statementsNoCountCovers(): iterable
    {
        yield 'a write' => ['UPDATE a SET n = 1'];
        yield 'two statements' => ['SELECT n FROM a; SELECT n FROM b'];
        yield 'a statement that cannot be prepared' => ['SELECT n FROM missing'];
    }

    #[DataProvider('statementsNoCountCovers')]
    public function testAStatementNoCountCoversRefusesTheReads(string $sql): void
    {
        self::assertNull($this->probe->readsOf(['SELECT n FROM a', $sql]));
        self::assertSame(['main.a' => ['n' => true]], $this->probe->readsOf(['SELECT n FROM a']), 'A refused text spoils no other.');
    }

    /** A semicolon inside a quoted text, as the Posters view's list of punctuation holds, ends no statement. */
    public function testASemicolonInsideAQuotedTextEndsNoStatement(): void
    {
        self::assertSame(['main.a' => ['n' => true, 'note' => true]], $this->probe->readsOf(["SELECT n FROM a WHERE ltrim(note, ' ;:''\"') <> ''"]));
        self::assertNull($this->probe->readsOf(["SELECT n FROM a WHERE note = ';'; SELECT n FROM b"]));
    }

    /** A TEMP table is named for what it was filled from, which only the materializer that filled it knows. */
    public function testATempTableIsNamedAsOne(): void
    {
        self::assertSame(['temp.tmp' => ['n' => true]], $this->probe->readsOf(['SELECT n FROM tmp']));
        self::assertSame(['.tmp' => ['' => true]], $this->probe->readsOf(['SELECT COUNT(*) FROM tmp']));
    }

    /**
     * A TEMP set the probe was told of adds the counts it was filled at, so a count that reads it
     * is kept on them, and one it was not told of, or told was filled from uncounted reads, is
     * covered by no count.
     */
    public function testATempSetAddsTheCountsItWasFilledAt(): void
    {
        $this->countTables();
        $before = $this->probe->countsBefore();
        self::assertNotNull($before);
        $count = 'SELECT COUNT(*) FROM a WHERE a.id IN (SELECT n FROM tmp)';

        self::assertNull($this->probe->watchedSince($before, [$count]), 'A TEMP table no materializer named.');

        $this->probe->keepTempSet('tmp', ['main.b' => $before['main.b']['count']]);
        self::assertSame(['main.b' => $before['main.b']['count'], 'main.a' => $before['main.a']['count']], $this->probe->watchedSince($before, [$count]));
        self::assertSame(['main.b' => $before['main.b']['count']], $this->probe->watchedSince($before, ['SELECT COUNT(*) FROM tmp']), 'A count of the set alone.');

        $this->probe->keepTempSet('tmp', ['main.a' => $before['main.a']['count'] - 1]);
        self::assertNull($this->probe->watchedSince($before, [$count]), 'A set filled before a write to a table the count reads as well.');

        $this->probe->keepTempSet('tmp', null);
        self::assertNull($this->probe->watchedSince($before, [$count]), 'A set filled from reads no count covers.');

        $this->probe->forgetTempSet('tmp');
        self::assertNull($this->probe->watchedSince($before, [$count]));
        self::assertSame(['main.a' => $before['main.a']['count']], $this->probe->watchedSince($before, ['SELECT id FROM a WHERE id IN (SELECT n FROM tmp)'], ['tmp']), 'A set read by its own fill adds nothing.');
    }

    /** A generated column is counted while every column it is computed from is. */
    public function testAGeneratedColumnIsCountedWhileTheColumnsItIsComputedFromAre(): void
    {
        $reads = ['main.media_files' => ['directory' => true, 'id' => true]];

        self::assertSame(['main.media_files' => 4], ConnectionChangeProbe::watchedCounts($reads, ['main.media_files' => ['count' => 4, 'columns' => ['id', 'file_path', 'filename']]]));
        self::assertNull(ConnectionChangeProbe::watchedCounts($reads, ['main.media_files' => ['count' => 4, 'columns' => ['id', 'file_path']]]));
    }

    /** Two parts of one set read at different counts of a table cannot hold together. */
    public function testPartsReadAtDifferentCountsJoinToNone(): void
    {
        self::assertSame(['main.a' => 1, 'main.b' => 2], ConnectionChangeProbe::joined([['main.a' => 1], [], ['main.b' => 2, 'main.a' => 1]]));
        self::assertNull(ConnectionChangeProbe::joined([['main.a' => 1], ['main.a' => 2]]));
        self::assertNull(ConnectionChangeProbe::joined([['main.a' => 1], null]));
        self::assertNull(ConnectionChangeProbe::joined([[], []]));
    }

    /** A write to a TEMP table, as a materializer makes, is no write a count must cover. */
    public function testAWriteToATempTableIsAllowed(): void
    {
        self::assertSame(['main.a' => ['n' => true]], $this->probe->readsOf(['INSERT INTO temp.tmp (n) SELECT n FROM a']));
    }

    /** The counts are read again only once something could have moved them, and are then the counts a fresh read gives. */
    public function testTheCountsAreReadAgainOnlyAfterSomethingCouldHaveMovedThem(): void
    {
        $this->countTables();
        self::assertTrue($this->readsTheCounts(), 'The first call reads them.');
        self::assertFalse($this->readsTheCounts(), 'Nothing moved, so the second call reads none.');

        self::assertTrue($this->db->exec('INSERT INTO a (n) VALUES (1)'));
        self::assertTrue($this->readsTheCounts(), 'A write of this connection moves them.');
        self::assertFalse($this->readsTheCounts());

        self::assertTrue($this->db->exec('DROP TRIGGER app_table_changes_b_updated'));
        $counts = $this->probe->changeCounts();
        self::assertNotNull($counts);
        self::assertArrayNotHasKey('main.b', $counts, 'A schema change of this connection is read, and a table without its triggers has no count.');

        self::assertTrue($this->db->exec('DROP TABLE temp.' . ConnectionChangeProbe::COUNTS_MARKER));
        self::assertTrue($this->readsTheCounts(), 'A connection that lost its TEMP tables was opened again, so nothing it remembers holds.');
    }

    /** A count read inside a transaction is never kept, because the transaction may roll back. */
    public function testACountReadInsideATransactionIsNotKept(): void
    {
        $this->countTables();
        $before = $this->probe->changeCounts();
        self::assertNotNull($before);
        self::assertTrue($this->db->exec('BEGIN'));
        self::assertTrue($this->db->exec('INSERT INTO a (n) VALUES (1)'));
        $inside = $this->probe->changeCounts();
        self::assertTrue($this->db->exec('ROLLBACK'));

        self::assertNotNull($inside);
        self::assertNotSame($before['main.a']['count'], $inside['main.a']['count']);
        self::assertSame($before, $this->probe->changeCounts());
    }

    /**
     * While {@see ConnectionChangeProbe::holdingMarks()} runs, the marks are read once and given
     * again to every count after the first, so a page that keeps several counts reads them once,
     * and they are read afresh once the work ends.
     */
    public function testHeldMarksAreReadOnceForEveryCountOfTheWork(): void
    {
        $this->countTables();
        self::assertNotNull($this->probe->changeCounts());

        $reads = $this->probe->holdingMarks(function (): array {
            [, $runs] = $this->db->countingStatements(function (): void {
                for ($count = 0; $count < 3; $count++) {
                    self::assertNotNull($this->probe->changeCounts());
                }
            });

            return $runs;
        });

        self::assertSame(1, self::marksReads($reads), 'Three counts in one held work read the marks once.');
        self::assertSame(1, $reads['PRAGMA "runtime".data_version'] ?? 0);
        self::assertSame(1, $reads['PRAGMA "runtime".schema_version'] ?? 0);

        [, $after] = $this->db->countingStatements(function (): void {
            self::assertNotNull($this->probe->changeCounts());
            self::assertNotNull($this->probe->changeCounts());
        });
        self::assertSame(2, self::marksReads($after), 'Outside held work each count reads the marks.');
    }

    /**
     * A write of this connection inside held work, by a prepared statement, by `exec()`, or by
     * `query()`, has the next count read the marks and the counts again, so a page that writes and
     * then reads a count sees its own write.
     */
    public function testAWriteInsideHeldWorkHasTheNextCountReadAfresh(): void
    {
        $this->countTables();
        $start = $this->probe->changeCounts();
        self::assertNotNull($start);

        $seen = $this->probe->holdingMarks(function (): array {
            $seen = [];
            $insert = $this->db->prepare('INSERT INTO a (n) VALUES (1)');
            self::assertNotFalse($insert);
            self::assertNotNull($this->probe->changeCounts());
            self::assertNotFalse($insert->execute());
            $seen[] = $this->probe->changeCounts();
            self::assertTrue($this->db->exec("INSERT INTO b (k, n) VALUES ('x', 1)"));
            $seen[] = $this->probe->changeCounts();
            self::assertNotFalse($this->db->query("INSERT INTO runtime.r (k, n) VALUES ('y', 1)"));
            $seen[] = $this->probe->changeCounts();

            return $seen;
        });

        self::assertSame($start['main.a']['count'] + 1, $seen[0]['main.a']['count'] ?? null, 'A prepared write is seen by the next count.');
        self::assertSame($start['main.b']['count'] + 1, $seen[1]['main.b']['count'] ?? null, 'A write by exec() is seen by the next count.');
        self::assertSame($start['runtime.r']['count'] + 1, $seen[2]['runtime.r']['count'] ?? null, 'A write by query() is seen by the next count.');
    }

    /** A read of this connection inside held work, a transaction included, leaves the held marks in use. */
    public function testAReadInsideHeldWorkKeepsTheMarksHeld(): void
    {
        $this->countTables();
        $reads = $this->probe->holdingMarks(function (): array {
            [, $runs] = $this->db->countingStatements(function (): void {
                self::assertNotNull($this->probe->changeCounts());
                self::assertTrue($this->db->exec('BEGIN'));
                self::assertNotFalse($this->db->query('SELECT n FROM a'));
                self::assertTrue($this->db->exec('ROLLBACK'));
                $select = $this->db->prepare('SELECT COUNT(*) FROM b');
                self::assertNotFalse($select);
                self::assertNotFalse($select->execute());
                self::assertNotNull($this->probe->changeCounts());
            });

            return $runs;
        });

        self::assertSame(1, self::marksReads($reads));
    }

    /** A commit of another connection, to the main database or to runtime.db, is read. */
    public function testACommitOfAnotherConnectionToEitherDatabaseIsRead(): void
    {
        $directory = $this->createTemporaryDirectory('change-probe');
        $logger = self::createStub(LoggerInterface::class);
        $open = static function () use ($directory): SqliteConnection {
            $db = new SqliteConnection($directory . '/main.db');
            self::assertTrue($db->exec("PRAGMA journal_mode = WAL; ATTACH DATABASE '" . $directory . "/runtime.db' AS runtime; PRAGMA runtime.journal_mode = WAL"));

            return $db;
        };
        $mine = $open();
        $other = $open();
        try {
            self::assertTrue($mine->exec('CREATE TABLE a (id INTEGER PRIMARY KEY AUTOINCREMENT, n INTEGER); CREATE TABLE runtime.r (k TEXT PRIMARY KEY, n INTEGER) WITHOUT ROWID'));
            foreach ([
                ...TableChangeCounts::statements(['a' => ['columns' => null, 'inserts' => false]]),
                ...TableChangeCounts::statements(['r' => ['columns' => null, 'inserts' => true]], 'runtime'),
            ] as $sql) {
                self::assertTrue($mine->exec($sql), $sql);
            }
            $main = self::createStub(MainDatabase::class);
            $main->method('getDb')->willReturn($mine);
            $probe = new ConnectionChangeProbe($main, new SqliteRunnerFactory(), $logger, new ResultHandler($logger));
            $start = $probe->changeCounts();
            self::assertNotNull($start);
            self::assertSame($start, $probe->changeCounts());

            self::assertTrue($other->exec("INSERT INTO runtime.r (k, n) VALUES ('x', 1)"));
            $runtime = $probe->changeCounts();
            self::assertSame($start['runtime.r']['count'] + 1, $runtime['runtime.r']['count'], 'A commit to runtime.db alone is read.');

            self::assertTrue($other->exec('INSERT INTO a (n) VALUES (1)'));
            $both = $probe->changeCounts();
            self::assertSame($start['main.a']['count'] + 1, $both['main.a']['count'], 'A commit to the main database is read.');
        } finally {
            $mine->close();
            $other->close();
        }
    }

    /**
     * The marks {@see ConnectionChangeProbe::read()} gives move on another connection's commit to
     * runtime.db alone, so a kept value or set that read a runtime.db table no change count covers
     * is dropped then, as it is after a commit to the main database.
     */
    public function testTheMarksMoveOnAnotherConnectionsCommitToEitherDatabase(): void
    {
        $directory = $this->createTemporaryDirectory('change-marks');
        $logger = self::createStub(LoggerInterface::class);
        $open = static function () use ($directory): SqliteConnection {
            $db = new SqliteConnection($directory . '/main.db');
            self::assertTrue($db->exec("PRAGMA journal_mode = WAL; ATTACH DATABASE '" . $directory . "/runtime.db' AS runtime; PRAGMA runtime.journal_mode = WAL"));

            return $db;
        };
        $mine = $open();
        $other = $open();
        try {
            self::assertTrue($mine->exec('CREATE TABLE a (n INTEGER); CREATE TABLE runtime.r (n INTEGER)'));
            $main = self::createStub(MainDatabase::class);
            $main->method('getDb')->willReturn($mine);
            $probe = new ConnectionChangeProbe($main, new SqliteRunnerFactory(), $logger, new ResultHandler($logger));
            $start = $probe->read('tbr_none_');
            self::assertNotNull($start);
            self::assertFalse((bool) $probe->read('tbr_none_')?->changedSince($start->dataVersion, $start->totalChanges, $start->tables), 'Nothing changed.');

            self::assertTrue($other->exec('INSERT INTO runtime.r (n) VALUES (1)'));
            $afterRuntime = $probe->read('tbr_none_');
            self::assertInstanceOf(ConnectionChangeMarks::class, $afterRuntime);
            self::assertTrue($afterRuntime->changedSince($start->dataVersion, $start->totalChanges, $start->tables), 'A commit to runtime.db alone moves the marks.');

            self::assertTrue($other->exec('INSERT INTO a (n) VALUES (1)'));
            self::assertTrue((bool) $probe->read('tbr_none_')?->changedSince($afterRuntime->dataVersion, $afterRuntime->totalChanges, $afterRuntime->tables), 'A commit to the main database moves the marks.');
        } finally {
            $mine->close();
            $other->close();
        }
    }

    /** Whether a call of {@see ConnectionChangeProbe::changeCounts()} read the change counts from the database. */
    private function readsTheCounts(): bool
    {
        [, $texts] = $this->db->recordingStatements(fn(): ?array => $this->probe->changeCounts());

        return array_filter($texts, static fn(string $text): bool => str_contains($text, 'app_table_changes c')) !== [];
    }

    /**
     * How many times the statement that reads the marks of the main database ran.
     *
     * @param array<string, int> $runs
     */
    private static function marksReads(array $runs): int
    {
        $reads = 0;
        foreach ($runs as $text => $count) {
            if (str_contains($text, 'pragma_schema_version()')) {
                $reads += $count;
            }
        }

        return $reads;
    }

    private function countTables(): void
    {
        foreach ([
            ...TableChangeCounts::statements(['a' => ['columns' => ['id', 'n'], 'inserts' => false], 'b' => ['columns' => null, 'inserts' => true]]),
            ...TableChangeCounts::statements(['r' => ['columns' => null, 'inserts' => true]], 'runtime'),
        ] as $sql) {
            self::assertTrue($this->db->exec($sql), $sql);
        }
    }
}
