<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V247RunLaunchers;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * V247 adds the launcher of a run and its count of launch retries. Every existing run keeps no
 * launcher and no retries, and applying the step twice changes nothing.
 */
final class V247RunLaunchersTest extends TestCase
{
    public function testItTargetsTwoHundredFortySeven(): void
    {
        self::assertSame(247, (new V247RunLaunchers())->targetVersion());
    }

    public function testEveryExistingRunKeepsNoLauncherAndNoRetries(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, status TEXT NOT NULL, worker_pid INTEGER)');
        $db->exec("INSERT INTO jobs (id, status, worker_pid) VALUES (1, 'starting', 0), (2, 'running', 4242), (3, 'completed', NULL)");
        $step = new V247RunLaunchers();

        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());
        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());

        self::assertSame(3, $db->querySingle("SELECT COUNT(*) FROM jobs WHERE launcher_pid = 0 AND launcher_start_mark = '' AND launch_retries = 0"));
        self::assertSame(4242, $db->querySingle('SELECT worker_pid FROM jobs WHERE id = 2'));
        $db->close();
    }
}
