<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V111JobDeadlines;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The deadline migration preserves jobs and can resume after a partial application. */
final class V111JobDeadlinesTest extends TestCase
{
    public function testAddsNullableDeadlinesAndPreservesExistingRows(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec("CREATE TABLE jobs(id INTEGER PRIMARY KEY, status TEXT); INSERT INTO jobs VALUES (1, 'running')"));
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        $step = new V111JobDeadlines();
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($ddl->columnExists('jobs', 'deadline_at'));
        self::assertTrue($ddl->columnExists('jobs', 'deadline_reason'));
        self::assertSame('running', $db->querySingle('SELECT status FROM jobs'));
        self::assertNull($db->querySingle('SELECT deadline_at FROM jobs'));
        self::assertNull($db->querySingle('SELECT deadline_reason FROM jobs'));
        $db->close();
    }
}
