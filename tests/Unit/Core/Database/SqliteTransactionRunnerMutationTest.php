<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\SqliteRetrySleeps;

/** Verifies transaction retry budgets and delays through isolated database and clock boundaries. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SqliteTransactionRunnerMutationTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Database/SqliteRetrySleeps.php';
        SqliteRetrySleeps::$delays = [];
    }

    public function testTheDefaultBudgetStopsAfterFiveAttemptsWithLinearBackoff(): void
    {
        $db = $this->createMock(SqliteConnection::class);
        $db->expects(self::exactly(5))->method('exec')->with('BEGIN IMMEDIATE')->willReturn(false);
        $db->method('lastErrorCode')->willReturn(5);
        $db->method('lastErrorMsg')->willReturn('database is locked');
        $runner = new SqliteTransactionRunner($db, self::createStub(LoggerInterface::class));
        self::assertFalse($runner->runImmediate(static function (): bool {
            self::fail('A refused transaction does not run its callback.');
        }));
        self::assertSame([100000, 200000, 300000, 400000], SqliteRetrySleeps::$delays);
    }

    public function testABusyBeginRetriesAndReturnsTheCallbackValueAfterItSucceeds(): void
    {
        $db = self::createStub(SqliteConnection::class);
        $commands = [];
        $db->method('exec')->willReturnCallback(static function (string $sql) use (&$commands): bool {
            $commands[] = $sql;
            return count($commands) !== 1;
        });
        $db->method('lastErrorCode')->willReturn(5);
        $db->method('lastErrorMsg')->willReturn('database is locked');
        $runner = new SqliteTransactionRunner($db, self::createStub(LoggerInterface::class), new SqliteRetryPolicy(3, 7));
        self::assertSame('committed', $runner->runImmediate(static fn(): string => 'committed'));
        self::assertSame(['BEGIN IMMEDIATE', 'BEGIN IMMEDIATE', 'COMMIT'], $commands);
        self::assertSame([7], SqliteRetrySleeps::$delays);
    }

    public function testABusyCommitRollsBackAndRetriesTheWholeCallback(): void
    {
        $db = self::createStub(SqliteConnection::class);
        $commands = [];
        $commits = 0;
        $db->method('exec')->willReturnCallback(static function (string $sql) use (&$commands, &$commits): bool {
            $commands[] = $sql;
            return $sql !== 'COMMIT' || ++$commits !== 1;
        });
        $db->method('keepingLastError')->willReturnCallback(static fn(callable $operation): mixed => $operation());
        // A busy COMMIT leaves the transaction open, so the runner rolls it back itself.
        $db->method('inTransaction')->willReturn(true);
        $db->method('lastErrorCode')->willReturn(5);
        $db->method('lastErrorMsg')->willReturn('database is locked');
        $runner = new SqliteTransactionRunner($db, self::createStub(LoggerInterface::class), new SqliteRetryPolicy(3, 7));
        $calls = 0;
        $value = $runner->runImmediate(static function () use (&$calls): int {
            return ++$calls;
        });
        self::assertSame(2, $value);
        self::assertSame(['BEGIN IMMEDIATE', 'COMMIT', 'ROLLBACK', 'BEGIN IMMEDIATE', 'COMMIT'], $commands);
        self::assertSame([7], SqliteRetrySleeps::$delays);
    }

    /** @return iterable<string, array{bool}> */
    public static function callbackErrors(): iterable
    {
        yield 'SQLite busy error' => [true];
        yield 'unrelated exception with code five' => [false];
    }

    #[DataProvider('callbackErrors')]
    public function testOnlyASqliteBusyExceptionRetriesTheCallback(bool $sqlite): void
    {
        $db = self::createStub(SqliteConnection::class);
        $db->method('exec')->willReturn(true);
        $db->method('keepingLastError')->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $runner = new SqliteTransactionRunner($db, self::createStub(LoggerInterface::class), new SqliteRetryPolicy(3, 7));
        $failure = self::createStub(LoggerInterface::class);
        $failure->method('info')->willThrowException(
            $sqlite ? new \SQLite3Exception('callback refusal', 5) : new \RuntimeException('callback refusal', 5),
        );
        $calls = 0;
        $result = $runner->runImmediate(static function () use (&$calls, $failure): string {
            if (++$calls === 1) {
                $failure->info('callback refusal');
            }
            return 'committed';
        });
        self::assertSame($sqlite ? 'committed' : false, $result);
        self::assertSame($sqlite ? 2 : 1, $calls);
        self::assertSame($sqlite ? [7] : [], SqliteRetrySleeps::$delays);
    }
}
