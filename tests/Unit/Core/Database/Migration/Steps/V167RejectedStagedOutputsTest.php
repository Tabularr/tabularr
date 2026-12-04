<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V167RejectedStagedOutputs;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationFailureConnection;

/** V167 creates the snapshot table with a foreign key that keeps the run, and runs twice safely. */
final class V167RejectedStagedOutputsTest extends TestCase
{
    public function testCreatesTheTableOnce(): void
    {
        $db = new MigrationFailureConnection(':memory:');
        $db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY)');
        $step = new V167RejectedStagedOutputs();

        self::assertSame(167, $step->targetVersion());
        self::assertTrue($this->apply($step, $db)->isSuccess());
        self::assertSame('jobs', $db->querySingle("SELECT \"table\" FROM pragma_foreign_key_list('rejected_staged_outputs')"));
        self::assertSame('RESTRICT', $db->querySingle("SELECT on_delete FROM pragma_foreign_key_list('rejected_staged_outputs')"));
        self::assertTrue($this->apply($step, $db)->isSuccess());
        $db->close();
    }

    public function testAFailedCreateIsAFailure(): void
    {
        $db = new MigrationFailureConnection(':memory:');
        $db->failNext('exec', 'rejected_staged_outputs');

        self::assertTrue($this->apply(new V167RejectedStagedOutputs(), $db)->isDatabaseFailure());
        $db->close();
    }

    /** @return Result<null> */
    private function apply(V167RejectedStagedOutputs $step, MigrationFailureConnection $db): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);

        return $step->apply($db, new SchemaDdlOperations($main, $logger), $logger);
    }
}
