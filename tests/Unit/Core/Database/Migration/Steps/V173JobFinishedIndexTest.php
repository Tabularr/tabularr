<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V173JobFinishedIndex;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** V173 indexes finished runs by their end, the newest one is a seek, and applying it twice changes nothing. */
final class V173JobFinishedIndexTest extends TestCase
{
    public function testItTargetsOneHundredSeventyThree(): void
    {
        self::assertSame(173, (new V173JobFinishedIndex())->targetVersion());
    }

    public function testTheNewestFinishedRunIsASeek(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, status TEXT NOT NULL, finished_at TEXT)');
        $db->exec("INSERT INTO jobs VALUES (1, 'completed', '2026-11-12 10:00:00'), (2, 'running', NULL), (3, 'failed', '2026-11-12 09:00:00')");
        $step = new V173JobFinishedIndex();

        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());
        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());

        $sql = 'SELECT id FROM jobs WHERE finished_at IS NOT NULL ORDER BY finished_at DESC, id DESC LIMIT 1';
        $plan = $db->querySingle('EXPLAIN QUERY PLAN ' . $sql, true);
        self::assertIsArray($plan);
        self::assertIsString($plan['detail']);
        self::assertStringContainsString('idx_jobs_finished', $plan['detail']);
        self::assertSame(1, $db->querySingle($sql));
        $db->close();
    }
}
