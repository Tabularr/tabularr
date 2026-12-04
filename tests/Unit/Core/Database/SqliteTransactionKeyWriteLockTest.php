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

/** Pins schema-only locking and rollback for tables without a rowid. */
final class SqliteTransactionKeyWriteLockTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The key lock precedes every callback read and leaves the main schema writable. */
    #[DataProvider('exceptionModes')]
    public function testBusyKeyLockRetriesBeforeCallbackAndCommitsEveryRow(bool $exceptions): void
    {
        $directory = $this->createTemporaryDirectory('key-write-lock');
        $db = new SqliteConnection($directory . '/main.db');
        self::assertTrue($db->exec('PRAGMA journal_mode=WAL'));
        self::assertTrue($db->exec('CREATE TABLE settings (value INTEGER)'));
        $attach = $db->prepare('ATTACH DATABASE :path AS runtime');
        self::assertNotFalse($attach);
        $attach->bindValue(':path', $directory . '/runtime.db', SQLITE3_TEXT);
        $attached = $attach->execute();
        self::assertNotFalse($attached);
        $attached->finalize();
        $attach->close();
        self::assertTrue($db->exec('PRAGMA runtime.journal_mode=WAL'));
        self::assertTrue($db->exec('CREATE TABLE runtime.entries (entry_key TEXT PRIMARY KEY) WITHOUT ROWID'));
        $blocker = new SqliteConnection($directory . '/runtime.db');
        $main = new SqliteConnection($directory . '/main.db');
        $blocker->busyTimeout(0);
        $main->busyTimeout(0);
        self::assertTrue($blocker->exec('BEGIN IMMEDIATE'));
        $db->busyTimeout(0);
        $db->enableExceptions($exceptions);
        $callbacks = 0;
        $retries = 0;
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('debug')->willReturnCallback(static function (string $message) use ($blocker, &$callbacks, &$retries): void {
            if (!str_contains($message, 'busy/locked')) {
                return;
            }
            $retries++;
            self::assertSame(0, $callbacks);
            self::assertSame(0, $blocker->querySingle('SELECT COUNT(*) FROM entries'));
            self::assertTrue($blocker->exec('COMMIT'));
        });
        $runner = new SqliteTransactionRunner($db, $logger, new SqliteRetryPolicy(2, 1));

        try {
            $result = $runner->runImmediateOnKey('runtime', 'entries', 'entry_key', static function () use ($db, $blocker, $main, &$callbacks): int {
                $callbacks++;
                self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM runtime.entries'));
                self::assertFalse($blocker->exec("INSERT INTO entries VALUES ('blocked')"));
                self::assertSame(5, $blocker->lastErrorCode());
                self::assertTrue($main->exec('INSERT INTO settings VALUES (1)'));
                self::assertTrue($db->exec("INSERT INTO runtime.entries VALUES ('one'), ('two'), ('three')"));
                return 3;
            }, 'key lock');
            self::assertSame(3, $result);
            self::assertSame(1, $retries);
            self::assertSame(1, $callbacks);
            self::assertSame(3, $blocker->querySingle('SELECT COUNT(*) FROM entries'));
        } finally {
            $main->close();
            $blocker->close();
            $db->close();
        }
    }

    /** A bad key never enters the callback and leaves the connection outside a transaction. */
    #[DataProvider('exceptionModes')]
    public function testRefusedKeyLockPreservesErrorAndRollsBack(bool $exceptions): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec('CREATE TABLE entries (entry_key TEXT PRIMARY KEY) WITHOUT ROWID'));
        $db->enableExceptions($exceptions);
        $runner = new SqliteTransactionRunner($db, self::createStub(LoggerInterface::class), new SqliteRetryPolicy(1, 1));
        $called = false;
        try {
            $result = $runner->runImmediateOnKey('main', 'entries', 'missing', static function () use (&$called): bool {
                $called = true;
                return true;
            });
            self::assertFalse($result);
            self::assertFalse($called);
            self::assertStringContainsString('no such column', $db->lastErrorMsg());
            self::assertTrue($db->exec('BEGIN IMMEDIATE'));
            self::assertTrue($db->exec('ROLLBACK'));
        } finally {
            $db->close();
        }
    }

    /** A failed callback discards its partial writes after the key lock succeeds. */
    public function testCallbackFailureRollsBackEveryWrite(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec('CREATE TABLE entries (entry_key TEXT PRIMARY KEY) WITHOUT ROWID'));
        $runner = new SqliteTransactionRunner($db, self::createStub(LoggerInterface::class));
        try {
            self::assertFalse($runner->runImmediateOnKey('main', 'entries', 'entry_key', static function () use ($db): bool {
                self::assertTrue($db->exec("INSERT INTO entries VALUES ('one'), ('two')"));
                return false;
            }));
            self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM entries'));
        } finally {
            $db->close();
        }
    }

    /** @return array<string, array{bool}> */
    public static function exceptionModes(): array
    {
        return ['return false' => [false], 'throw' => [true]];
    }
}
