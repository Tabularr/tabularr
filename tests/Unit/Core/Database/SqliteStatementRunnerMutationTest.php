<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Config\SettingsRegistry;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatement;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\PerfTrace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Verifies bounded statement reuse, scalar conversion, and streamed bindings on temporary database files. */
final class SqliteStatementRunnerMutationTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use AssertsResults;

    private MutationRecordingConnection $db;
    private SqliteStatementRunner $runner;

    protected function setUp(): void
    {
        $this->db = new MutationRecordingConnection($this->createTemporaryDirectory('runner-mutation') . '/test.db');
        $this->runner = new SqliteStatementRunner($this->db, self::createStub(LoggerInterface::class));
        self::assertTrue($this->db->exec('CREATE TABLE marker (value TEXT UNIQUE)'));
    }

    protected function tearDown(): void
    {
        PerfTrace::end();
        $this->db->close();
    }

    /** @return iterable<string, array{string, int}> */
    public static function scalarValues(): iterable
    {
        yield 'integer' => ['12', 12];
        yield 'numeric text' => ["'12.9'", 12];
        yield 'float' => ['12.9', 12];
        yield 'nonnumeric text' => ["'word'", 0];
        yield 'null' => ['NULL', 0];
    }

    #[DataProvider('scalarValues')]
    public function testScalarAndColumnReadsConvertValuesToIntegers(string $expression, int $expected): void
    {
        self::assertSame($expected, self::assertSucceeded($this->runner->fetchScalarInt(
            'SELECT ' . $expression . ' AS value',
            [],
            'scalar conversion',
        )));
        self::assertSame([$expected], self::assertSucceeded($this->runner->fetchColumnList(
            'SELECT ' . $expression . ' AS value',
            [],
            'column conversion',
        )));
    }

    public function testStreamingBindsValuesAndStopsAtTheRequestedRow(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO marker VALUES ('a'), ('b'), ('c')"));
        $rows = [];
        $result = $this->runner->fetchUntil(
            'SELECT value FROM marker WHERE value >= :minimum ORDER BY value',
            [':minimum' => ['b', SQLITE3_TEXT]],
            'bound stream',
            static function (array $row) use (&$rows): bool {
                $rows[] = $row['value'];
                return false;
            },
        );
        self::assertSame(1, self::assertSucceeded($result));
        self::assertSame(['b'], $rows);
    }

    /** @return iterable<string, array{bool}> */
    public static function writeOutcomes(): iterable
    {
        yield 'successful write' => [true];
        yield 'refused write' => [false];
    }

    #[DataProvider('writeOutcomes')]
    public function testPreparedWritesCloseTheirStatementsOnBothOutcomes(bool $success): void
    {
        if (!$success) {
            self::assertTrue($this->db->exec("INSERT INTO marker VALUES ('same')"));
        }
        $statement = $this->db->prepare("INSERT INTO marker VALUES ('same')");
        self::assertNotFalse($statement);
        $result = $this->runner->executePreparedWrite($statement, 'prepared write');
        self::assertSame($success, $result->isSuccess());
        $this->expectException(\Error::class);
        $statement->execute();
    }

    public function testTheCacheReusesAStatementAndClosesTheOldestAtItsCapacity(): void
    {
        self::assertSame(0, self::assertSucceeded($this->runner->fetchScalarInt('SELECT 0 AS value', [], 'first')));
        $oldest = $this->db->prepared[0];
        self::assertSame(0, self::assertSucceeded($this->runner->fetchScalarInt('SELECT 0 AS value', [], 'repeat')));
        self::assertCount(1, $this->db->prepared);
        for ($value = 1; $value <= SettingsRegistry::SQLITE_STATEMENT_CACHE_MAX; $value++) {
            self::assertSame($value, self::assertSucceeded($this->runner->fetchScalarInt(
                'SELECT ' . $value . ' AS value',
                [],
                'cache capacity',
            )));
        }
        self::assertCount(SettingsRegistry::SQLITE_STATEMENT_CACHE_MAX + 1, $this->db->prepared);
        $this->expectException(\Error::class);
        $oldest->execute();
    }

    /**
     * A statement of more values than the cache keeps is prepared each time it runs and not kept,
     * so the values it bound go with it, and one of as many values as the cache keeps is kept.
     */
    public function testAStatementOfManyValuesIsNotKept(): void
    {
        $kept = SettingsRegistry::SQLITE_STATEMENT_CACHE_MAX_BINDINGS;
        foreach ([$kept, $kept + 1] as $count) {
            $bindings = [];
            $placeholders = [];
            for ($index = 0; $index < $count; $index++) {
                $placeholders[] = ':v' . $index;
                $bindings[':v' . $index] = [$index, SQLITE3_INTEGER];
            }
            $sql = 'SELECT count(*) AS value FROM (SELECT ' . implode(' UNION ALL SELECT ', $placeholders) . ')';
            $before = count($this->db->prepared);
            self::assertSame($count, self::assertSucceeded($this->runner->fetchScalarInt($sql, $bindings, 'values')));
            self::assertSame($count, self::assertSucceeded($this->runner->fetchScalarInt($sql, $bindings, 'values again')));
            self::assertCount($before + ($count > $kept ? 2 : 1), $this->db->prepared, $count . ' values');
        }
    }

    public function testReadAndWriteHelpersRecordTheirCompletedOperations(): void
    {
        PerfTrace::begin();
        self::assertSucceeded($this->runner->fetchAll('SELECT 1 AS value', [], 'all'));
        self::assertSucceeded($this->runner->fetchOne('SELECT 1 AS value', [], 'one'));
        self::assertSucceeded($this->runner->fetchColumnList('SELECT 1 AS value', [], 'column'));
        self::assertSucceeded($this->runner->fetchUntil('SELECT 1 AS value', [], 'stream', static fn(array $row): bool => true));
        self::assertSucceeded($this->runner->execute("INSERT INTO marker VALUES ('plain')", [], 'write'));
        self::assertSucceeded($this->runner->executeReturning("INSERT INTO marker VALUES ('returned') RETURNING value", [], 'returning'));
        $report = implode("\n", PerfTrace::reportLines(1.0));
        self::assertMatchesRegularExpression('/db_read\s+\S+\s+4 call/', $report);
        self::assertMatchesRegularExpression('/db_write\s+\S+\s+2 call/', $report);
    }
}

/** Retains prepared handles so cache eviction has an observable closed-handle result. */
final class MutationRecordingConnection extends SqliteConnection
{
    /** @var list<SqliteStatement> */
    public array $prepared = [];

    public function prepare(string $query): SqliteStatement|false
    {
        $statement = parent::prepare($query);
        if ($statement !== false) {
            $this->prepared[] = $statement;
        }
        return $statement;
    }
}
