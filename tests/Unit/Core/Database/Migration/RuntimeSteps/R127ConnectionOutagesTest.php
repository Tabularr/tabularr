<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R127ConnectionOutages;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/RuntimeSteps/R127ConnectionOutages.php
 *
 * An update gives each watched connection the time it last answered and each connection held
 * unavailable its open outage, and a second run of the step changes nothing.
 */
final class R127ConnectionOutagesTest extends TestCase
{
    public function testTheStepKeepsWhatTheMonitorHadFoundOnce(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($db->exec('CREATE TABLE runtime.connection_health_states (
            connection_config_key TEXT PRIMARY KEY, fingerprint TEXT NOT NULL, status TEXT NOT NULL,
            consecutive_failures INTEGER NOT NULL DEFAULT 0, last_checked_at TEXT NOT NULL, state_changed_at TEXT, failure_message TEXT)'));
        self::assertTrue($db->exec("INSERT INTO runtime.connection_health_states VALUES
            ('answers', 'a', 'available', 0, '10:30', '09:00', NULL),
            ('failed_once', 'b', 'available', 1, '10:30', '09:00', 'refused'),
            ('lost', 'c', 'unavailable', 4, '10:30', '10:00', 'refused'),
            ('never', 'd', 'never_answered', 2, '10:30', '09:30', 'refused'),
            ('new', 'e', 'unknown', 1, '10:30', '10:30', 'refused')"));
        $step = new R127ConnectionOutages();

        self::assertSame(127, $step->targetVersion());
        foreach ([1, 2] as $run) {
            $applied = $step->apply($db, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class));
            self::assertTrue($applied->isSuccess(), 'Run ' . $run . ': ' . $applied->getMessage());
        }

        self::assertSame(
            ['answers | 10:30', 'failed_once | 09:00', 'lost | ', 'never | ', 'new | '],
            self::rows($db, 'SELECT connection_config_key, last_answered_at FROM runtime.connection_health_states ORDER BY connection_config_key'),
        );
        self::assertSame(
            ['lost | c |  | 10:00 | ', 'never | d |  | 09:30 | '],
            self::rows($db, 'SELECT connection_config_key, fingerprint, answered_before, found_at, ended_at FROM runtime.connection_outages ORDER BY connection_config_key'),
        );
        self::assertSame([], self::rows($db, 'SELECT job_id FROM runtime.job_awaited_outages'));
        $db->close();
    }

    /** An installation that never watched a connection gets the two tables alone. */
    public function testAnInstallationWithNoLedgerGetsTheTablesAlone(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec("ATTACH DATABASE ':memory:' AS runtime"));

        self::assertTrue((new R127ConnectionOutages())->apply($db, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(
            ['connection_outages', 'job_awaited_outages'],
            self::rows($db, "SELECT name FROM runtime.sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"),
        );
        $db->close();
    }

    /** @return list<string> */
    private static function rows(SqliteConnection $db, string $sql): array
    {
        $result = $db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = implode(' | ', array_map(Cast::toString(...), $row));
        }

        return $rows;
    }
}
