<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V124JobFailureCause;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The failure cause migration preserves jobs and can resume after a partial application. */
final class V124JobFailureCauseTest extends TestCase
{
    public function testAddsANullableFailureCauseAndPreservesExistingRows(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec("CREATE TABLE jobs(id INTEGER PRIMARY KEY, status TEXT); INSERT INTO jobs VALUES (1, 'running')"));
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        $step = new V124JobFailureCause();
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($ddl->columnExists('jobs', 'failure_cause'));
        self::assertSame('running', $db->querySingle('SELECT status FROM jobs'));
        self::assertNull($db->querySingle('SELECT failure_cause FROM jobs'));
        $db->close();
    }
}
