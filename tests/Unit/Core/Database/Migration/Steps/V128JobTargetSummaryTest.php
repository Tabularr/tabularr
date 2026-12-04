<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V128JobTargetSummary;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The target summary migration preserves jobs and can resume after a partial application. */
final class V128JobTargetSummaryTest extends TestCase
{
    public function testAddsANullableTargetSummaryAndPreservesExistingRows(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec("CREATE TABLE jobs(id INTEGER PRIMARY KEY, status TEXT); INSERT INTO jobs VALUES (1, 'running')"));
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        $step = new V128JobTargetSummary();
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($ddl->columnExists('jobs', 'target_summary'));
        self::assertSame('running', $db->querySingle('SELECT status FROM jobs'));
        self::assertNull($db->querySingle('SELECT target_summary FROM jobs'));
        $db->close();
    }
}
