<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\RecoverableConnection;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Tests the read/write helpers on SqliteStatementRunner against an
 * in-memory SQLite database.
 *
 * Per the house rules, tests assert the Result outcome (success/failure +
 * subtype), not internal calls.
 */
final class SqliteStatementRunnerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * Delivers rows 1 and 2, then fails at run time on row 3, because `abs()` of the smallest
     * integer overflows. The first row steps during execute, so the failure comes partway.
     */
    private const string FAILS_ON_THE_THIRD_ROW = 'SELECT id FROM test_items'
        . ' WHERE CASE WHEN id = 3 THEN abs(-9223372036854775807 - 1) ELSE 1 END ORDER BY id';

    private SqliteConnection $db;

    /** @var LoggerInterface&Stub */
    private LoggerInterface $logger;

    private SqliteStatementRunner $runner;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');

        $this->logger = self::createStub(LoggerInterface::class);

        $this->runner = new SqliteStatementRunner($this->db, $this->logger);

        // Create a minimal table for tests.
        $this->db->exec(
            'CREATE TABLE test_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                value INTEGER NOT NULL DEFAULT 0
            )',
        );
    }


    /** Prepared writes preserve bound values and report their own affected count. */
    public function testPreparedWriteReturnsItsAffectedCount(): void
    {
        $stmt = $this->db->prepare('INSERT INTO test_items (name, value) VALUES (:name, :value)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':name', 'prepared');
        $stmt->bindValue(':value', 17, SQLITE3_INTEGER);
        $result = $this->runner->executePreparedWrite($stmt, 'prepared insert');
        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue());
        self::assertSame('prepared', $this->db->querySingle('SELECT name FROM test_items'));
        self::assertSame(17, $this->db->querySingle('SELECT value FROM test_items'));
    }

    /** A refused prepared write returns a database failure in either exception mode. */
    #[\PHPUnit\Framework\Attributes\DataProvider('exceptionModes')]
    public function testPreparedWriteRefusalReturnsFailure(bool $exceptions): void
    {
        $this->db->exec("CREATE TRIGGER refuse_write BEFORE INSERT ON test_items BEGIN SELECT RAISE(ABORT, 'write refused'); END");
        $this->db->enableExceptions($exceptions);
        $stmt = $this->db->prepare("INSERT INTO test_items (name) VALUES ('refused')");
        self::assertNotFalse($stmt);
        $result = $this->runner->executePreparedWrite($stmt, 'prepared refusal', 'test');
        self::assertTrue($result->isDatabaseFailure());
        self::assertStringContainsString('write refused', $result->getMessage());
        self::assertSame('test', $result->getCategory());
        self::assertSame($exceptions, $this->db->enableExceptions(false));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM test_items'));
    }

    /** @return array<string, array{bool}> */
    public static function exceptionModes(): array
    {
        return ['normal' => [false], 'exceptions' => [true]];
    }

    //
    // fetchAll
    //

    /**
     * Every statement's debug line ends with how long the statement took, so a log shows which
     * statement of a slow request was the slow one.
     */
    public function testEachStatementsMessageSaysHowLongItTook(): void
    {
        $this->db->exec("INSERT INTO test_items (name, value) VALUES ('a', 1), ('b', 2)");
        $messages = [
            $this->runner->fetchAll('SELECT id FROM test_items', [], 'all')->getMessage(),
            $this->runner->fetchOne('SELECT id FROM test_items', [], 'one')->getMessage(),
            $this->runner->fetchOne('SELECT id FROM test_items WHERE id = 99', [], 'none')->getMessage(),
            $this->runner->fetchScalarInt('SELECT COUNT(*) FROM test_items', [], 'scalar')->getMessage(),
            $this->runner->fetchScalarInt('SELECT id FROM test_items WHERE id = 99', [], 'no scalar')->getMessage(),
            $this->runner->fetchColumnList('SELECT id FROM test_items', [], 'list')->getMessage(),
            $this->runner->exists('SELECT id FROM test_items', [], 'exists')->getMessage(),
            $this->runner->fetchUntil('SELECT id FROM test_items', [], 'until', static fn(array $row): bool => true)->getMessage(),
            $this->runner->execute('UPDATE test_items SET value = 3', [], 'write')->getMessage(),
            $this->runner->executeReturning('UPDATE test_items SET value = 4 RETURNING id', [], 'returning')->getMessage(),
        ];

        foreach ($messages as $message) {
            self::assertMatchesRegularExpression('/ in \d+(\.\d)? ms\.$/', $message);
        }
        self::assertStringStartsWith('all: loaded in ', $messages[0]);
        self::assertStringStartsWith('write: executed (2 row(s) affected) in ', $messages[8]);
    }

    /**
     * A statement that took the slow time or longer is logged by the runner itself, because a
     * caller that never logs the statement's Result would leave no line for it.
     */
    public function testAStatementThatTookTheSlowTimeIsLoggedByTheRunner(): void
    {
        $spy = new SpyLogger();
        $slow = new SqliteStatementRunner($this->db, $spy, slowStatementMs: 0);
        $quick = new SqliteStatementRunner($this->db, $spy, slowStatementMs: 60_000);

        self::assertTrue($slow->fetchScalarInt('SELECT COUNT(*) FROM test_items', [], 'count items', 'TestRepo')->isSuccess());
        self::assertTrue($slow->execute('UPDATE test_items SET value = 3', [], 'set values', 'TestRepo')->isSuccess());
        self::assertTrue($quick->fetchAll('SELECT id FROM test_items', [], 'quick read', 'TestRepo')->isSuccess());

        $lines = array_values(array_filter(
            array_map(static fn(array $entry): string => is_string($entry['message']) ? $entry['message'] : '', $spy->entries),
            static fn(string $message): bool => str_starts_with($message, 'Slow statement'),
        ));
        self::assertCount(2, $lines);
        self::assertMatchesRegularExpression('/^Slow statement: count items took \d+\.\d ms\.$/', $lines[0]);
        self::assertMatchesRegularExpression('/^Slow statement: set values took \d+\.\d ms\.$/', $lines[1]);
        self::assertSame(LogLevel::Debug, $spy->entries[0]['level']);
        self::assertSame('TestRepo', $spy->entries[0]['category']);
    }

    public function testFetchAllReturnsAllRows(): void
    {
        $this->seedRows(3);

        $result = $this->runner->fetchAll(
            'SELECT * FROM test_items ORDER BY id ASC',
            [],
            'fetchAll',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $rows = $result->getValue();
        $this->assertCount(3, $rows);
        $this->assertSame(1, $rows[0]['id']);
        $this->assertSame('item-1', $rows[0]['name']);
        $this->assertSame(2, $rows[1]['id']);
        $this->assertSame(3, $rows[2]['id']);
    }

    public function testFetchAllEmptyResultIsSuccess(): void
    {
        $result = $this->runner->fetchAll(
            'SELECT * FROM test_items WHERE id = 999',
            [],
            'fetchAll empty',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->isFailure());
        $this->assertSame([], $result->getValue());
    }

    public function testFetchAllInvalidSqlReturnsDatabaseFailure(): void
    {
        $result = @$this->runner->fetchAll(
            'SELECTZ BAD FROM nonexistent',
            [],
            'fetchAll invalid',
            'Test',
        );

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isDatabaseFailure());
    }

    public function testFetchAllWithBoundParams(): void
    {
        $this->seedRows(3);

        $result = $this->runner->fetchAll(
            'SELECT * FROM test_items WHERE id = :id',
            [':id' => [2, SQLITE3_INTEGER]],
            'fetchAll bound',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $rows = $result->getValue();
        $this->assertCount(1, $rows);
        $this->assertSame('item-2', $rows[0]['name']);
    }

    public function testFetchAllWithStringBoundParam(): void
    {
        $this->seedRows(3);

        $result = $this->runner->fetchAll(
            'SELECT * FROM test_items WHERE name = :name',
            [':name' => ['item-3', SQLITE3_TEXT]],
            'fetchAll string bind',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $rows = $result->getValue();
        $this->assertCount(1, $rows);
        $this->assertSame(3, $rows[0]['id']);
    }

    //
    // fetchOne
    //

    public function testFetchOneReturnsRowWhenMatch(): void
    {
        $this->seedRows(2);

        $result = $this->runner->fetchOne(
            'SELECT * FROM test_items WHERE id = :id',
            [':id' => [1, SQLITE3_INTEGER]],
            'fetchOne match',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $row = $result->getValue();
        $this->assertIsArray($row);
        $this->assertSame(1, $row['id']);
    }

    public function testFetchOneReturnsNullWhenNoMatch(): void
    {
        $result = $this->runner->fetchOne(
            'SELECT * FROM test_items WHERE id = :id',
            [':id' => [999, SQLITE3_INTEGER]],
            'fetchOne no match',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->isFailure());
        $this->assertNull($result->getValue());
    }

    public function testFetchOneInvalidSqlReturnsDatabaseFailure(): void
    {
        $result = @$this->runner->fetchOne(
            'BROKEN SQL SYNTAX',
            [],
            'fetchOne invalid',
            'Test',
        );

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isDatabaseFailure());
    }

    /**
     * SQL the static rule cannot fold to a constant string.
     *
     * These cases hand the runner exactly what `FetchOneMustNotIncludeLimitRule` reports,
     * so writing them as literals would fail the build on the rule instead of exercising
     * the refusal. The declared return type is what hides them, and it is also the shape
     * the runtime check exists for: SQL assembled at runtime, which the rule never sees.
     */
    private static function unfoldableSql(string $sql): string
    {
        return $sql;
    }

    public function testFetchOneRefusesSqlThatCarriesItsOwnLimit(): void
    {
        $this->seedRows(3);

        $result = $this->runner->fetchOne(
            self::unfoldableSql('SELECT * FROM test_items ORDER BY id ASC LIMIT 1'),
            [],
            'fetchOne caller limit',
            'Test',
        );

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isDatabaseFailure());
        $this->assertStringContainsString('fetchOne() owns the LIMIT', $result->getMessage());
    }

    public function testFetchOneRefusalNamesTheContextAndTheSql(): void
    {
        $result = $this->runner->fetchOne(
            self::unfoldableSql('SELECT id FROM test_items LIMIT 5'),
            [],
            'fetchOne caller limit named',
            'Test',
        );

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('fetchOne caller limit named', $result->getMessage());
        $this->assertStringContainsString('SELECT id FROM test_items LIMIT 5', $result->getMessage());
    }

    public function testFetchOneRefusalIsLoggedAtErrorLevel(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                $this->stringContains('fetchOne() owns the LIMIT'),
                'Test',
            );

        $runner = new SqliteStatementRunner($this->db, $logger);

        $refusal = $runner->fetchOne(
            self::unfoldableSql('SELECT id FROM test_items LIMIT 1'),
            [],
            'fetchOne logged',
            'Test',
        );

        $this->assertTrue($refusal->isFailure());
    }

    public function testFetchOneAcceptsALimitInsideASubquery(): void
    {
        $this->seedRows(3);

        $result = $this->runner->fetchOne(
            'SELECT * FROM test_items WHERE id IN (SELECT id FROM test_items ORDER BY id ASC LIMIT 1)',
            [],
            'fetchOne subquery limit',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $row = $result->getValue();
        $this->assertIsArray($row);
        $this->assertSame(1, $row['id']);
    }

    public function testFetchOneAcceptsAColumnWhoseNameEndsInLimit(): void
    {
        $this->db->exec('CREATE TABLE quotas (id INTEGER PRIMARY KEY, rate_limit INTEGER NOT NULL)');
        $this->db->exec('INSERT INTO quotas (rate_limit) VALUES (42)');

        $result = $this->runner->fetchOne(
            'SELECT rate_limit FROM quotas ORDER BY rate_limit',
            [],
            'fetchOne rate limit column',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $row = $result->getValue();
        $this->assertIsArray($row);
        $this->assertSame(42, $row['rate_limit']);
    }

    public function testFetchScalarIntRefusesSqlThatCarriesItsOwnLimit(): void
    {
        $this->seedRows(2);

        $result = $this->runner->fetchScalarInt(
            self::unfoldableSql('SELECT id FROM test_items ORDER BY id ASC LIMIT 1'),
            [],
            'fetchScalarInt caller limit',
            'Test',
        );

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isDatabaseFailure());
    }

    public function testExistsStillAcceptsSqlWithALimitBecauseItWrapsIt(): void
    {
        $this->seedRows(3);

        $result = $this->runner->exists(
            self::unfoldableSql('SELECT id FROM test_items ORDER BY id ASC LIMIT 1'),
            [],
            'exists caller limit',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }

    //
    // fetchUntil
    //

    public function testFetchUntilStopsEarlyWhenCallbackReturnsFalse(): void
    {
        $this->seedRows(5);

        $seen = [];
        $result = $this->runner->fetchUntil(
            'SELECT * FROM test_items ORDER BY id ASC',
            [],
            'fetchUntil early stop',
            function (array $row) use (&$seen): bool {
                $seen[] = $row['id'];
                return $row['id'] < 2; // stop after the second row
            },
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $this->assertSame(2, $result->getValue());
        $this->assertSame([1, 2], $seen);
    }

    public function testFetchUntilReadsAllRowsWhenCallbackAlwaysReturnsTrue(): void
    {
        $this->seedRows(3);

        $seen = [];
        $result = $this->runner->fetchUntil(
            'SELECT * FROM test_items ORDER BY id ASC',
            [],
            'fetchUntil full read',
            function (array $row) use (&$seen): bool {
                $seen[] = $row['id'];
                return true;
            },
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $this->assertSame(3, $result->getValue());
        $this->assertSame([1, 2, 3], $seen);
    }

    public function testFetchUntilEmptyResultIsSuccess(): void
    {
        $result = $this->runner->fetchUntil(
            'SELECT * FROM test_items WHERE id = 999',
            [],
            'fetchUntil empty',
            fn(array $row): bool => true,
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $this->assertSame(0, $result->getValue());
    }

    /**
     * A read that fails on its third row fails, rather than answering with the two before it,
     * which a folder dialog would count as the folder's whole content.
     */
    public function testFetchUntilFailsWhenTheReadFailsPartway(): void
    {
        $this->seedRows(5);

        $seen = [];
        $result = @$this->runner->fetchUntil(
            self::FAILS_ON_THE_THIRD_ROW,
            [],
            'fetchUntil partway',
            function (array $row) use (&$seen): bool {
                $seen[] = $row['id'];
                return true;
            },
            'Test',
        );

        $this->assertSame([1, 2], $seen);
        $this->assertTrue($result->isDatabaseFailure(), $result->getMessage());
        $this->assertStringContainsString('integer overflow', $result->getMessage());
    }

    /** A callback whose own statement failed does not fail a read that finished. */
    public function testFetchUntilSucceedsWhenOnlyTheCallbacksOwnStatementFailed(): void
    {
        $this->seedRows(2);

        $result = $this->runner->fetchUntil(
            'SELECT * FROM test_items ORDER BY id ASC',
            [],
            'fetchUntil callback failure',
            function (array $row): bool {
                @$this->db->query('SELECT broken FROM no_such_table');
                return true;
            },
            'Test',
        );

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertSame(2, $result->getValue());
    }

    public function testFetchUntilInvalidSqlReturnsDatabaseFailure(): void
    {
        $result = @$this->runner->fetchUntil(
            'BROKEN SQL SYNTAX',
            [],
            'fetchUntil invalid',
            fn(array $row): bool => true,
            'Test',
        );

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isDatabaseFailure());
    }

    //
    // execute (write helper)
    //

    public function testExecuteInsertReturnsAffectedRowCount(): void
    {
        $result = $this->runner->execute(
            'INSERT INTO test_items (name, value) VALUES (:name, :value)',
            [':name' => ['new-item', SQLITE3_TEXT], ':value' => [42, SQLITE3_INTEGER]],
            'execute insert',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $this->assertSame(1, $result->getValue());

        // Verify the row was actually inserted.
        $count = $this->db->querySingle('SELECT COUNT(*) FROM test_items');
        $this->assertSame(1, $count);
    }

    public function testExecuteUpdateReturnsAffectedRowCount(): void
    {
        $this->seedRows(2);

        $result = $this->runner->execute(
            'UPDATE test_items SET value = :value WHERE id = :id',
            [':value' => [99, SQLITE3_INTEGER], ':id' => [1, SQLITE3_INTEGER]],
            'execute update',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $this->assertSame(1, $result->getValue());

        $updated = $this->db->querySingle('SELECT value FROM test_items WHERE id = 1');
        $this->assertSame(99, $updated);
    }

    public function testExecuteDeleteReturnsAffectedRowCount(): void
    {
        $this->seedRows(3);

        $result = $this->runner->execute(
            'DELETE FROM test_items WHERE id > :id',
            [':id' => [1, SQLITE3_INTEGER]],
            'execute delete',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $this->assertSame(2, $result->getValue());
    }

    /**
     * A `RETURNING` write counts every row it changed. The engine leaves the statement on its
     * first returned row, so the count is read after the result is finalized.
     */
    public function testExecuteCountsEveryRowOfAReturningWrite(): void
    {
        $this->seedRows(3);
        $this->db->exec("INSERT INTO test_items (name, value) VALUES ('item-4', 90)");

        $result = $this->runner->execute('UPDATE test_items SET value = value + 1 RETURNING value', [], 'returning write', 'Test');

        $this->assertTrue($result->isSuccess());
        $this->assertSame(4, $result->getValue());
        $this->assertSame('11,21,31,91', $this->db->querySingle("SELECT group_concat(value, ',') FROM test_items"));
    }

    /**
     * A write that stays busy because another connection holds the write lock is reported
     * with the lock's code and message, after the stale-snapshot probe has run its own
     * statements on the connection.
     */
    public function testAWriteThatStaysBusyReportsTheLock(): void
    {
        $path = $this->createTemporaryDirectory('runner-busy') . '/busy.db';
        $seed = new SQLite3($path);
        $seed->exec('PRAGMA journal_mode = WAL; CREATE TABLE t (a INTEGER);');
        $seed->close();

        $holder = new SQLite3($path);
        $holder->exec('BEGIN IMMEDIATE');

        $db = new SqliteConnection($path);
        $db->busyTimeout(0);
        $recovery = new CountingRecoverableConnection();
        $logger = new SpyLogger();
        $runner = new SqliteStatementRunner($db, $logger, new SqliteRetryPolicy(1, 1), $recovery, $path);

        $result = $runner->execute('INSERT INTO t (a) VALUES (:a)', [':a' => [1, SQLITE3_INTEGER]], 'busy write');

        $holder->exec('ROLLBACK');
        $holder->close();
        $db->close();

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isDatabaseFailure());
        $this->assertSame(0, $recovery->calls, 'the database was locked by another connection, so nothing was reopened');
        $this->assertSame('executeWrite failed (5): database is locked', $result->getMessage());
        $this->assertStringContainsString('database is locked', (string) $result->getMessage());
    }

    public function testExecuteInvalidSqlReturnsDatabaseFailure(): void
    {
        $result = @$this->runner->execute(
            'BROKEN SQL SYNTAX',
            [],
            'execute invalid',
            'Test',
        );

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isDatabaseFailure());
    }

    //
    // executeReturning
    //

    /** Each row the write changed comes back once, and the table shows the write applied once. */
    public function testExecuteReturningReturnsEveryRowOfTheWrite(): void
    {
        $this->seedRows(3);

        $result = $this->runner->executeReturning(
            'UPDATE test_items SET value = value + 1 WHERE id >= :min RETURNING id, value',
            [':min' => [2, SQLITE3_INTEGER]],
            'returning write',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $this->assertSame([['id' => 2, 'value' => 21], ['id' => 3, 'value' => 31]], $result->getValue());
        $this->assertSame('10,21,31', $this->db->querySingle("SELECT group_concat(value, ',') FROM test_items ORDER BY id"));
    }

    /** A trigger logs every row the statement writes, so a second run would log twice. */
    public function testExecuteReturningRunsTheStatementOnce(): void
    {
        $this->db->exec('CREATE TABLE write_log (item_id INTEGER NOT NULL)');
        $this->db->exec('CREATE TRIGGER log_insert AFTER INSERT ON test_items BEGIN INSERT INTO write_log (item_id) VALUES (NEW.id); END');

        $first = $this->runner->executeReturning(
            'INSERT INTO test_items (name, value) VALUES (:name, 5) RETURNING id',
            [':name' => ['once', SQLITE3_TEXT]],
            'returning insert',
        );
        $second = $this->runner->executeReturning(
            'INSERT INTO test_items (name, value) VALUES (:name, 5) RETURNING id',
            [':name' => ['twice', SQLITE3_TEXT]],
            'returning insert',
        );

        $this->assertTrue($first->isSuccess());
        $this->assertTrue($second->isSuccess());
        $this->assertSame([['id' => 1]], $first->getValue());
        $this->assertSame([['id' => 2]], $second->getValue());
        $this->assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM test_items'));
        $this->assertSame('1,2', $this->db->querySingle("SELECT group_concat(item_id, ',') FROM write_log"));
    }

    public function testExecuteReturningAWriteThatMatchesNothingReturnsNoRows(): void
    {
        $this->seedRows(1);

        $result = $this->runner->executeReturning('DELETE FROM test_items WHERE id = 99 RETURNING id', [], 'returning delete');

        $this->assertTrue($result->isSuccess());
        $this->assertSame([], $result->getValue());
    }

    public function testExecuteReturningInvalidSqlReturnsDatabaseFailure(): void
    {
        $result = $this->runner->executeReturning('BROKEN SQL SYNTAX RETURNING id', [], 'returning invalid', 'Test');

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isDatabaseFailure());
    }

    /** It takes the write path, so a held write lock is reported as `execute()` reports it. */
    public function testExecuteReturningAWriteThatStaysBusyReportsTheLock(): void
    {
        $path = $this->createTemporaryDirectory('runner-busy-returning') . '/busy.db';
        $seed = new SQLite3($path);
        $seed->exec('PRAGMA journal_mode = WAL; CREATE TABLE t (a INTEGER);');
        $seed->close();

        $holder = new SQLite3($path);
        $holder->exec('BEGIN IMMEDIATE');

        $db = new SqliteConnection($path);
        $db->busyTimeout(0);
        $recovery = new CountingRecoverableConnection();
        $runner = new SqliteStatementRunner($db, new SpyLogger(), new SqliteRetryPolicy(1, 1), $recovery, $path);

        $result = $runner->executeReturning('INSERT INTO t (a) VALUES (:a) RETURNING a', [':a' => [1, SQLITE3_INTEGER]], 'busy write');

        $holder->exec('ROLLBACK');
        $holder->close();
        $db->close();

        $this->assertTrue($result->isDatabaseFailure());
        $this->assertSame(0, $recovery->calls);
        $this->assertSame('executeWrite failed (5): database is locked', $result->getMessage());
    }

    //
    // fetchScalarInt
    //

    public function testFetchScalarIntReturnsCount(): void
    {
        $this->seedRows(3);

        $result = $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM test_items',
            [],
            'scalar count',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $this->assertSame(3, $result->getValue());
    }

    public function testFetchScalarIntReturnsZeroWhenEmpty(): void
    {
        $result = $this->runner->fetchScalarInt(
            'SELECT value FROM test_items WHERE id = :id',
            [':id' => [999, SQLITE3_INTEGER]],
            'scalar empty',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $this->assertSame(0, $result->getValue());
    }

    public function testFetchScalarIntWithBoundParams(): void
    {
        $this->seedRows(3);

        $result = $this->runner->fetchScalarInt(
            'SELECT value FROM test_items WHERE id = :id',
            [':id' => [2, SQLITE3_INTEGER]],
            'scalar bound',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $this->assertSame(20, $result->getValue());
    }

    //
    // fetchColumnList
    //

    public function testFetchColumnListReturnsIdList(): void
    {
        $this->seedRows(3);

        $result = $this->runner->fetchColumnList(
            'SELECT id FROM test_items ORDER BY id',
            [],
            'column list',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $this->assertSame([1, 2, 3], $result->getValue());
    }

    /** A column read that fails on its third row fails rather than answering with two ids. */
    public function testFetchColumnListFailsWhenTheReadFailsPartway(): void
    {
        $this->seedRows(5);

        $result = @$this->runner->fetchColumnList(self::FAILS_ON_THE_THIRD_ROW, [], 'column list partway', 'Test');

        $this->assertTrue($result->isDatabaseFailure(), $result->getMessage());
        $this->assertStringContainsString('integer overflow', $result->getMessage());
    }

    public function testFetchColumnListEmptyReturnsEmptyArray(): void
    {
        $result = $this->runner->fetchColumnList(
            'SELECT id FROM test_items WHERE id > 999',
            [],
            'column list empty',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $this->assertSame([], $result->getValue());
    }

    //
    // exists
    //

    public function testExistsReturnsTrueWhenMatch(): void
    {
        $this->seedRows(2);

        $result = $this->runner->exists(
            'SELECT * FROM test_items WHERE id = :id',
            [':id' => [1, SQLITE3_INTEGER]],
            'exists true',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getValue());
    }

    public function testExistsReturnsFalseWhenNoMatch(): void
    {
        $result = $this->runner->exists(
            'SELECT * FROM test_items WHERE id = :id',
            [':id' => [999, SQLITE3_INTEGER]],
            'exists false',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->getValue());
    }

    public function testExistsInvalidSqlReturnsDatabaseFailure(): void
    {
        $result = @$this->runner->exists(
            'BROKEN SQL SYNTAX',
            [],
            'exists invalid',
            'Test',
        );

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isDatabaseFailure());
    }

    //
    // Edge cases
    //

    public function testFetchAllWithEmptyBindingsAndComplexQuery(): void
    {
        $this->seedRows(5);

        $result = $this->runner->fetchAll(
            'SELECT * FROM test_items WHERE value >= :min ORDER BY value DESC',
            [':min' => [30, SQLITE3_INTEGER]],
            'complex',
            'Test',
        );

        $this->assertTrue($result->isSuccess());
        $rows = $result->getValue();
        $this->assertCount(3, $rows); // values 50, 40, 30
        $this->assertSame(50, $rows[0]['value']);
        $this->assertSame(40, $rows[1]['value']);
        $this->assertSame(30, $rows[2]['value']);
    }

    //
    // Statement cache (same SQL reused across calls)
    //

    /**
     * The same SQL executed repeatedly with different bindings must return each
     * call's own rows. A cached statement is rewound and re-bound per call.
     * Kills: reusing a cached statement without reset()/clearBindings(), which
     * would replay the first call's result or bindings.
     */
    public function testRepeatedSqlWithDifferentBindingsReturnsFreshRowsEachCall(): void
    {
        $this->seedRows(3);
        $sql = 'SELECT name FROM test_items WHERE id = :id';

        foreach ([1 => 'item-1', 3 => 'item-3', 2 => 'item-2'] as $id => $expected) {
            $result = $this->runner->fetchOne($sql, [':id' => [$id, SQLITE3_INTEGER]], 'cache rebind', 'Test');
            $this->assertTrue($result->isSuccess());
            $row = $result->getValue();
            $this->assertIsArray($row);
            $this->assertSame($expected, $row['name']);
        }
    }

    public function testRepeatedWritesThroughTheCacheEachTakeEffect(): void
    {
        $sql = 'INSERT INTO test_items (name, value) VALUES (:name, :value)';
        for ($i = 1; $i <= 3; $i++) {
            $result = $this->runner->execute(
                $sql,
                [':name' => ['cached-' . $i, SQLITE3_TEXT], ':value' => [$i, SQLITE3_INTEGER]],
                'cache write',
                'Test',
            );
            $this->assertTrue($result->isSuccess());
            $this->assertSame(1, $result->getValue());
        }

        $countResult = $this->runner->fetchScalarInt(
            "SELECT COUNT(*) FROM test_items WHERE name LIKE 'cached-%'",
            [],
            'cache write count',
            'Test',
        );
        $this->assertTrue($countResult->isSuccess());
        $this->assertSame(3, $countResult->getValue());
    }

    /**
     * Interleaving two distinct statements keeps them independent, and a fetchAll
     * re-run after an intervening write sees the new row (a cached statement is
     * re-executed, never a replayed snapshot).
     */
    public function testInterleavedCachedStatementsStayIndependentAndLive(): void
    {
        $this->seedRows(2);
        $all = 'SELECT id FROM test_items ORDER BY id ASC';

        $first = $this->runner->fetchAll($all, [], 'interleave 1', 'Test');
        $this->assertTrue($first->isSuccess());
        $this->assertCount(2, $first->getValue());

        $insertResult = $this->runner->execute(
            'INSERT INTO test_items (name, value) VALUES (:name, 0)',
            [':name' => ['late', SQLITE3_TEXT]],
            'interleave insert',
            'Test',
        );
        $this->assertTrue($insertResult->isSuccess());

        $second = $this->runner->fetchAll($all, [], 'interleave 2', 'Test');
        $this->assertTrue($second->isSuccess());
        $this->assertCount(3, $second->getValue(), 'a cached SELECT re-executes against live data');
    }

    /** Overflowing the cache cap must evict silently and keep every query working. */
    public function testQueriesBeyondTheCacheCapStillWork(): void
    {
        $this->seedRows(1);

        // Distinct SQL texts well past the cap (128): eviction must be invisible.
        for ($i = 0; $i < 140; $i++) {
            $result = $this->runner->fetchScalarInt(
                'SELECT value + ' . $i . ' FROM test_items WHERE id = :id',
                [':id' => [1, SQLITE3_INTEGER]],
                'cache cap',
                'Test',
            );
            $this->assertTrue($result->isSuccess());
            $this->assertSame(10 + $i, $result->getValue());
        }

        // The very first (long-evicted) SQL text still works when it comes back.
        $result = $this->runner->fetchScalarInt(
            'SELECT value + 0 FROM test_items WHERE id = :id',
            [':id' => [1, SQLITE3_INTEGER]],
            'cache cap revisit',
            'Test',
        );
        $this->assertTrue($result->isSuccess());
        $this->assertSame(10, $result->getValue());
    }

    //
    // Helpers
    //

    /** A released write lock lets the retry persist the original bound value once. */
    public function testBusyRetrySucceedsAfterTheLockIsReleased(): void
    {
        $path = $this->createTemporaryDirectory('runner-retry') . '/retry.db';
        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE t (value TEXT)');
        $db->busyTimeout(0);
        $holder = new SqliteConnection($path);
        $holder->exec('BEGIN IMMEDIATE');
        $retries = [];
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('debug')->willReturnCallback(
            static function (string|array $message, ?string $category) use ($holder, &$retries): void {
                $retries[] = [$message, $category];
                $holder->exec('ROLLBACK');
            },
        );
        $runner = new SqliteStatementRunner($db, $logger, new SqliteRetryPolicy(2, 1000));
        try {
            $result = $runner->execute('INSERT INTO t VALUES (:value)', [':value' => ['café title', SQLITE3_TEXT]], 'insert title', 'Titles');
            self::assertSame([
                true, 1, 'café title', 1,
                [['insert title busy/locked (attempt 1/2). Retrying in 1ms. Error: (5) database is locked', 'Titles']],
            ], [
                $result->isSuccess(), $result->isSuccess() ? $result->getValue() : null,
                $db->querySingle('SELECT value FROM t'), $db->querySingle('SELECT COUNT(*) FROM t'), $retries,
            ]);
        } finally {
            $holder->close();
            $db->close();
        }
    }

    /** A prepare failure stays uncached so the same query works after its table exists. */
    public function testFalsePrepareReportsItsSqlAndCanBeRetried(): void
    {
        $logger = new SpyLogger();
        $runner = new SqliteStatementRunner($this->db, $logger);
        $sql = 'SELECT value FROM late_table';
        $failed = $runner->fetchAll($sql, [], 'late read', 'LateTable');
        $this->db->exec('CREATE TABLE late_table (value INTEGER); INSERT INTO late_table VALUES (17)');
        $retried = $runner->fetchAll($sql, [], 'late read', 'LateTable');
        self::assertSame([
            true, 'prepare failed (1): no such table: late_table', 'LateTable',
            [['level' => \App\Core\Models\LogLevel::Error,
                'message' => 'late read: prepare failed (1): no such table: late_table | SQL: SELECT value FROM late_table',
                'category' => 'LateTable', 'origin' => null, 'subtype' => null]],
            true, [['value' => 17]],
        ], [
            $failed->isDatabaseFailure(), $failed->getMessage(), $failed->getCategory(), $logger->entries,
            $retried->isSuccess(), $retried->isSuccess() ? $retried->getValue() : null,
        ]);
    }

    /** A permanent refusal preserves the caller's transaction until the caller rolls back. */
    public function testWriteRefusedMidTransactionDoesNotCommitEarlierWork(): void
    {
        $path = $this->createTemporaryDirectory('runner-readonly') . '/transaction.db';
        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE t (value TEXT)');
        $db->exec("BEGIN; INSERT INTO t VALUES ('pending'); PRAGMA query_only = ON");
        $logger = new SpyLogger();
        $runner = new SqliteStatementRunner($db, $logger, new SqliteRetryPolicy(2, 1000));
        try {
            $result = $runner->execute('INSERT INTO t VALUES (:value)', [':value' => ['refused', SQLITE3_TEXT]], 'second write', 'Transaction');
            self::assertSame([
                true, 'Transaction',
                'Database is read-only. Check permissions on ' . realpath($path) . ' and its -wal/-shm files.',
                ['value' => 'pending'], [],
            ], [
                $result->isDatabaseReadOnlyFailure(), $result->getCategory(), $result->getMessage(),
                $db->querySingle('SELECT value FROM t', true), $logger->messagesAt(\App\Core\Models\LogLevel::Debug),
            ]);
            $db->exec('ROLLBACK');
            $db->exec('PRAGMA query_only = OFF');
            self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM t'));
        } finally {
            $db->exec('PRAGMA query_only = OFF');
            $db->close();
        }
    }

    /** Cached reads retry the same query after an exclusive lock is released. */
    #[\PHPUnit\Framework\Attributes\DataProvider('cachedReadMethods')]
    public function testBusyReadRetriesAfterTheLockIsReleased(string $method, mixed $expected): void
    {
        $path = $this->createTemporaryDirectory('runner-read-retry') . '/retry.db';
        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE t (value INTEGER); INSERT INTO t VALUES (17)');
        $db->busyTimeout(0);
        $holder = new SqliteConnection($path);
        $retries = [];
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('debug')->willReturnCallback(
            static function (string|array $message, ?string $category) use ($holder, &$retries): void {
                $retries[] = [$message, $category];
                $holder->exec('ROLLBACK');
            },
        );
        $runner = new SqliteStatementRunner($db, $logger);
        $read = static fn(): Result => match ($method) {
            'fetchAll' => $runner->fetchAll('SELECT value FROM t', [], 'cached read', 'Read'),
            'fetchOne' => $runner->fetchOne('SELECT value FROM t', [], 'cached read', 'Read'),
            default => $runner->fetchColumnList('SELECT value FROM t', [], 'cached read', 'Read'),
        };
        $primed = $read();
        if ($primed->isFailure()) {
            self::fail($primed->getMessage());
        }
        $holder->exec('BEGIN EXCLUSIVE');
        try {
            $result = $read();
            self::assertSame([
                true, $expected,
                [['cached read read busy/locked (attempt 1/3). Retrying in 50ms. Error: (5) database is locked', 'Read']],
            ], [
                $result->isSuccess(), $result->isSuccess() ? $result->getValue() : null, $retries,
            ]);
        } finally {
            $holder->close();
            $db->close();
        }
    }

    /** @return array<string, array{string, mixed}> */
    public static function cachedReadMethods(): array
    {
        return [
            'all rows' => ['fetchAll', [['value' => 17]]],
            'one row' => ['fetchOne', ['value' => 17]],
            'integer column' => ['fetchColumnList', [17]],
        ];
    }

    private function seedRows(int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            $this->db->exec(sprintf(
                "INSERT INTO test_items (name, value) VALUES ('item-%d', %d)",
                $i,
                $i * 10,
            ));
        }
    }
}

/** A recovery that counts its calls and declines each one. */
final class CountingRecoverableConnection implements RecoverableConnection
{
    public int $calls = 0;

    public function recoverWedgedConnection(string $reason): bool
    {
        $this->calls++;

        return false;
    }
}
