<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V147JobResultSnapshots;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Existing runs gain an empty result snapshot and keep their column snapshot. */
final class V147JobResultSnapshotsTest extends TestCase
{
    use AssertsResults;

    public function testExistingRunsHaveNoSnapshotAndTheStepIsIdempotent(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, result_columns_json TEXT)');
        $db->exec('INSERT INTO jobs (id, result_columns_json) VALUES (1, \'[{"key":"size"}]\')');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        $ddl = new SchemaDdlOperations($main, $logger);
        $step = new V147JobResultSnapshots();
        self::assertSame(147, $step->targetVersion());
        self::assertSucceeded($step->apply($db, $ddl, $logger));
        self::assertSucceeded($step->apply($db, $ddl, $logger));
        self::assertNull($db->querySingle('SELECT result_snapshot_json FROM jobs WHERE id = 1'));
        self::assertSame('[{"key":"size"}]', $db->querySingle('SELECT result_columns_json FROM jobs WHERE id = 1'));
        $db->close();
    }
}
