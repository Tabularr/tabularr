<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R28ConnectionFailureMessages;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** Existing health states keep their status and start with no recorded failure. */
final class R28ConnectionFailureMessagesTest extends TestCase
{
    public function testAddsTheFailureColumnOnceAndKeepsTheStates(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.connection_health_states (
            connection_config_key TEXT PRIMARY KEY, fingerprint TEXT NOT NULL, status TEXT NOT NULL,
            consecutive_failures INTEGER NOT NULL DEFAULT 0, last_checked_at TEXT NOT NULL, state_changed_at TEXT)'));
        self::assertTrue($main->exec("INSERT INTO runtime.connection_health_states VALUES
            ('sonarr_main', 'f', 'unavailable', 2, '2026-10-23 00:05:00', '2026-10-23 00:05:00')"));
        $step = new R28ConnectionFailureMessages();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(28, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertSame(1, (int) $main->querySingle("SELECT COUNT(*) FROM runtime.connection_health_states
            WHERE status = 'unavailable' AND consecutive_failures = 2 AND failure_message IS NULL"));
        $main->close();
    }

    /** A database below R19's floor has no health table yet, and the schema sweep builds it whole. */
    public function testADatabaseWithNoHealthTableIsLeftToTheSweep(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));

        $result = (new R28ConnectionFailureMessages())->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(0, (int) $main->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE name = 'connection_health_states'"));
        $main->close();
    }
}
