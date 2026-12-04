<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V109MetadataMergeDebts;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** V109 adds `metadata_merge_debts`, and applying it twice changes nothing. */
final class V109MetadataMergeDebtsTest extends TestCase
{
    public function testItCreatesTheTableAndIsIdempotent(): void
    {
        $db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        $step = new V109MetadataMergeDebts();

        self::assertSame(109, $step->targetVersion());
        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());
        self::assertTrue($db->exec("INSERT INTO metadata_merge_debts (job_id, recorded_at) VALUES (7, '2026-09-30 12:00:00')"));
        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());
        self::assertSame(1, $db->querySingle('SELECT COUNT(*) FROM metadata_merge_debts'));
        $db->close();
    }
}
