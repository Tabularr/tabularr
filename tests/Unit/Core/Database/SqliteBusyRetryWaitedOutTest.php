<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqliteBusyRetry;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A busy read or write whose try already waited the connection's whole busy timeout is not tried
 * again, because a lock that outlasted one busy timeout makes each further try wait it again.
 *
 * Production's busy timeout is 30 seconds, so a read under the read policy waited about 90 seconds
 * and a write under the write policy about 150 before it failed. The attach of runtime.db stopped
 * doing that first, and every other retry follows it here. A busy timeout shorter than the policy's
 * own waits keeps the retries, which then give the lock more time than the busy handler alone, and
 * a try that SQLite refused at once, which it does when the busy handler cannot help, is still
 * tried again.
 */
final class SqliteBusyRetryWaitedOutTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{SqliteRetryPolicy, int, int}> */
    public static function policies(): iterable
    {
        yield 'a read that waited the busy timeout' => [SqliteRetryPolicy::defaultRead(), 400, 0];
        yield 'a write that waited the busy timeout' => [SqliteRetryPolicy::defaultWrite(), 1200, 0];
        yield 'a read on a connection that does not wait' => [SqliteRetryPolicy::defaultRead(), 0, 2];
        yield 'a write whose busy timeout is shorter than the policy waits' => [SqliteRetryPolicy::defaultWrite(), 20, 4];
    }

    #[DataProvider('policies')]
    public function testAStatementThatWaitedTheBusyTimeoutIsNotTriedAgain(SqliteRetryPolicy $policy, int $busyTimeoutMs, int $retries): void
    {
        [$holder, $db] = $this->lockedPair($busyTimeoutMs);
        try {
            $statement = $db->prepare('SELECT value FROM sentinel');
            self::assertNotFalse($statement);
            $tries = 0;
            $started = hrtime(true);
            $result = SqliteBusyRetry::executeStatementWithPolicy($db, $statement, $policy, static function () use (&$tries): void {
                $tries++;
            });
            $waitedMs = intdiv(hrtime(true) - $started, 1_000_000);

            self::assertFalse($result);
            self::assertSame($retries, $tries);
            self::assertGreaterThanOrEqual((int) ($busyTimeoutMs * 0.9), $waitedMs);
        } finally {
            $holder->exec('ROLLBACK');
            $holder->close();
            $db->close();
        }
    }

    /** @return iterable<string, array{int, int}> */
    public static function transactions(): iterable
    {
        yield 'a BEGIN IMMEDIATE that waited the busy timeout' => [1200, 1];
        yield 'a BEGIN IMMEDIATE whose busy timeout is shorter than the policy waits' => [20, 5];
    }

    #[DataProvider('transactions')]
    public function testATransactionThatWaitedTheBusyTimeoutIsNotTriedAgain(int $busyTimeoutMs, int $begins): void
    {
        [$holder, $db] = $this->lockedPair($busyTimeoutMs);
        $tries = 0;
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('debug')->willReturnCallback(static function (string|\Stringable $message) use (&$tries): void {
            if (str_contains((string) $message, 'Retrying')) {
                $tries++;
            }
        });
        try {
            $ran = (new SqliteTransactionRunner($db, $logger, SqliteRetryPolicy::defaultWrite()))
                ->runImmediate(static fn(): bool => true, 'waited-out');

            self::assertFalse($ran);
            self::assertSame($begins - 1, $tries);
        } finally {
            $holder->exec('ROLLBACK');
            $holder->close();
            $db->close();
        }
    }

    /** @return array{SqliteConnection, SqliteConnection} a connection holding an exclusive lock, and one that waits $busyTimeoutMs for it */
    private function lockedPair(int $busyTimeoutMs): array
    {
        $path = $this->createTemporaryDirectory('busy-waited-out') . '/locked.db';
        $holder = new SqliteConnection($path);
        $holder->exec('CREATE TABLE sentinel (value TEXT)');
        $holder->exec("INSERT INTO sentinel VALUES ('kept')");
        $db = new SqliteConnection($path);
        // Read once before the lock, so the schema is known and only the statement itself waits.
        $db->querySingle('SELECT count(*) FROM sentinel');
        $db->busyTimeout($busyTimeoutMs);
        $holder->exec('BEGIN EXCLUSIVE');

        return [$holder, $db];
    }
}
