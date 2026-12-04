<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

final class SqliteRunnerFactoryTest extends TestCase
{
    public function testCreateStatementRunnerWithDefaultPolicy(): void
    {
        $db = self::createStub(SqliteConnection::class);
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();

        $runner = $factory->createStatementRunner($db, $logger);

        self::assertInstanceOf(SqliteStatementRunner::class, $runner);
    }

    public function testCreateStatementRunnerWithCustomPolicy(): void
    {
        $db = self::createStub(SqliteConnection::class);
        $logger = self::createStub(LoggerInterface::class);
        $policy = new SqliteRetryPolicy(10, 50000);
        $factory = new SqliteRunnerFactory();

        $runner = $factory->createStatementRunner($db, $logger, $policy);

        self::assertInstanceOf(SqliteStatementRunner::class, $runner);
    }

    /** A factory that names a slow time makes runners that log a slow statement, and one that names none makes runners that log no such line. */
    public function testTheFactoryHandsItsSlowTimeToTheRunnersItMakes(): void
    {
        $db = new SqliteConnection(':memory:');
        $spy = new \Tests\Support\Logging\SpyLogger();

        self::assertTrue((new SqliteRunnerFactory(0))->createStatementRunner($db, $spy)->fetchScalarInt('SELECT 1', [], 'with a time')->isSuccess());
        self::assertTrue((new SqliteRunnerFactory())->createStatementRunner($db, $spy)->fetchScalarInt('SELECT 1', [], 'without a time')->isSuccess());

        $lines = array_map(static fn(array $entry): string => is_string($entry['message']) ? $entry['message'] : '', $spy->entries);
        self::assertCount(1, $lines);
        self::assertStringStartsWith('Slow statement: with a time took ', $lines[0]);
    }

    public function testCreateTransactionRunnerWithDefaultPolicy(): void
    {
        $db = self::createStub(SqliteConnection::class);
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();

        $runner = $factory->createTransactionRunner($db, $logger);

        self::assertInstanceOf(SqliteTransactionRunner::class, $runner);
    }

    public function testCreateTransactionRunnerWithCustomPolicy(): void
    {
        $db = self::createStub(SqliteConnection::class);
        $logger = self::createStub(LoggerInterface::class);
        $policy = new SqliteRetryPolicy(3, 10000);
        $factory = new SqliteRunnerFactory();

        $runner = $factory->createTransactionRunner($db, $logger, $policy);

        self::assertInstanceOf(SqliteTransactionRunner::class, $runner);
    }
}
