<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V168MediaFileSnapshots;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationFailureConnection;

/** V168 creates the snapshot table and its age index with a foreign key to the version, and runs twice safely. */
final class V168MediaFileSnapshotsTest extends TestCase
{
    public function testCreatesTheTableAndItsIndexOnce(): void
    {
        $db = new MigrationFailureConnection(':memory:');
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY)');
        $step = new V168MediaFileSnapshots();

        self::assertSame(168, $step->targetVersion());
        self::assertTrue($this->apply($step, $db)->isSuccess());
        self::assertSame('media_files', $db->querySingle("SELECT \"table\" FROM pragma_foreign_key_list('media_file_snapshots')"));
        self::assertSame('NO ACTION', $db->querySingle("SELECT on_delete FROM pragma_foreign_key_list('media_file_snapshots')"));
        self::assertSame('captured_at', $db->querySingle("SELECT name FROM pragma_index_info('idx_media_file_snapshots_captured_at')"));
        self::assertTrue($this->apply($step, $db)->isSuccess());
        $db->close();
    }

    public function testAFailedCreateIsAFailure(): void
    {
        $db = new MigrationFailureConnection(':memory:');
        $db->failNext('exec', 'media_file_snapshots');

        self::assertTrue($this->apply(new V168MediaFileSnapshots(), $db)->isDatabaseFailure());
        $db->close();
    }

    /** @return Result<null> */
    private function apply(V168MediaFileSnapshots $step, MigrationFailureConnection $db): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);

        return $step->apply($db, new SchemaDdlOperations($main, $logger), $logger);
    }
}
