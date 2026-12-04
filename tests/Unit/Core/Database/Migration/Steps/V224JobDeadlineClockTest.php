<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V224JobDeadlineClock;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** V224 replaces the time-of-day deadline with a reading of the steady clock, and keeps the jobs. */
final class V224JobDeadlineClockTest extends TestCase
{
    public function testTheDeadlineColumnIsReplacedAndTheRowsStay(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec("CREATE TABLE jobs(id INTEGER PRIMARY KEY, status TEXT, deadline_at TEXT, deadline_reason TEXT);
            INSERT INTO jobs VALUES (1, 'completed', '2026-11-25 09:22:23', 'limit')"));
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        $step = new V224JobDeadlineClock();
        self::assertSame(224, $step->targetVersion());
        self::assertNotSame('', $step->describe());

        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());

        self::assertFalse($ddl->columnExists('jobs', 'deadline_at'));
        self::assertSame(['id' => 1, 'status' => 'completed', 'deadline_reason' => 'limit', 'deadline_clock' => null], $db->querySingle('SELECT * FROM jobs', true));
        $db->close();
    }
}
