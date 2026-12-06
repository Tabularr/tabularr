<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteResultSet;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A long-lived connection that has wedged itself heals in place instead of failing
 * every write until the process is restarted.
 *
 * What is being reproduced
 *
 * A fresh NAS install logged 37 consecutive `database is locked` failures from one
 * FrankenPHP worker thread. Nothing held the database. An unrelated `BEGIN IMMEDIATE`
 * on the same file succeeded in 0.00 s throughout, and the background runner beside it
 * wrote normally. What the worker was carrying was an unfinished read: in WAL mode that
 * pins a snapshot, and once anything appends to the log the snapshot can no longer be
 * upgraded to a write. `busy_timeout` cannot help because there is no lock to wait for,
 * and retrying cannot help because the obstacle is the caller.
 *
 * The tests below wedge a real connection exactly that way and then require the app to
 * come back on its own.
 */
final class MainDatabaseWedgeRecoveryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;
    private string $dbPath;

    /** The unfinished read. Held as properties, because the wedge lasts as long as they do. */
    private ?SqliteStatement $wedgeStmt = null;
    private ?SqliteResultSet $wedgeResult = null;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('libwedge');
        $this->dbPath = $this->dir . '/tabularr.db';

        $seed = new SqliteConnection($this->dbPath);
        @$seed->exec('PRAGMA journal_mode=WAL');
        $seed->exec('CREATE TABLE marker (id INTEGER PRIMARY KEY, who TEXT)');
        for ($i = 0; $i < 20; $i++) {
            $seed->exec("INSERT INTO marker (who) VALUES ('seed$i')");
        }
        $seed->close();
    }

    protected function tearDown(): void
    {
        $this->wedgeResult = null;
        $this->wedgeStmt = null;

    }

    /**
     *  The defect, and the fix, in one test: a write that would have failed forever
     * succeeds, because the runner recognized that its own connection was the obstacle.
     */
    public function testAWriteOnAWedgedConnectionSucceedsAfterTheRunnerReopensIt(): void
    {
        $runnerFactory = new SqliteRunnerFactory();
        $library = $this->buildLibrary($runnerFactory);
        $runner = $runnerFactory->createStatementRunner($library->getDb(), $this->logger());

        $this->wedgeConnection($library->getDb());

        // Before the fix this returned a databaseFailure, and so did every write after it.
        $write = $runner->execute(
            'INSERT INTO marker (who) VALUES (:who)',
            [':who' => ['recovered', SQLITE3_TEXT]],
            'wedge recovery write',
        );

        self::assertTrue($write->isSuccess(), $write->getMessage());
        self::assertSame(
            'recovered',
            $library->getDb()->querySingle("SELECT who FROM marker WHERE who = 'recovered'"),
        );
    }

    /** The runner keeps working afterwards. The recovery is not a one-shot escape hatch. */
    public function testTheConnectionKeepsWorkingAfterARecovery(): void
    {
        $runnerFactory = new SqliteRunnerFactory();
        $library = $this->buildLibrary($runnerFactory);
        $runner = $runnerFactory->createStatementRunner($library->getDb(), $this->logger());

        $this->wedgeConnection($library->getDb());
        self::assertTrue($runner->execute(
            'INSERT INTO marker (who) VALUES (:who)',
            [':who' => ['first', SQLITE3_TEXT]],
            'first write',
        )->isSuccess());

        $second = $runner->execute(
            'INSERT INTO marker (who) VALUES (:who)',
            [':who' => ['second', SQLITE3_TEXT]],
            'second write',
        );
        self::assertTrue($second->isSuccess(), $second->getMessage());

        $read = $runner->fetchScalarInt('SELECT COUNT(*) FROM marker', [], 'count');
        self::assertTrue($read->isSuccess(), $read->getMessage());
        // 20 seeds, the write that wedged the connection from outside, then both of ours.
        self::assertSame(23, $read->getValue());
    }

    /**
     *  A reopen rolls back whatever transaction is open, under the code that started it.
     * That is worse than the write failure it would be recovering from, so a connection
     * inside a transaction must be left alone.
     */
    public function testRecoveryIsRefusedWhileATransactionIsOpen(): void
    {
        $library = $this->buildLibrary();
        $db = $library->getDb();

        $db->exec('BEGIN IMMEDIATE');
        $db->exec("INSERT INTO marker (who) VALUES ('in-flight')");

        self::assertFalse($library->recoverWedgedConnection('test'));

        // The transaction survived, and so did its uncommitted row.
        self::assertSame('in-flight', $db->querySingle("SELECT who FROM marker WHERE who = 'in-flight'"));
        $db->exec('COMMIT');
    }

    /** A connection that cannot be healed must not turn into a close/open storm. */
    public function testASecondRecoveryIsThrottled(): void
    {
        $library = $this->buildLibrary();

        self::assertTrue($library->recoverWedgedConnection('first'));
        self::assertFalse($library->recoverWedgedConnection('second, immediately after'));
    }

    /** Connection recovery waits for the monotonic retry interval. */
    public function testRecoveryThrottleExpiresOnTheMonotonicClock(): void
    {
        $clock = new \Tests\Support\Clock\SettableMonotonicClock(0.0);
        $library = $this->buildLibrary(clock: $clock);
        self::assertTrue($library->recoverWedgedConnection('first'));
        $clock->advance(\App\Config\SettingsRegistry::SQLITE_WEDGE_RECOVERY_MIN_INTERVAL_SECONDS - 0.25);
        self::assertFalse($library->recoverWedgedConnection('inside the interval'));
        $clock->advance(0.25);
        self::assertTrue($library->recoverWedgedConnection('at the boundary'));
    }

    /**
     *  An ATTACH is per-connection and leaves no trace in any file. A reopen that did not
     * put it back would answer `no such table: runtime.events` to everything for the life
     * of the process. Trading a wedged connection for a broken one.
     */
    public function testAReopenPutsAttachedSchemasBack(): void
    {
        $library = $this->buildLibrary();
        $db = $library->getDb();

        $sidecar = $this->dir . '/runtime.db';
        self::assertNotFalse($db->exec("ATTACH DATABASE '" . $sidecar . "' AS runtime"));
        self::assertNotFalse($db->exec('CREATE TABLE "runtime"."events" (id INTEGER PRIMARY KEY)'));
        self::assertNotFalse($db->exec('INSERT INTO "runtime"."events" (id) VALUES (1)'));

        self::assertTrue($library->recoverWedgedConnection('test'));

        self::assertSame(
            1,
            $db->querySingle('SELECT COUNT(*) FROM "runtime"."events"'),
            'the attached schema must come back with the connection',
        );
    }

    /**
     * A write to runtime.db that fails because another connection holds runtime.db is no stale
     * snapshot of tabularr.db, so the check asks runtime.db, finds it held, and leaves the
     * connection open, rather than find tabularr.db free and reopen the connection in the middle
     * of a request, which then waited on the same lock again.
     */
    public function testAWriteToAHeldRuntimeDatabaseDoesNotReopenTheConnection(): void
    {
        $runnerFactory = new SqliteRunnerFactory();
        $library = $this->buildLibrary($runnerFactory);
        $db = $library->getDb();
        $sidecar = $this->dir . '/runtime.db';
        self::assertNotFalse($db->exec("ATTACH DATABASE '" . $sidecar . "' AS runtime"));
        @$db->exec('PRAGMA runtime.journal_mode=WAL');
        self::assertNotFalse($db->exec('CREATE TABLE "runtime"."reads" (id INTEGER PRIMARY KEY, who TEXT)'));
        $db->busyTimeout(50);
        $logged = new \Tests\Support\Logging\SpyLogger();
        $runner = $runnerFactory->createStatementRunner($db, $logged, new \App\Core\Database\SqliteRetryPolicy(1, 0));
        $holder = new SqliteConnection($sidecar, SQLITE3_OPEN_READWRITE);
        self::assertNotFalse($holder->exec('BEGIN IMMEDIATE'));

        try {
            $write = @$runner->execute('INSERT INTO "runtime"."reads" (who) VALUES (:who)', [':who' => ['held', SQLITE3_TEXT]], 'runtime write while held');
        } finally {
            $holder->exec('ROLLBACK');
            $holder->close();
        }

        self::assertTrue($write->isFailure(), 'The write fails while another connection holds runtime.db.');
        $reopened = array_filter($logged->entries, static fn(array $entry): bool => str_contains(implode(' ', (array) $entry['message']), 'stale WAL read snapshot'));
        self::assertSame([], array_values($reopened), 'The held runtime.db was taken for a stale snapshot.');
        self::assertSame(50, $db->querySingle('PRAGMA busy_timeout'), 'The connection was reopened, which set its busy timeout back.');
    }

    /** A wedged connection is still found and reopened when the write goes to runtime.db. */
    public function testAWedgedConnectionWritingRuntimeDatabaseIsStillReopened(): void
    {
        $runnerFactory = new SqliteRunnerFactory();
        $library = $this->buildLibrary($runnerFactory);
        $db = $library->getDb();
        $sidecar = $this->dir . '/runtime.db';
        self::assertNotFalse($db->exec("ATTACH DATABASE '" . $sidecar . "' AS runtime"));
        @$db->exec('PRAGMA runtime.journal_mode=WAL');
        self::assertNotFalse($db->exec('CREATE TABLE "runtime"."reads" (id INTEGER PRIMARY KEY, who TEXT)'));
        $runner = $runnerFactory->createStatementRunner($db, $this->logger());
        $statement = $db->prepare('SELECT id FROM "runtime"."reads" UNION ALL SELECT 0');
        self::assertNotFalse($statement);
        $this->wedgeStmt = $statement;
        $this->wedgeResult = $statement->execute() ?: null;
        self::assertNotNull($this->wedgeResult);
        $this->wedgeResult->fetchArray(SQLITE3_ASSOC);
        $other = new SqliteConnection($sidecar, SQLITE3_OPEN_READWRITE);
        $other->busyTimeout(1000);
        self::assertNotFalse($other->exec("INSERT INTO reads (who) VALUES ('another connection')"));
        $other->close();

        $write = $runner->execute('INSERT INTO "runtime"."reads" (who) VALUES (:who)', [':who' => ['recovered', SQLITE3_TEXT]], 'runtime write on a wedged connection');

        self::assertTrue($write->isSuccess(), $write->getMessage());
    }

    /**
     * The schema a write writes, and the schemas a statement whose target the check cannot find
     * names, which are probed for the lock.
     *
     * @param list<string> $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('writes')]
    public function testTheCheckFindsTheDatabaseAWriteNames(string $sql, array $expected): void
    {
        self::assertSame($expected, \App\Core\Database\StaleReadSnapshot::schemasTheWriteNames($sql));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function writes(): iterable
    {
        yield 'an insert into runtime' => ['INSERT INTO "runtime"."cache_folder_view_reads" (view_key) VALUES (:key)', ['runtime']];
        yield 'an insert or ignore' => ["INSERT OR IGNORE INTO runtime.events (id) VALUES (1)", ['runtime']];
        yield 'an update of runtime' => ['  UPDATE "runtime"."cache_query_sets" SET read_at = :now WHERE id = :id', ['runtime']];
        yield 'a delete from runtime' => ['DELETE FROM "runtime" . "x" WHERE id = 1', ['runtime']];
        yield 'a drop of a runtime table' => ['DROP TABLE IF EXISTS "runtime"."cache_set_1"', ['runtime']];
        yield 'an unqualified write of main' => ['UPDATE media_files SET deleted_at = NULL WHERE id IN (SELECT file_id FROM runtime.x)', ['main']];
        yield 'a main write by name' => ['REPLACE INTO main.settings (k) VALUES (1)', ['main']];
        yield 'a statement that starts with WITH' => ['WITH r AS (SELECT id FROM "runtime"."x") DELETE FROM runtime.y WHERE id IN r', ['main', 'runtime']];
    }

    /**
     * A transaction that outlived the code that started it is a defect, and left in place
     * it wedges the connection permanently. The boundary that already resets per-unit-of-
     * work state is where it gets caught.
     */
    public function testATransactionLeakedAcrossAUnitOfWorkBoundaryIsRolledBack(): void
    {
        $library = $this->buildLibrary();
        $db = $library->getDb();

        $db->exec('BEGIN');
        $db->querySingle('SELECT COUNT(*) FROM marker');

        $library->reopenIfReplaced();

        self::assertNotFalse(
            @$db->exec("INSERT INTO marker (who) VALUES ('after-boundary')"),
            'the boundary must leave the connection able to write',
        );
    }

    /**
     * Wedge the connection the way the defect does: an unfinished read whose result stays
     * referenced, then a different connection appending to the WAL.
     */
    private function wedgeConnection(SqliteConnection $db): void
    {
        $stmt = $db->prepare('SELECT id, who FROM marker');
        self::assertNotFalse($stmt);
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $result->fetchArray(SQLITE3_ASSOC);
        $this->wedgeStmt = $stmt;
        $this->wedgeResult = $result;
        // Read back deliberately: holding these references IS the wedge, so a
        // future edit that stops holding them would silently stop reproducing it.
        self::assertNotNull($this->wedgeStmt);
        self::assertNotNull($this->wedgeResult);

        $other = new SqliteConnection($this->dbPath, SQLITE3_OPEN_READWRITE);
        $other->busyTimeout(1000);
        self::assertNotFalse($other->exec("INSERT INTO marker (who) VALUES ('from-another-connection')"));
        $other->close();

        self::assertFalse(
            @$db->exec("INSERT INTO marker (who) VALUES ('proof')"),
            'the connection must actually be wedged before the recovery is exercised',
        );
        self::assertSame(5, $db->lastErrorCode());
    }

    private function buildLibrary(?SqliteRunnerFactory $runnerFactory = null, ?\App\Core\Utils\MonotonicClock $clock = null): MainDatabase
    {
        putenv('TABULARR_DB_PATH=' . $this->dbPath);

        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->dir);
        $config->method('getLibraryCacheSizeMb')->willReturn(2);

        $library = new MainDatabase(
            $clock ?? new \App\Core\Utils\SystemMonotonicClock(),
            $config,
            $this->logger(),
            new SqliteConnectionFactory(),
            null,
            $runnerFactory ?? new SqliteRunnerFactory(),
        );

        putenv('TABULARR_DB_PATH');

        return $library;
    }

    private function logger(): LoggerInterface
    {
        return self::createStub(LoggerInterface::class);
    }

    /** Recovery leaves an exception-mode transaction and its uncommitted write under its owner. */
    public function testRecoveryIsRefusedInsideAnExceptionModeTransaction(): void
    {
        $library = $this->buildLibrary();
        $db = $library->getDb();
        $db->enableExceptions(true);
        self::assertTrue($db->exec('BEGIN'));
        self::assertTrue($db->exec("INSERT INTO marker (who) VALUES ('in-flight')"));
        self::assertFalse($library->recoverWedgedConnection('exception mode test'));
        self::assertSame('in-flight', $db->querySingle("SELECT who FROM marker WHERE who = 'in-flight'"));
        self::assertTrue($db->enableExceptions(true));
        self::assertTrue($db->exec('ROLLBACK'));
        self::assertSame(0, $db->querySingle("SELECT COUNT(*) FROM marker WHERE who = 'in-flight'"));
    }

    /** The unit-of-work boundary also ends a leaked transaction with exceptions enabled. */
    public function testBoundaryRollsBackAnExceptionModeTransaction(): void
    {
        $library = $this->buildLibrary();
        $db = $library->getDb();
        $db->enableExceptions(true);
        self::assertTrue($db->exec('BEGIN'));
        self::assertTrue($db->exec("INSERT INTO marker (who) VALUES ('leaked')"));
        $library->reopenIfReplaced();
        self::assertSame(0, $db->querySingle("SELECT COUNT(*) FROM marker WHERE who = 'leaked'"));
        self::assertTrue($db->enableExceptions(true));
        self::assertTrue($db->exec('BEGIN'));
        self::assertTrue($db->exec('ROLLBACK'));
    }
}
