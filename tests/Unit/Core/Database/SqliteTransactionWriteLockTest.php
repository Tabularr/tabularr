<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins rollback and error handling for transactions that acquire one schema's write lock. */
final class SqliteTransactionWriteLockTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private SqliteTransactionRunner $runner;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($this->db->exec('CREATE TABLE runtime.entries (id INTEGER PRIMARY KEY)'));
        $this->runner = new SqliteTransactionRunner($this->db, self::createStub(LoggerInterface::class), new SqliteRetryPolicy(1, 1));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** A refused lock statement never enters the callback and preserves its SQLite error. */
    #[DataProvider('exceptionModes')]
    public function testRefusedWriteLockRollsBackBeforeCallback(bool $exceptions): void
    {
        $this->db->enableExceptions($exceptions);
        $called = false;
        $result = $this->runner->runImmediateOn('runtime', 'missing', static function () use (&$called): bool {
            $called = true;
            return true;
        }, 'refused lock');

        self::assertFalse($result);
        self::assertFalse($called);
        self::assertStringContainsString('no such table', $this->db->lastErrorMsg());
        self::assertTrue($this->db->exec('BEGIN IMMEDIATE'));
        self::assertTrue($this->db->exec('ROLLBACK'));
    }

    /** A callback's failure discards every write after successful lock acquisition. */
    public function testCallbackFailureRollsBack(): void
    {
        $result = $this->runner->runImmediateOn('runtime', 'entries', function (): bool {
            self::assertTrue($this->db->exec('INSERT INTO runtime.entries VALUES (1)'));
            return false;
        }, 'callback abort');

        self::assertFalse($result);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM runtime.entries'));
    }

    /** A successful callback commits and returns its payload after acquiring the requested lock. */
    public function testSuccessfulCallbackCommits(): void
    {
        $result = $this->runner->runImmediateOn('runtime', 'entries', function (): int {
            self::assertTrue($this->db->exec('INSERT INTO runtime.entries VALUES (1), (2)'));
            return 2;
        }, 'callback commit');

        self::assertSame(2, $result);
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM runtime.entries'));
    }

    /** The runtime writer lock precedes a callback read while the main schema remains writable. */
    public function testRuntimeLockPrecedesCallbackRead(): void
    {
        $directory = $this->createTemporaryDirectory('write-lock');
        $subject = new SqliteConnection($directory . '/main.db');
        self::assertTrue($subject->exec('PRAGMA journal_mode=WAL'));
        self::assertTrue($subject->exec('CREATE TABLE settings (value INTEGER)'));
        $attach = $subject->prepare('ATTACH DATABASE :path AS runtime');
        self::assertNotFalse($attach);
        $attach->bindValue(':path', $directory . '/runtime.db', SQLITE3_TEXT);
        $attached = $attach->execute();
        self::assertNotFalse($attached);
        $attached->finalize();
        $attach->close();
        self::assertTrue($subject->exec('PRAGMA runtime.journal_mode=WAL'));
        self::assertTrue($subject->exec('CREATE TABLE runtime.entries (id INTEGER PRIMARY KEY)'));
        $runtimeWriter = new SqliteConnection($directory . '/runtime.db');
        $mainWriter = new SqliteConnection($directory . '/main.db');
        $runtimeWriter->busyTimeout(0);
        $mainWriter->busyTimeout(0);
        $runner = new SqliteTransactionRunner($subject, self::createStub(LoggerInterface::class), new SqliteRetryPolicy(1, 1));

        try {
            $result = $runner->runImmediateOn('runtime', 'entries', static function () use ($subject, $runtimeWriter, $mainWriter): bool {
                self::assertSame(0, $subject->querySingle('SELECT COUNT(*) FROM runtime.entries'));
                self::assertFalse($runtimeWriter->exec('INSERT INTO entries VALUES (1)'));
                self::assertSame(5, $runtimeWriter->lastErrorCode());
                self::assertTrue($mainWriter->exec('INSERT INTO settings VALUES (1)'));
                return $subject->exec('INSERT INTO runtime.entries VALUES (2)');
            }, 'read after lock');

            self::assertTrue($result);
            self::assertSame(2, $runtimeWriter->querySingle('SELECT id FROM entries'));
        } finally {
            $runtimeWriter->close();
            $mainWriter->close();
            $subject->close();
        }
    }

    /** @return array<string, array{bool}> */
    public static function exceptionModes(): array
    {
        return ['return false' => [false], 'throw' => [true]];
    }
}
