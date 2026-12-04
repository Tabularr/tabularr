<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** Verifies retry-policy forwarding and weak runner ownership without opening a database. */
final class SqliteRunnerFactoryMutationTest extends TestCase
{
    public function testDeadRunnersArePrunedWhileEveryLiveRunnerIsReached(): void
    {
        $factory = new SqliteRunnerFactory();
        $db = self::createStub(SqliteConnection::class);
        $logger = self::createStub(LoggerInterface::class);
        $first = $factory->createStatementRunner($db, $logger);
        $second = $factory->createStatementRunner($db, $logger);
        $expired = $factory->createStatementRunner($db, $logger);
        unset($expired);
        self::assertSame(2, $factory->forgetCachedStatements());
        self::assertSame(2, $factory->forgetCachedStatements());
        unset($first);
        self::assertSame(1, $factory->forgetCachedStatements());
        unset($second);
        self::assertSame(0, $factory->forgetCachedStatements());
    }

    public function testTheStatementRunnerUsesTheSuppliedRetryBudget(): void
    {
        $db = self::createStub(SqliteConnection::class);
        $db->method('lastErrorCode')->willReturn(5);
        $db->method('lastErrorMsg')->willReturn('database is locked');
        $statement = $this->createMock(SqliteStatement::class);
        $statement->expects(self::exactly(2))->method('execute')->willReturn(false);
        $runner = (new SqliteRunnerFactory())->createStatementRunner(
            $db,
            self::createStub(LoggerInterface::class),
            new SqliteRetryPolicy(2, 1),
        );
        self::assertFalse($runner->executeWrite($statement, 'bounded write'));
    }

    public function testTheTransactionRunnerUsesTheSuppliedRetryBudget(): void
    {
        $db = $this->createMock(SqliteConnection::class);
        $db->expects(self::exactly(2))->method('exec')->with('BEGIN IMMEDIATE')->willReturn(false);
        $db->method('lastErrorCode')->willReturn(5);
        $db->method('lastErrorMsg')->willReturn('database is locked');
        $runner = (new SqliteRunnerFactory())->createTransactionRunner(
            $db,
            self::createStub(LoggerInterface::class),
            new SqliteRetryPolicy(2, 1),
        );
        self::assertFalse($runner->runImmediate(static fn(): bool => true));
    }
}
