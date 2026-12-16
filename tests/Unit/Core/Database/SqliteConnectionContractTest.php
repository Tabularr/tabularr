<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteResultSet;
use App\Core\Database\SqliteStatement;
use Closure;
use PHPUnit\Framework\TestCase;
use SQLite3;
use SQLite3Result;
use SQLite3Stmt;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Pins {@see SqliteConnection}, {@see SqliteStatement} and {@see SqliteResultSet} to the
 * behavior of the `SQLite3` extension the app was written against.
 *
 * Each case runs once on a raw `SQLite3` connection, the oracle, and once on a
 * `SqliteConnection`, each in its own directory, and the two observations must be equal. A
 * case the engine change alters asserts each engine against its own expectation instead: the
 * run count, the read an unfetched result holds, and `changes()`
 * while a `RETURNING` result is open. docs/DATABASE.md "The connection stack" lists each
 * difference. The warning case pins each engine to its own constants, because the extension
 * warns where the subject must not.
 */
final class SqliteConnectionContractTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ORACLE = 'SQLite3';

    private const string SUBJECT = 'SqliteConnection';

    /** Runs of a sorting statement once its first row is fetched, which `Pdo\Sqlite` makes 1. */
    private const int SUBJECT_RUNS_BEFORE_FIRST_ROW = 1;

    /**
     * What each of {@see failurePaths()} returns on the subject: the value or thrown class,
     * then the last error code where the connection is still open.
     */
    private const array SUBJECT_FAILURE_OUTCOMES = [
        'exec, a syntax error' => [false, 1],
        'prepare, a syntax error' => [false, 1],
        'query, a syntax error' => [false, 1],
        'querySingle, a syntax error' => [false, 1],
        'prepare, an empty statement' => [false, 0],
        'query, an empty statement' => [false, 0],
        'query, a blank statement' => [false, 0],
        'querySingle, an empty statement' => [false, 0],
        'querySingle, a blank statement' => [false, 0],
        'execute, a constraint' => [false, 19],
        'query, a constraint' => [false, 19],
        'querySingle, a constraint' => [false, 19],
        'execute, a locked database, then the retry' => [[false, 5], [true, 0]],
        'exec, a locked database' => [false, 5],
        'execute, a read-only database' => [false, 8],
        'bindValue, an absent name and position 0' => [[false, false], 0],
        'execute, a name found only in a literal' => [[true, false], 25],
        'execute, a position past the last parameter' => [[true, false], 25],
        'prepare, refused by the authorizer' => [false, 23],
        'fetchArray, an error after two rows' => [[1, 2], 1],
        'fetchArray in both mode, an error after two rows' => [[1, 2], 1],
        'fetchAll, an error after two rows' => [false, 1],
        'fetchAll in both mode, an error after two rows' => [false, 1],
        'reset, after a failed execute' => [[false, true], 19],
        'exec, in exception mode' => [\SQLite3Exception::class, 1],
        'prepare, in exception mode' => [\SQLite3Exception::class, 1],
        'query, in exception mode' => [\SQLite3Exception::class, 1],
        'querySingle, in exception mode' => [\SQLite3Exception::class, 1],
        'execute, in exception mode' => [\SQLite3Exception::class, 19],
        'fetchArray, in exception mode' => [\SQLite3Exception::class, 1],
        'enableExceptions, turning them off' => [false, 0],
        'the constructor, a missing directory' => \Exception::class,
        'open, an open connection' => \Exception::class,
        'every call on a closed connection' => [\Error::class, \Error::class, \Error::class, \Error::class, \Error::class, \Error::class, \Error::class],
        'a statement after its connection closed' => [\Error::class, \Error::class],
        'a result set after finalize' => [\Error::class, \Error::class],
    ];

    /** The error levels `SQLite3` raises on each of {@see failurePaths()}. */
    private const array ORACLE_FAILURE_RAISES = [
        'exec, a syntax error' => [E_WARNING],
        'prepare, a syntax error' => [E_WARNING],
        'query, a syntax error' => [E_WARNING],
        'querySingle, a syntax error' => [E_WARNING],
        'prepare, an empty statement' => [],
        'query, an empty statement' => [],
        'query, a blank statement' => [E_WARNING],
        'querySingle, an empty statement' => [],
        'querySingle, a blank statement' => [E_WARNING],
        'execute, a constraint' => [E_WARNING],
        'query, a constraint' => [E_WARNING],
        'querySingle, a constraint' => [E_WARNING],
        'execute, a locked database, then the retry' => [E_WARNING],
        'exec, a locked database' => [E_WARNING],
        'execute, a read-only database' => [E_WARNING],
        'bindValue, an absent name and position 0' => [],
        'execute, a name found only in a literal' => [],
        'execute, a position past the last parameter' => [E_WARNING],
        'prepare, refused by the authorizer' => [E_WARNING],
        'fetchArray, an error after two rows' => [E_WARNING],
        'fetchArray in both mode, an error after two rows' => [E_WARNING],
        'fetchAll, an error after two rows' => [E_WARNING],
        'fetchAll in both mode, an error after two rows' => [E_WARNING],
        'reset, after a failed execute' => [E_WARNING, E_WARNING],
        'exec, in exception mode' => [],
        'prepare, in exception mode' => [],
        'query, in exception mode' => [],
        'querySingle, in exception mode' => [],
        'execute, in exception mode' => [],
        'fetchArray, in exception mode' => [],
        'enableExceptions, turning them off' => [E_DEPRECATED],
        'the constructor, a missing directory' => [],
        'open, an open connection' => [],
        'every call on a closed connection' => [],
        'a statement after its connection closed' => [],
        'a result set after finalize' => [],
    ];

    /** Fails on its third row, where `abs()` of the smallest integer overflows. */
    private const string OVERFLOW_ON_THE_THIRD_ROW
        = 'SELECT CASE WHEN id = 3 THEN abs(-9223372036854775807 - 1) ELSE id END AS n FROM t ORDER BY id';

    /**
     * The busy timeout a caller reads back is the one the connection set, without a statement once
     * it set one, so a write that shortens the wait for a while puts back what was there.
     */
    public function testTheBusyTimeoutReadsBackAsItWasSet(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertSame($db->querySingle('PRAGMA busy_timeout'), $db->currentBusyTimeout(), 'With none set, the PRAGMA answers.');

        self::assertTrue($db->busyTimeout(1_234));
        self::assertSame(1_234, $db->currentBusyTimeout());
        self::assertSame(1_234, $db->querySingle('PRAGMA busy_timeout'));
        $db->close();
    }

    public function testAStatementRunsTwiceBeforeItsFirstRow(): void
    {
        $observations = $this->observeBoth(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            $runs = 0;
            $db->createFunction('counted', static function (int $value) use (&$runs): int {
                $runs++;

                return $value;
            }, 1, SQLITE3_DETERMINISTIC);
            self::seedFiveRows($db);

            $statement = self::prepared($db, 'SELECT id FROM t WHERE counted(?) > 0 ORDER BY v DESC');
            $statement->bindValue(1, 1, SQLITE3_INTEGER);
            self::executed($statement)->fetchArray(SQLITE3_NUM);
            $viaExecute = $runs;

            $runs = 0;
            self::queried($db, 'SELECT id FROM t WHERE counted(1) > 0 ORDER BY v DESC')->fetchArray(SQLITE3_NUM);
            $viaQuery = $runs;
            $db->close();

            return [$viaExecute, $viaQuery];
        });

        self::assertSame([2, 2], $observations['oracle']);
        self::assertSame(
            [self::SUBJECT_RUNS_BEFORE_FIRST_ROW, self::SUBJECT_RUNS_BEFORE_FIRST_ROW],
            $observations['subject'],
        );
    }

    /**
     * A float is a real number in SQLite, bound with its type constant or untyped, by name or
     * by position, wherever the parameter stands, so an expression with no column affinity
     * compares it as a number. A parameter written in a string literal, a quoted identifier,
     * or a comment is no parameter, and a value of another type bound later is that type.
     */
    public function testAFloatIsARealNumberWhereverItsParameterStands(): void
    {
        $observed = $this->agree(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            $db->exec('CREATE TABLE t (delay)');
            $db->exec('INSERT INTO t VALUES (-0.7), (0.2)');
            $far = self::prepared($db, 'SELECT abs(min(delay)) >= :far, typeof(:far), \':far\', "x:far" AS ":far" FROM t -- :far');
            $far->bindValue(':far', 0.5, SQLITE3_FLOAT);
            $typed = self::executed($far)->fetchArray(SQLITE3_NUM);
            $far->bindValue(':far', 0.9);
            $untyped = self::executed($far)->fetchArray(SQLITE3_NUM);
            $far->bindValue(':far', '0.5', SQLITE3_TEXT);
            $text = self::executed($far)->fetchArray(SQLITE3_NUM);

            $positions = self::prepared($db, 'SELECT typeof(?), typeof(?), typeof(?2), typeof(:n), typeof(?), ? * 2 > 2.5');
            $positions->bindValue(1, 1);
            $positions->bindValue(2, 1.5, SQLITE3_FLOAT);
            $positions->bindValue(':n', 2.5);
            $positions->bindValue(4, 'four');
            $positions->bindValue(5, 1.5);
            $positional = self::executed($positions)->fetchArray(SQLITE3_NUM);
            $db->close();

            return ['typed' => $typed, 'untyped' => $untyped, 'text' => $text, 'positional' => $positional];
        });

        self::assertSame(
            [
                'typed' => [1, 'real', ':far', 'x:far'],
                'untyped' => [0, 'real', ':far', 'x:far'],
                'text' => [0, 'text', ':far', 'x:far'],
                'positional' => ['integer', 'real', 'real', 'real', 'text', 1],
            ],
            $observed,
        );
    }

    /**
     * A float stored into a REAL column, or cast to REAL, reads back as the same double, and
     * `SQLITE3_FLOAT` converts any scalar first. NAN lands as null and an infinity as one.
     */
    public function testAFloatReadsBackAsTheSameDouble(): void
    {
        $values = [5423.123456789012, 0.1 + 0.2, 1.0E-7, 1.0E+25, -2.5, 5, '2.5', 'abc', true, INF, -INF, NAN];
        $observed = $this->agree(static function (string $engine) use ($values): array {
            $db = self::open($engine, ':memory:');
            $db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, d REAL)');
            $insert = self::prepared($db, 'INSERT INTO t (d) VALUES (:d)');
            foreach ($values as $value) {
                $insert->bindValue(':d', $value, SQLITE3_FLOAT);
                self::executed($insert);
                $insert->reset();
            }
            foreach ([5423.123456789012, 0.1 + 0.2] as $value) {
                $insert->bindValue(':d', $value);
                self::executed($insert);
                $insert->reset();
            }
            $stored = self::queried($db, 'SELECT d FROM t ORDER BY id')->fetchAll(SQLITE3_NUM);

            $cast = self::prepared($db, 'SELECT CAST(:v AS REAL) = 0.30000000000000004, typeof(:v)');
            $cast->bindValue(':v', 0.1 + 0.2, SQLITE3_FLOAT);
            $comparison = self::executed($cast)->fetchArray(SQLITE3_NUM);
            $cast->bindValue(':v', NAN, SQLITE3_FLOAT);
            $nan = self::executed($cast)->fetchArray(SQLITE3_NUM);

            $observation = [
                'stored' => array_column($stored ?: [], 0),
                'first' => $db->querySingle('SELECT d FROM t WHERE id = 1'),
                'compared' => [$comparison[0] ?? null, $nan[1] ?? null],
            ];
            $db->close();

            return $observation;
        });

        self::assertSame(
            [
                'stored' => [5423.123456789012, 0.30000000000000004, 1.0E-7, 1.0E+25, -2.5, 5.0, 2.5, 0.0, 1.0, INF, -INF, null, 5423.123456789012, 0.30000000000000004],
                'first' => 5423.123456789012,
                'compared' => [1, 'null'],
            ],
            $observed,
        );
    }

    public function testAFailedCallReturnsFalseAndRecordsItsErrorOnTheConnection(): void
    {
        $observed = $this->agree(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            $observations = [];
            foreach (['prepare', 'exec', 'query', 'querySingle'] as $method) {
                $returned = @$db->{$method}('SELEC x');
                $observations[$method] = [$returned, $db->lastErrorCode(), $db->lastErrorMsg()];
            }
            $db->close();

            return $observations;
        });

        $failure = [false, 1, 'near "SELEC": syntax error'];
        self::assertSame(
            ['prepare' => $failure, 'exec' => $failure, 'query' => $failure, 'querySingle' => $failure],
            $observed,
        );
    }

    /**
     * The subject alone tells a read that failed partway from one whose rows ran out, because
     * the extension leaves that to a last error a statement in between overwrites.
     */
    public function testAResultSaysWhetherItsReadFailedPartway(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY)');
        $db->exec('INSERT INTO t (id) VALUES (1), (2), (3)');

        $finished = $db->query('SELECT id FROM t ORDER BY id');
        self::assertInstanceOf(SqliteResultSet::class, $finished);
        $fresh = $finished->failedPartway();
        while ($finished->fetchArray(SQLITE3_NUM) !== false) {
            // Read to the end.
        }
        $broken = $db->query('SELECT id FROM t WHERE CASE WHEN id = 3 THEN abs(-9223372036854775807 - 1) ELSE 1 END ORDER BY id');
        self::assertInstanceOf(SqliteResultSet::class, $broken);
        $rows = 0;
        while (@$broken->fetchArray(SQLITE3_NUM) !== false) {
            $rows++;
        }
        $db->exec('SELECT 1');

        self::assertSame([false, false, 2, true], [$fresh, $finished->failedPartway(), $rows, $broken->failedPartway()]);
        $db->close();
    }

    public function testAnEmptyStatementDoesNotPrepare(): void
    {
        $observed = $this->agree(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            $observation = [@$db->prepare(''), $db->lastErrorCode(), $db->lastErrorMsg()];
            $db->close();

            return $observation;
        });

        self::assertSame([false, 0, 'not an error'], $observed);
    }

    public function testAFailedExecuteRecordsItsErrorOnTheConnectionAndChangesNothing(): void
    {
        $observed = $this->agree(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            self::seedFiveRows($db);
            $statement = self::prepared($db, "INSERT INTO t (id, v) VALUES (1, 'duplicate')");
            $observation = [@$statement->execute(), $db->lastErrorCode(), $db->lastErrorMsg(), $db->changes()];
            $db->close();

            return $observation;
        });

        self::assertSame([false, 19, 'UNIQUE constraint failed: t.id', 0], $observed);
    }

    public function testALockedDatabaseIsCodeFiveAfterAFailedExecute(): void
    {
        $observed = $this->agree(static function (string $engine, string $directory): array {
            $path = $directory . '/busy.db';
            $db = self::open($engine, $path);
            $db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY)');
            $holder = self::open($engine, $path);
            $holder->exec('BEGIN IMMEDIATE');

            $db->busyTimeout(0);
            $statement = self::prepared($db, 'INSERT INTO t DEFAULT VALUES');
            $observation = [@$statement->execute(), $db->lastErrorCode(), $db->lastErrorMsg()];

            $statement->close();
            $holder->exec('ROLLBACK');
            $holder->close();
            $db->close();

            return $observation;
        });

        self::assertSame([false, 5, 'database is locked'], $observed);
    }

    /**
     * `SqliteBusyRetry` executes the same bound statement again after a lock. PDO leaves a
     * statement that failed with SQLITE_BUSY unreset, and rebinding one is SQLITE_MISUSE.
     */
    public function testABoundStatementRunsAgainAfterALock(): void
    {
        $observed = $this->agree(static function (string $engine, string $directory): array {
            $path = $directory . '/retry.db';
            $db = self::open($engine, $path);
            $db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)');
            $holder = self::open($engine, $path);
            $holder->exec('BEGIN IMMEDIATE');

            $db->busyTimeout(0);
            $statement = self::prepared($db, 'INSERT INTO t (v) VALUES (:v)');
            $statement->bindValue(':v', 'retried', SQLITE3_TEXT);
            $locked = [@$statement->execute(), $db->lastErrorCode()];
            $holder->exec('ROLLBACK');
            $retried = [$statement->execute() !== false, $db->lastErrorCode()];
            $row = $db->querySingle('SELECT v FROM t');

            $statement->close();
            $holder->close();
            $db->close();

            return [$locked, $retried, $row];
        });

        self::assertSame([[false, 5], [true, 0], 'retried'], $observed);
    }

    public function testAReadOnlyDatabaseIsCodeEightAfterAFailedExecute(): void
    {
        $observed = $this->agree(static function (string $engine, string $directory): array {
            $path = $directory . '/read-only.db';
            $writer = self::open($engine, $path);
            $writer->exec('CREATE TABLE t (id INTEGER PRIMARY KEY)');
            $writer->close();

            $db = self::open($engine, $path, SQLITE3_OPEN_READONLY);
            $statement = self::prepared($db, 'INSERT INTO t DEFAULT VALUES');
            $observation = [@$statement->execute(), $db->lastErrorCode(), $db->lastErrorMsg()];
            $statement->close();
            $db->close();

            return $observation;
        });

        self::assertSame([false, 8, 'attempt to write a readonly database'], $observed);
    }

    public function testTheBusyTimeoutIsInMilliseconds(): void
    {
        $observed = $this->agree(static function (string $engine, string $directory): array {
            $path = $directory . '/timeout.db';
            $db = self::open($engine, $path);
            $db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY)');
            $holder = self::open($engine, $path);
            $holder->exec('BEGIN IMMEDIATE');

            $set = $db->busyTimeout(200);
            $started = hrtime(true);
            $written = @$db->exec('INSERT INTO t DEFAULT VALUES');
            $waitedMs = (hrtime(true) - $started) / 1e6;
            $code = $db->lastErrorCode();

            $holder->exec('ROLLBACK');
            $holder->close();
            $db->close();

            // The lower bound fails a timeout of zero, the upper one a timeout read as seconds.
            return [$set, $written, $code, $waitedMs >= 150 && $waitedMs < 5000];
        });

        self::assertSame([true, false, 5, true], $observed);
    }

    public function testLastInsertRowIdIsAnInteger(): void
    {
        $observed = $this->agree(static function (string $engine): int {
            $db = self::open($engine, ':memory:');
            self::seedFiveRows($db);
            $id = $db->lastInsertRowID();
            $db->close();

            return $id;
        });

        self::assertSame(5, $observed);
    }

    public function testChangesCountsTheLatestWriteAndIgnoresReadsAndSchemaChanges(): void
    {
        $observed = $this->agree(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            self::seedFiveRows($db);
            $observations = [];

            $db->exec("UPDATE t SET v = v || '' WHERE id <= 3");
            $observations['exec write'] = $db->changes();

            self::queried($db, 'SELECT * FROM t')->fetchArray();
            $observations['read'] = $db->changes();

            $db->exec('CREATE TABLE other (a)');
            $observations['schema change'] = $db->changes();

            $delete = self::prepared($db, 'DELETE FROM t WHERE id > ?');
            $delete->bindValue(1, 4, SQLITE3_INTEGER);
            self::executed($delete);
            $observations['statement write'] = $db->changes();

            $observations['querySingle write'] = [$db->querySingle("UPDATE t SET v = 'x' WHERE id <= 2"), $db->changes()];
            $db->close();

            return $observations;
        });

        self::assertSame(
            ['exec write' => 3, 'read' => 3, 'schema change' => 3, 'statement write' => 1, 'querySingle write' => [null, 2]],
            $observed,
        );
    }

    public function testClearUnbindsEveryParameter(): void
    {
        $observed = $this->agree(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            $statement = self::prepared($db, 'SELECT ?1 IS NULL');
            $statement->bindValue(1, 5, SQLITE3_INTEGER);
            $bound = self::executed($statement)->fetchArray(SQLITE3_NUM)[0] ?? null;
            $cleared = $statement->clear();
            $unbound = self::executed($statement)->fetchArray(SQLITE3_NUM)[0] ?? null;
            $db->close();

            return [$bound, $cleared, $unbound];
        });

        self::assertSame([0, true, 1], $observed);
    }

    public function testResetKeepsTheBindings(): void
    {
        $observed = $this->agree(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            $statement = self::prepared($db, 'SELECT ?1');
            $statement->bindValue(1, 7, SQLITE3_INTEGER);
            $first = self::executed($statement)->fetchArray(SQLITE3_NUM)[0] ?? null;
            $reset = $statement->reset();
            $second = self::executed($statement)->fetchArray(SQLITE3_NUM)[0] ?? null;
            $db->close();

            return [$first, $reset, $second];
        });

        self::assertSame([7, true, 7], $observed);
    }

    /** {@see testAFloatIsARealNumberWhereverItsParameterStands()} pins an untyped float. */
    public function testABindTakesItsTypeFromTheValueWhenNoTypeIsGiven(): void
    {
        $observed = $this->agree(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            $statement = self::prepared($db, 'SELECT typeof(?1), typeof(?2), typeof(?3), typeof(:named)');
            $statement->bindValue(1, 5);
            $statement->bindValue(2, 'five');
            $statement->bindValue(3, null);
            $statement->bindValue(':named', 6);
            $untyped = self::executed($statement)->fetchArray(SQLITE3_NUM);

            $statement = self::prepared($db, 'SELECT typeof(?1), typeof(?2), typeof(?3), typeof(?4)');
            $statement->bindValue(1, 5, SQLITE3_TEXT);
            $statement->bindValue(2, '5', SQLITE3_INTEGER);
            $statement->bindValue(3, null, SQLITE3_INTEGER);
            $statement->bindValue(4, 'ab', SQLITE3_BLOB);
            $typed = self::executed($statement)->fetchArray(SQLITE3_NUM);
            $db->close();

            return ['untyped' => $untyped, 'typed' => $typed];
        });

        self::assertSame(
            ['untyped' => ['integer', 'text', 'null', 'integer'], 'typed' => ['text', 'integer', 'null', 'blob']],
            $observed,
        );
    }

    public function testABindToAParameterTheStatementLacksFails(): void
    {
        $observed = $this->agree(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            $statement = self::prepared($db, 'SELECT :present');
            $observation = [
                @$statement->bindValue(':absent', 1, SQLITE3_INTEGER),
                @$statement->bindValue(0, 1, SQLITE3_INTEGER),
                $statement->bindValue('present', 1, SQLITE3_INTEGER),
            ];
            $db->close();

            return $observation;
        });

        self::assertSame([false, false, true], $observed);
    }

    public function testQuerySingleReturnsAValueARowOrNothing(): void
    {
        $observed = $this->agree(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            self::seedFiveRows($db);
            $observation = [
                'value' => $db->querySingle('SELECT id FROM t WHERE id = 1'),
                'row' => $db->querySingle('SELECT id, v FROM t WHERE id = 1', true),
                'no value' => $db->querySingle('SELECT id FROM t WHERE 0'),
                'no row' => $db->querySingle('SELECT id FROM t WHERE 0', true),
            ];
            $db->close();

            return $observation;
        });

        self::assertSame(
            ['value' => 1, 'row' => ['id' => 1, 'v' => 'v1'], 'no value' => null, 'no row' => []],
            $observed,
        );
    }

    public function testFetchedValuesKeepTheirTypes(): void
    {
        $observed = $this->agree(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            self::seedFiveRows($db);
            $sql = "SELECT 1 AS i, 1.5 AS f, 'x' AS s, NULL AS n, x'00ff' AS b";
            $observation = [
                'assoc' => self::queried($db, $sql)->fetchArray(SQLITE3_ASSOC),
                'num' => self::queried($db, $sql)->fetchArray(SQLITE3_NUM),
                'both' => self::queried($db, "SELECT 1 AS i, 'x' AS s")->fetchArray(),
                'empty' => self::queried($db, 'SELECT 1 WHERE 0')->fetchArray(),
                'all' => self::queried($db, 'SELECT id FROM t WHERE id <= 2 ORDER BY id')->fetchAll(SQLITE3_ASSOC),
                'all empty' => self::queried($db, 'SELECT id FROM t WHERE 0')->fetchAll(),
            ];
            $result = self::queried($db, 'SELECT 1');
            $result->fetchArray();
            $observation['after the last row'] = $result->fetchArray();
            $db->close();

            return $observation;
        });

        self::assertSame(
            [
                'assoc' => ['i' => 1, 'f' => 1.5, 's' => 'x', 'n' => null, 'b' => "\x00\xff"],
                'num' => [1, 1.5, 'x', null, "\x00\xff"],
                'both' => [0 => 1, 'i' => 1, 1 => 'x', 's' => 'x'],
                'empty' => false,
                'all' => [['id' => 1], ['id' => 2]],
                'all empty' => [],
                'after the last row' => false,
            ],
            $observed,
        );
    }

    public function testFinalizeAndCloseReturnTrue(): void
    {
        $observed = $this->agree(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            $observation = [
                self::queried($db, 'SELECT 1')->finalize(),
                self::prepared($db, 'SELECT 1')->close(),
                $db->close(),
            ];

            return $observation;
        });

        self::assertSame([true, true, true], $observed);
    }

    public function testAClosedConnectionReopensInPlaceAndLeavesItsStatementsDead(): void
    {
        $observed = $this->agree(static function (string $engine, string $directory): array {
            $path = $directory . '/reopen.db';
            $db = self::open($engine, $path);
            $db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY)');
            $db->exec('INSERT INTO t DEFAULT VALUES');
            $stale = self::prepared($db, 'SELECT count(*) FROM t');

            $observation = [
                'opening an open connection' => self::thrown(static function () use ($db, $path): void {
                    $db->open($path);
                }),
                'close' => $db->close(),
                'a call on a closed connection' => self::thrown(static function () use ($db): void {
                    $db->exec('SELECT 1');
                }),
            ];
            $db->open($path);
            $observation['rows after reopening'] = $db->querySingle('SELECT count(*) FROM t');
            $observation['a statement from before the close'] = self::thrown(static function () use ($stale): void {
                $stale->execute();
            });
            $db->close();

            return $observation;
        });

        self::assertSame(
            [
                'opening an open connection' => \Exception::class,
                'close' => true,
                'a call on a closed connection' => \Error::class,
                'rows after reopening' => 1,
                'a statement from before the close' => \Error::class,
            ],
            $observed,
        );
    }

    public function testAConnectionThatCannotOpenThrows(): void
    {
        $observed = $this->agree(static function (string $engine, string $directory): string {
            try {
                self::open($engine, $directory . '/missing/directory.db');
                // @phpstan-ignore catch.swallowedException (what is thrown is the observation under test)
            } catch (\Exception $e) {
                return $e->getMessage();
            }

            return 'opened';
        });

        self::assertSame('Unable to open database: unable to open database file', $observed);
    }

    public function testExceptionModeThrowsInsteadOfReturningFalse(): void
    {
        $observed = $this->agree(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            self::seedFiveRows($db);
            $observation = ['enable' => $db->enableExceptions(true)];
            $observation['exec'] = self::thrownMessage(static function () use ($db): void {
                $db->exec('SELEC x');
            });
            $observation['prepare'] = self::thrownMessage(static function () use ($db): void {
                $db->prepare('SELEC x');
            });
            $duplicate = self::prepared($db, "INSERT INTO t (id, v) VALUES (1, 'duplicate')");
            $observation['execute'] = self::thrownMessage(static function () use ($duplicate): void {
                $duplicate->execute();
            });
            $observation['disable'] = @$db->enableExceptions(false);
            $observation['after disabling'] = @$db->exec('SELEC x');
            $db->close();

            return $observation;
        });

        self::assertSame(
            [
                'enable' => false,
                'exec' => true,
                'prepare' => true,
                'execute' => true,
                'disable' => true,
                'after disabling' => false,
            ],
            array_map(static fn(mixed $value): mixed => is_string($value) ? $value !== '' : $value, $observed),
        );
        self::assertStringContainsString('near "SELEC": syntax error', self::stringAt($observed, 'exec'));
        self::assertStringContainsString('near "SELEC": syntax error', self::stringAt($observed, 'prepare'));
        self::assertStringContainsString('UNIQUE constraint failed: t.id', self::stringAt($observed, 'execute'));
    }

    public function testAnAuthorizerCanRefuseAStatement(): void
    {
        $observed = $this->agree(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            $db->exec('CREATE TABLE secret (a)');
            $observation = [
                'set' => $db->setAuthorizer(
                    static fn(int $action, ?string $table): int => $table === 'secret' ? SQLite3::DENY : SQLite3::OK,
                ),
                'refused' => [@$db->prepare('SELECT a FROM secret'), $db->lastErrorCode(), $db->lastErrorMsg()],
                'unset' => $db->setAuthorizer(null),
                'allowed' => $db->prepare('SELECT a FROM secret') !== false,
            ];
            $db->close();

            return $observation;
        });

        self::assertSame(
            ['set' => true, 'refused' => [false, 23, 'access to secret.a is prohibited'], 'unset' => true, 'allowed' => true],
            $observed,
        );
    }

    /**
     * No failure path of this suite raises a PHP warning or deprecation on the subject, which
     * is what lets a caller drop the `@` the extension needed. Each path still fails, and the
     * subject's outcomes are pinned so that a path which stopped failing cannot pass here.
     */
    public function testNoFailurePathRaisesAWarningOrADeprecation(): void
    {
        $observations = $this->observeBoth(static function (string $engine, string $directory): array {
            $observed = [];
            foreach (self::failurePaths() as $name => $path) {
                $raised = [];
                set_error_handler(static function (int $level) use (&$raised): bool {
                    $raised[] = $level;

                    return true;
                });
                try {
                    $outcome = $path($engine, $directory . '/' . count($observed) . '.db');
                } finally {
                    restore_error_handler();
                }
                $observed[$name] = ['raised' => $raised, 'outcome' => $outcome];
            }

            return $observed;
        });

        $subject = $observations['subject'];
        $oracle = $observations['oracle'];
        self::assertSame(array_keys(self::SUBJECT_FAILURE_OUTCOMES), array_keys($subject));
        foreach (self::SUBJECT_FAILURE_OUTCOMES as $name => $outcome) {
            self::assertSame([], $subject[$name]['raised'], $name);
            self::assertSame($outcome, $subject[$name]['outcome'], $name);
            self::assertSame(self::ORACLE_FAILURE_RAISES[$name], $oracle[$name]['raised'], $name);
        }
    }

    /**
     * A result that goes out of scope unfinished resets its statement, so the connection
     * holds no read and sees a row another connection commits afterwards.
     */
    public function testAFreedResultReleasesItsRead(): void
    {
        $observed = $this->agree(static function (string $engine, string $directory): array {
            $path = $directory . '/snapshot.db';
            $db = self::open($engine, $path);
            $db->exec('PRAGMA journal_mode = WAL');
            self::seedFiveRows($db);
            $writer = self::open($engine, $path);

            $statement = self::prepared($db, 'SELECT id FROM t ORDER BY id');
            $first = self::executed($statement)->fetchArray(SQLITE3_NUM);
            $writer->exec("INSERT INTO t (v) VALUES ('v6')");
            $count = $db->querySingle('SELECT count(*) FROM t');

            $statement->close();
            $writer->close();
            $db->close();

            return [$first, $count];
        });

        self::assertSame([[1], 6], $observed);
    }

    /**
     * Closing a statement ends the read of a result set still referenced, so a write after
     * another connection commits succeeds, and a fetch from that result throws `Error`.
     */
    public function testClosingAStatementEndsTheReadOfAResultStillReferenced(): void
    {
        $observed = $this->agree(static function (string $engine, string $directory): array {
            $path = $directory . '/closed-statement.db';
            $db = self::open($engine, $path);
            $db->exec('PRAGMA journal_mode = WAL');
            self::seedFiveRows($db);
            $db->busyTimeout(100);
            $statement = self::prepared($db, 'SELECT id FROM t ORDER BY id');
            $result = self::executed($statement);
            $first = $result->fetchArray(SQLITE3_NUM);
            $statement->close();

            $writer = self::open($engine, $path);
            $writer->exec("INSERT INTO t (v) VALUES ('v6')");
            $writer->close();

            $observation = [
                'first' => $first,
                'write' => @$db->exec("INSERT INTO t (v) VALUES ('v7')"),
                'error' => $db->lastErrorMsg(),
                'fetchArray' => self::thrown(static function () use ($result): void {
                    $result->fetchArray();
                }),
                'fetchAll' => self::thrown(static function () use ($result): void {
                    $result->fetchAll();
                }),
            ];
            unset($result);
            $db->close();

            return $observation;
        });

        self::assertSame(
            ['first' => [1], 'write' => true, 'error' => 'not an error', 'fetchArray' => \Error::class, 'fetchAll' => \Error::class],
            $observed,
        );
    }

    /**
     * A result that was never fetched holds a read on the subject and none on the oracle.
     *
     * The extension resets a statement after its first step and runs it again on the first
     * fetch. `Pdo\Sqlite` leaves it on its first row, so the held result pins the WAL snapshot
     * and a write after another connection commits fails busy until the result is freed.
     */
    public function testAnUnfetchedResultHoldsAReadOnlyOnTheSubject(): void
    {
        $observations = $this->observeBoth(static function (string $engine, string $directory): array {
            $path = $directory . '/unfetched.db';
            $db = self::open($engine, $path);
            $db->exec('PRAGMA journal_mode = WAL');
            self::seedFiveRows($db);
            $db->busyTimeout(100);
            $held = self::queried($db, 'SELECT id FROM t');

            $writer = self::open($engine, $path);
            $writer->exec("INSERT INTO t (v) VALUES ('v6')");
            $writer->close();

            $observation = [
                'write while held' => @$db->exec("INSERT INTO t (v) VALUES ('v7')"),
                'error' => [$db->lastErrorCode(), $db->lastErrorMsg()],
            ];
            unset($held);
            $observation['write once freed'] = $db->exec("INSERT INTO t (v) VALUES ('v8')");
            $db->close();

            return $observation;
        });

        self::assertSame(
            ['write while held' => true, 'error' => [0, 'not an error'], 'write once freed' => true],
            $observations['oracle'],
        );
        self::assertSame(
            ['write while held' => false, 'error' => [5, 'database is locked'], 'write once freed' => true],
            $observations['subject'],
        );
    }

    /**
     * A `RETURNING` write counts every row once its result is finalized, on both engines.
     *
     * Before that the subject reports the previous statement's count, because `Pdo\Sqlite`
     * leaves the statement on its first returned row. The extension has already reset it.
     */
    public function testAReturningWriteCountsOnceItsResultIsFinalized(): void
    {
        $observations = $this->observeBoth(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            self::seedFiveRows($db);
            $db->exec('DELETE FROM t WHERE id = 5');
            $result = self::executed(self::prepared($db, "UPDATE t SET v = v || '+' RETURNING id"));
            $open = $db->changes();
            $result->finalize();
            $observation = [
                'while open' => $open,
                'once finalized' => $db->changes(),
                'rows' => $db->querySingle("SELECT group_concat(v, ',') FROM t"),
            ];
            $db->close();

            return $observation;
        });

        self::assertSame(
            ['while open' => 4, 'once finalized' => 4, 'rows' => 'v1+,v2+,v3+,v4+'],
            $observations['oracle'],
        );
        self::assertSame(
            ['while open' => 1, 'once finalized' => 4, 'rows' => 'v1+,v2+,v3+,v4+'],
            $observations['subject'],
        );
    }

    /**
     * A successful call clears the last error on both engines, and
     * {@see SqliteConnection::keepingLastError()} restores it after the calls it wraps.
     */
    public function testASuccessfulCallClearsTheLastErrorUnlessItIsKept(): void
    {
        $observed = $this->agree(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            $failed = @$db->exec('INSERT INTO missing VALUES (1)');
            $observation = [$failed, $db->lastErrorCode(), $db->exec('SELECT 1'), $db->lastErrorCode(), $db->lastErrorMsg()];
            $db->close();

            return $observation;
        });
        self::assertSame([false, 1, true, 0, 'not an error'], $observed);

        $db = new SqliteConnection(':memory:');
        $db->exec('INSERT INTO missing VALUES (1)');
        $kept = $db->keepingLastError(static fn(): bool => $db->exec('SELECT 1'));
        $afterSuccess = [$kept, $db->lastErrorCode(), $db->lastErrorMsg()];
        $db->exec('BEGIN');
        $refused = $db->keepingLastError(static fn(): bool => $db->exec('BEGIN'));
        $afterFailure = [$refused, $db->lastErrorCode(), $db->lastErrorMsg()];
        $db->exec('ROLLBACK');
        $db->exec('INSERT INTO missing VALUES (1)');
        $db->enableExceptions(true);
        $thrown = self::thrown(static function () use ($db): void {
            $db->keepingLastError(static fn(): bool => $db->exec('SELECT * FROM absent'));
        });
        $afterThrow = [$thrown, $db->lastErrorCode(), $db->lastErrorMsg()];
        $db->close();

        self::assertSame([true, 1, 'no such table: missing'], $afterSuccess);
        self::assertSame([false, 0, 'not an error'], $afterFailure);
        self::assertSame([\Exception::class, 1, 'no such table: missing'], $afterThrow);
    }

    /**
     * `$result = $statement->execute()` in a loop frees the previous result after the new one
     * exists, and the new result keeps its rows.
     */
    public function testReassigningAResultKeepsTheNewRows(): void
    {
        $observed = $this->agree(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            self::seedFiveRows($db);
            $statement = self::prepared($db, 'SELECT id FROM t WHERE id >= ? ORDER BY id');
            $rows = [];
            $result = null;
            foreach ([2, 4] as $from) {
                $statement->bindValue(1, $from, SQLITE3_INTEGER);
                $result = self::executed($statement);
                $rows[] = $result->fetchArray(SQLITE3_NUM);
                $rows[] = $result->fetchArray(SQLITE3_NUM);
            }
            unset($result);
            $db->close();

            return $rows;
        });

        self::assertSame([[2], [3], [4], [5]], $observed);
    }

    /** A statement left alive holds nothing open once the connection closes. */
    public function testClosingReleasesTheFileWhileAStatementIsStillHeld(): void
    {
        $observed = $this->agree(static function (string $engine, string $directory): bool {
            $path = $directory . '/closed.db';
            $db = self::open($engine, $path);
            self::seedFiveRows($db);
            $statement = self::prepared($db, 'SELECT id FROM t');
            $result = self::executed($statement);
            $result->fetchArray();
            $db->close();

            $deleted = @unlink($path);
            unset($result, $statement);

            return $deleted;
        });

        self::assertTrue($observed);
    }

    /** A bind to an absent name binds nothing, and the statement still runs with the rest. */
    public function testAStatementRunsAfterABindToAnAbsentName(): void
    {
        $observed = $this->agree(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            $statement = self::prepared($db, 'SELECT :present, typeof(:presently)');
            $observation = [
                $statement->bindValue(':absent', 1, SQLITE3_INTEGER),
                $statement->bindValue(':present', 2, SQLITE3_INTEGER),
                self::executed($statement)->fetchArray(SQLITE3_NUM),
            ];
            $db->close();

            return $observation;
        });

        self::assertSame([false, true, [2, 'null']], $observed);
    }

    /**
     * The subject finds a name by its text, so a name that occurs only inside a literal
     * counts as present. The bind then fails the run loudly with SQLITE_RANGE, where
     * `SQLite3Stmt` refused the bind and ran the statement without it.
     */
    public function testANameOnlyInALiteralFailsTheRunLoudly(): void
    {
        $db = new SqliteConnection(':memory:');
        $statement = self::prepared($db, "SELECT ':absent'");
        $bound = $statement->bindValue(':absent', 1, SQLITE3_INTEGER);
        $observation = [$bound, $statement->execute(), $db->lastErrorCode(), $db->lastErrorMsg()];
        $db->close();

        self::assertSame([true, false, 25, 'column index out of range'], $observation);
    }

    /** `SQLITE3_BOTH` puts each position before its name, and a repeated name keeps its place. */
    public function testBothModeKeepsTheExtensionKeyOrder(): void
    {
        $observed = $this->agree(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            self::seedFiveRows($db);
            $observation = [
                'repeated' => self::queried($db, "SELECT 1 AS a, 'x' AS b, 2 AS a")->fetchArray(),
                'numeric name' => self::queried($db, 'SELECT 7')->fetchArray(),
                'all' => self::queried($db, 'SELECT id FROM t WHERE id <= 2 ORDER BY id')->fetchAll(),
            ];
            $db->close();

            return $observation;
        });

        self::assertSame(
            [
                'repeated' => [0 => 1, 'a' => 2, 1 => 'x', 'b' => 'x', 2 => 2],
                'numeric name' => [0 => 7, 7 => 7],
                'all' => [[0 => 1, 'id' => 1], [0 => 2, 'id' => 2]],
            ],
            $observed,
        );
    }

    /** Statements with nothing to run, and writes through the read methods. */
    public function testEmptyStatementsAndWritesThroughReadMethods(): void
    {
        $observed = $this->agree(static function (string $engine): array {
            $db = self::open($engine, ':memory:');
            self::seedFiveRows($db);
            $observation = [
                'exec empty' => $db->exec(''),
                'query empty' => @$db->query(''),
                'querySingle empty' => @$db->querySingle(''),
                'query blank' => @$db->query('  '),
                'querySingle write' => $db->querySingle("UPDATE t SET v = 'w' WHERE id = 1"),
                'querySingle write row' => $db->querySingle("UPDATE t SET v = 'w' WHERE id <= 2", true),
                'changes' => $db->changes(),
                'error' => [$db->lastErrorCode(), $db->lastErrorMsg()],
            ];
            $db->close();

            return $observation;
        });

        self::assertSame(
            [
                'exec empty' => true,
                'query empty' => false,
                'querySingle empty' => false,
                'query blank' => false,
                'querySingle write' => null,
                'querySingle write row' => [],
                'changes' => 2,
                'error' => [0, 'not an error'],
            ],
            $observed,
        );
    }

    public function testEscapeStringDoublesEachQuote(): void
    {
        self::assertSame(SQLite3::escapeString("it's"), SqliteConnection::escapeString("it's"));
        self::assertSame("it''s", SqliteConnection::escapeString("it's"));
    }

    /**
     * A test double subclasses the connection, as `ObservingSqliteConnection` subclasses
     * `SQLite3`. `query()` and `querySingle()` never reach an overridden `prepare()`.
     */
    public function testAnOverrideSeesTheCallsASubclassOfTheExtensionSees(): void
    {
        $oracle = new CountingSqlite3ForContract(':memory:');
        $subject = new CountingSqliteConnectionForContract(':memory:');
        foreach ([$oracle, $subject] as $db) {
            $db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY)');
            $db->prepare('SELECT id FROM t');
            $db->query('SELECT id FROM t');
            $db->querySingle('SELECT id FROM t');
        }

        self::assertSame(['prepare' => 1, 'exec' => 1], $oracle->calls);
        self::assertSame($oracle->calls, $subject->calls);
        $oracle->close();
        $subject->close();
    }

    public function testTheClassesCanBeStubbed(): void
    {
        $connection = self::createStub(SqliteConnection::class);
        $connection->method('lastErrorCode')->willReturn(5);
        $statement = self::createStub(SqliteStatement::class);
        $statement->method('execute')->willReturn(false);

        self::assertSame(5, $connection->lastErrorCode());
        self::assertFalse($statement->execute());
        self::assertInstanceOf(SqliteResultSet::class, self::createStub(SqliteResultSet::class));
    }

    /**
     * Runs $case on the oracle and on the subject, asserts they observe the same, and
     * returns the observation.
     *
     * @template T
     * @param Closure(string, string): T $case Called with the engine and a directory of its own.
     * @return T
     */
    private function agree(Closure $case): mixed
    {
        $observations = $this->observeBoth($case);
        self::assertSame($observations['oracle'], $observations['subject'], 'SqliteConnection disagrees with SQLite3');

        return $observations['subject'];
    }

    /**
     * @template T
     * @param Closure(string, string): T $case Called with the engine and a directory of its own.
     * @return array{oracle: T, subject: T}
     */
    private function observeBoth(Closure $case): array
    {
        return [
            'oracle' => $case(self::ORACLE, $this->createTemporaryDirectory('sqlite-contract-oracle')),
            'subject' => $case(self::SUBJECT, $this->createTemporaryDirectory('sqlite-contract-subject')),
        ];
    }

    /** Opens $filename on the named engine. */
    private static function open(
        string $engine,
        string $filename,
        int $flags = SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE,
    ): SQLite3|SqliteConnection {
        return $engine === self::ORACLE ? new SQLite3($filename, $flags) : new SqliteConnection($filename, $flags);
    }

    private static function seedFiveRows(SQLite3|SqliteConnection $db): void
    {
        self::assertTrue($db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)'));
        for ($i = 1; $i <= 5; $i++) {
            self::assertTrue($db->exec("INSERT INTO t (v) VALUES ('v" . $i . "')"));
        }
    }

    /**
     * Every failure path the cases above drive, each on a connection of its own.
     *
     * @return array<string, Closure(string, string): mixed> Called with the engine and a database path of its own.
     */
    private static function failurePaths(): array
    {
        return [
            'exec, a syntax error' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static fn(SQLite3|SqliteConnection $db): bool => $db->exec('SELEC x'),
            ),
            'prepare, a syntax error' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static fn(SQLite3|SqliteConnection $db): bool => $db->prepare('SELEC x') !== false,
            ),
            'query, a syntax error' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static fn(SQLite3|SqliteConnection $db): bool => $db->query('SELEC x') !== false,
            ),
            'querySingle, a syntax error' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static fn(SQLite3|SqliteConnection $db): mixed => $db->querySingle('SELEC x'),
            ),
            'prepare, an empty statement' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static fn(SQLite3|SqliteConnection $db): bool => $db->prepare('') !== false,
            ),
            'query, an empty statement' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static fn(SQLite3|SqliteConnection $db): bool => $db->query('') !== false,
            ),
            'query, a blank statement' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static fn(SQLite3|SqliteConnection $db): bool => $db->query('  ') !== false,
            ),
            'querySingle, an empty statement' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static fn(SQLite3|SqliteConnection $db): mixed => $db->querySingle(''),
            ),
            'querySingle, a blank statement' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static fn(SQLite3|SqliteConnection $db): mixed => $db->querySingle('  '),
            ),
            'execute, a constraint' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static fn(SQLite3|SqliteConnection $db): bool
                    => self::prepared($db, "INSERT INTO t (id, v) VALUES (1, 'duplicate')")->execute() !== false,
            ),
            'query, a constraint' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static fn(SQLite3|SqliteConnection $db): bool
                    => $db->query("INSERT INTO t (id, v) VALUES (1, 'duplicate')") !== false,
            ),
            'querySingle, a constraint' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static fn(SQLite3|SqliteConnection $db): mixed
                    => $db->querySingle("INSERT INTO t (id, v) VALUES (1, 'duplicate')"),
            ),
            'execute, a locked database, then the retry' => static function (string $engine, string $path): array {
                $db = self::open($engine, $path);
                $db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY)');
                $holder = self::open($engine, $path);
                $holder->exec('BEGIN IMMEDIATE');
                $db->busyTimeout(0);
                $statement = self::prepared($db, 'INSERT INTO t DEFAULT VALUES');
                $locked = [$statement->execute() !== false, $db->lastErrorCode()];
                $holder->exec('ROLLBACK');
                $retried = [$statement->execute() !== false, $db->lastErrorCode()];
                $statement->close();
                $holder->close();
                $db->close();

                return [$locked, $retried];
            },
            'exec, a locked database' => static function (string $engine, string $path): array {
                $db = self::open($engine, $path);
                $db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY)');
                $holder = self::open($engine, $path);
                $holder->exec('BEGIN IMMEDIATE');
                $db->busyTimeout(0);
                $observation = [$db->exec('INSERT INTO t DEFAULT VALUES'), $db->lastErrorCode()];
                $holder->exec('ROLLBACK');
                $holder->close();
                $db->close();

                return $observation;
            },
            'execute, a read-only database' => static function (string $engine, string $path): array {
                $writer = self::open($engine, $path);
                $writer->exec('CREATE TABLE t (id INTEGER PRIMARY KEY)');
                $writer->close();
                $db = self::open($engine, $path, SQLITE3_OPEN_READONLY);
                $statement = self::prepared($db, 'INSERT INTO t DEFAULT VALUES');
                $observation = [$statement->execute() !== false, $db->lastErrorCode()];
                $statement->close();
                $db->close();

                return $observation;
            },
            'bindValue, an absent name and position 0' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static function (SQLite3|SqliteConnection $db): array {
                    $statement = self::prepared($db, 'SELECT :present');

                    return [$statement->bindValue(':absent', 1, SQLITE3_INTEGER), $statement->bindValue(0, 1, SQLITE3_INTEGER)];
                },
            ),
            'execute, a name found only in a literal' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static function (SQLite3|SqliteConnection $db): array {
                    $statement = self::prepared($db, "SELECT ':absent'");

                    return [$statement->bindValue(':absent', 1, SQLITE3_INTEGER), $statement->execute() !== false];
                },
            ),
            'execute, a position past the last parameter' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static function (SQLite3|SqliteConnection $db): array {
                    $statement = self::prepared($db, 'SELECT ?');

                    return [$statement->bindValue(2, 1, SQLITE3_INTEGER), $statement->execute() !== false];
                },
            ),
            'prepare, refused by the authorizer' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static function (SQLite3|SqliteConnection $db): bool {
                    $db->setAuthorizer(static fn(int $action, ?string $table): int => $table === 't' ? SQLite3::DENY : SQLite3::OK);

                    return $db->prepare('SELECT id FROM t') !== false;
                },
            ),
            'fetchArray, an error after two rows' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static fn(SQLite3|SqliteConnection $db): array => self::fetchedIds($db, SQLITE3_NUM),
            ),
            'fetchArray in both mode, an error after two rows' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static fn(SQLite3|SqliteConnection $db): array => self::fetchedIds($db, SQLITE3_BOTH),
            ),
            'fetchAll, an error after two rows' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static fn(SQLite3|SqliteConnection $db): mixed
                    => self::queried($db, self::OVERFLOW_ON_THE_THIRD_ROW)->fetchAll(SQLITE3_NUM),
            ),
            'fetchAll in both mode, an error after two rows' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static fn(SQLite3|SqliteConnection $db): mixed
                    => self::queried($db, self::OVERFLOW_ON_THE_THIRD_ROW)->fetchAll(),
            ),
            'reset, after a failed execute' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static function (SQLite3|SqliteConnection $db): array {
                    $statement = self::prepared($db, "INSERT INTO t (id, v) VALUES (1, 'duplicate')");

                    return [$statement->execute() !== false, $statement->reset()];
                },
            ),
            'exec, in exception mode' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static function (SQLite3|SqliteConnection $db): bool {
                    $db->enableExceptions(true);

                    return $db->exec('SELEC x');
                },
            ),
            'prepare, in exception mode' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static function (SQLite3|SqliteConnection $db): bool {
                    $db->enableExceptions(true);

                    return $db->prepare('SELEC x') !== false;
                },
            ),
            'query, in exception mode' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static function (SQLite3|SqliteConnection $db): bool {
                    $db->enableExceptions(true);

                    return $db->query('SELEC x') !== false;
                },
            ),
            'querySingle, in exception mode' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static function (SQLite3|SqliteConnection $db): mixed {
                    $db->enableExceptions(true);

                    return $db->querySingle('SELEC x');
                },
            ),
            'execute, in exception mode' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static function (SQLite3|SqliteConnection $db): bool {
                    $statement = self::prepared($db, "INSERT INTO t (id, v) VALUES (1, 'duplicate')");
                    $db->enableExceptions(true);

                    return $statement->execute() !== false;
                },
            ),
            'fetchArray, in exception mode' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static function (SQLite3|SqliteConnection $db): array {
                    $db->enableExceptions(true);

                    return self::fetchedIds($db, SQLITE3_NUM);
                },
            ),
            'enableExceptions, turning them off' => static fn(string $engine): array => self::failOnSeeded(
                $engine,
                static fn(SQLite3|SqliteConnection $db): bool => $db->enableExceptions(false),
            ),
            'the constructor, a missing directory' => static fn(string $engine, string $path): string => self::thrown(
                static function () use ($engine, $path): void {
                    self::open($engine, $path . '.missing/database.db');
                },
            ),
            'open, an open connection' => static function (string $engine, string $path): string {
                $db = self::open($engine, $path);
                $thrown = self::thrown(static function () use ($db, $path): void {
                    $db->open($path);
                });
                $db->close();

                return $thrown;
            },
            'every call on a closed connection' => static function (string $engine): array {
                $db = self::open($engine, ':memory:');
                $db->close();

                return array_map(self::thrown(...), [
                    static function () use ($db): void {
                        $db->exec('SELECT 1');
                    },
                    static function () use ($db): void {
                        $db->prepare('SELECT 1');
                    },
                    static function () use ($db): void {
                        $db->query('SELECT 1');
                    },
                    static function () use ($db): void {
                        $db->querySingle('SELECT 1');
                    },
                    static function () use ($db): void {
                        $db->lastInsertRowID();
                    },
                    static function () use ($db): void {
                        $db->changes();
                    },
                    static function () use ($db): void {
                        $db->busyTimeout(1);
                    },
                ]);
            },
            'a statement after its connection closed' => static function (string $engine): array {
                $db = self::open($engine, ':memory:');
                $statement = self::prepared($db, 'SELECT ?');
                $db->close();

                return [
                    self::thrown(static function () use ($statement): void {
                        $statement->bindValue(1, 1, SQLITE3_INTEGER);
                    }),
                    self::thrown(static function () use ($statement): void {
                        $statement->execute();
                    }),
                ];
            },
            'a result set after finalize' => static function (string $engine): array {
                $db = self::open($engine, ':memory:');
                $result = self::queried($db, 'SELECT 1');
                $result->finalize();
                $observation = [
                    self::thrown(static function () use ($result): void {
                        $result->fetchArray();
                    }),
                    self::thrown(static function () use ($result): void {
                        $result->fetchAll();
                    }),
                ];
                $db->close();

                return $observation;
            },
        ];
    }

    /**
     * Runs $call on a seeded in-memory connection, and returns what it returned or the class
     * it threw, with the last error code afterwards.
     *
     * @param Closure(SQLite3|SqliteConnection): mixed $call
     * @return array{mixed, int}
     */
    private static function failOnSeeded(string $engine, Closure $call): array
    {
        $db = self::open($engine, ':memory:');
        self::seedFiveRows($db);
        try {
            $returned = $call($db);
            // @phpstan-ignore catch.swallowedException (what is thrown is the observation under test)
        } catch (\Throwable $e) {
            $returned = $e::class;
        }
        $observation = [$returned, $db->lastErrorCode()];
        $db->close();

        return $observation;
    }

    /**
     * The ids fetched one row at a time from {@see self::OVERFLOW_ON_THE_THIRD_ROW} until a fetch
     * returns false.
     *
     * @return list<mixed>
     */
    private static function fetchedIds(SQLite3|SqliteConnection $db, int $mode): array
    {
        $result = self::queried($db, self::OVERFLOW_ON_THE_THIRD_ROW);
        $ids = [];
        while (is_array($row = $result->fetchArray($mode))) {
            $ids[] = $row[0] ?? null;
        }

        return $ids;
    }

    private static function prepared(SQLite3|SqliteConnection $db, string $sql): SQLite3Stmt|SqliteStatement
    {
        $statement = $db->prepare($sql);
        self::assertNotFalse($statement, $db->lastErrorMsg());

        return $statement;
    }

    private static function executed(SQLite3Stmt|SqliteStatement $statement): SQLite3Result|SqliteResultSet
    {
        $result = $statement->execute();
        self::assertNotFalse($result);

        return $result;
    }

    private static function queried(SQLite3|SqliteConnection $db, string $sql): SQLite3Result|SqliteResultSet
    {
        $result = $db->query($sql);
        self::assertNotFalse($result, $db->lastErrorMsg());

        return $result;
    }

    /**
     * The class of what $call throws, which the two engines must share, or 'none'.
     *
     * @param Closure(): void $call
     */
    private static function thrown(Closure $call): string
    {
        try {
            $call();
            // @phpstan-ignore catch.swallowedException (what is thrown is the observation under test)
        } catch (\Throwable $e) {
            return $e instanceof \Exception ? \Exception::class : \Error::class;
        }

        return 'none';
    }

    /**
     * The message of the exception $call throws, or '' when it throws none.
     *
     * @param Closure(): void $call
     */
    private static function thrownMessage(Closure $call): string
    {
        try {
            $call();
            // @phpstan-ignore catch.swallowedException (what is thrown is the observation under test)
        } catch (\Exception $e) {
            return $e->getMessage();
        }

        return '';
    }

    /** @param array<string, mixed> $observed */
    private static function stringAt(array $observed, string $key): string
    {
        $value = $observed[$key] ?? null;
        self::assertIsString($value);

        return $value;
    }
}

/** A subclass of the extension that counts the calls reaching two of its overrides. */
final class CountingSqlite3ForContract extends SQLite3
{
    /** @var array{prepare: int, exec: int} */
    public array $calls = ['prepare' => 0, 'exec' => 0];

    public function prepare(string $query): SQLite3Stmt|false
    {
        $this->calls['prepare']++;

        return parent::prepare($query);
    }

    public function exec(string $query): bool
    {
        $this->calls['exec']++;

        return parent::exec($query);
    }
}

/** The same double written against {@see SqliteConnection}. */
final class CountingSqliteConnectionForContract extends SqliteConnection
{
    /** @var array{prepare: int, exec: int} */
    public array $calls = ['prepare' => 0, 'exec' => 0];

    public function prepare(string $query): SqliteStatement|false
    {
        $this->calls['prepare']++;

        return parent::prepare($query);
    }

    public function exec(string $query): bool
    {
        $this->calls['exec']++;

        return parent::exec($query);
    }
}
