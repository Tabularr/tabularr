<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins cursor release, closed-handle errors, and scalar bindings on temporary database files. */
final class SqliteConnectionMutationTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection($this->createTemporaryDirectory('connection-mutation') . '/test.db');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testUntypedBooleansBindAsIntegers(): void
    {
        $statement = $this->db->prepare('SELECT typeof(:yes), :yes, typeof(:no), :no');
        self::assertNotFalse($statement);
        self::assertTrue($statement->bindValue(':yes', true));
        self::assertTrue($statement->bindValue(':no', false));
        $result = $statement->execute();
        self::assertNotFalse($result);
        self::assertSame(['integer', 1, 'integer', 0], $result->fetchArray(SQLITE3_NUM));
        $result->finalize();
        $statement->close();
    }

    public function testFloatBindingsRetainPrecisionWhenTheIniSettingShortensExportedText(): void
    {
        $previous = ini_get('serialize_precision');
        ini_set('serialize_precision', '3');
        try {
            $statement = $this->db->prepare('SELECT CAST(:value AS REAL)');
            self::assertNotFalse($statement);
            self::assertTrue($statement->bindValue(':value', 1.234567891234567, SQLITE3_FLOAT));
            $result = $statement->execute();
            self::assertNotFalse($result);
            self::assertSame([1.234567891234567], $result->fetchArray(SQLITE3_NUM));
            $result->finalize();
            $statement->close();
        } finally {
            ini_set('serialize_precision', $previous === false ? '-1' : $previous);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function closedConnectionCalls(): iterable
    {
        yield 'last error code' => ['lastErrorCode'];
        yield 'exception mode' => ['enableExceptions'];
    }

    #[DataProvider('closedConnectionCalls')]
    public function testClosedConnectionsRefuseMetadataCalls(string $method): void
    {
        $this->db->close();
        $this->expectException(\Error::class);
        $this->db->{$method}();
    }

    /** @return iterable<string, array{string}> */
    public static function closedStatementCalls(): iterable
    {
        yield 'clear bindings' => ['clear'];
        yield 'reset cursor' => ['reset'];
    }

    #[DataProvider('closedStatementCalls')]
    public function testClosedStatementsRefuseCursorCalls(string $method): void
    {
        $statement = $this->db->prepare('SELECT 1');
        self::assertNotFalse($statement);
        $statement->close();
        $this->expectException(\Error::class);
        $statement->{$method}();
    }

    public function testFinalizedResultsRefuseFetchAll(): void
    {
        $result = $this->db->query('SELECT 1');
        self::assertNotFalse($result);
        $result->finalize();
        $this->expectException(\Error::class);
        $result->fetchAll(SQLITE3_ASSOC);
    }

    public function testResetReleasesTheReadSnapshotBeforeAnotherWriterCommits(): void
    {
        self::assertTrue($this->db->exec('PRAGMA journal_mode = WAL'));
        self::assertTrue($this->db->exec('CREATE TABLE marker (id INTEGER PRIMARY KEY)'));
        self::assertTrue($this->db->exec('INSERT INTO marker VALUES (1), (2), (3)'));
        $statement = $this->db->prepare('SELECT id FROM marker');
        self::assertNotFalse($statement);
        $result = $statement->execute();
        self::assertNotFalse($result);
        self::assertSame([1], $result->fetchArray(SQLITE3_NUM));
        self::assertTrue($statement->reset());
        $path = $this->db->querySingle('SELECT file FROM pragma_database_list WHERE name = \'main\'');
        self::assertIsString($path);
        $writer = new SqliteConnection($path);
        try {
            self::assertTrue($writer->exec('INSERT INTO marker VALUES (4)'));
            self::assertTrue($this->db->exec('INSERT INTO marker VALUES (5)'));
            self::assertSame(5, $this->db->querySingle('SELECT COUNT(*) FROM marker'));
        } finally {
            $result->finalize();
            $statement->close();
            $writer->close();
        }
    }

    public function testFunctionsUseTheDefaultVariableArgumentCount(): void
    {
        self::assertTrue($this->db->createFunction(
            'argument_count',
            static fn(mixed ...$values): int => count($values),
        ));
        self::assertSame(0, $this->db->querySingle('SELECT argument_count()'));
        self::assertSame(3, $this->db->querySingle('SELECT argument_count(1, 2, 3)'));
    }

    public function testFunctionsReceiveExplicitArityAndFlags(): void
    {
        self::assertTrue($this->db->createFunction('twice', static fn(int $value): int => $value * 2, 1, SQLITE3_DETERMINISTIC));
        self::assertSame(6, $this->db->querySingle('SELECT twice(3)'));
        self::assertFalse($this->db->querySingle('SELECT twice()'));
        self::assertSame(SQLITE3_DETERMINISTIC, $this->db->querySingle("SELECT flags FROM pragma_function_list WHERE name = 'twice'"));
    }
}
