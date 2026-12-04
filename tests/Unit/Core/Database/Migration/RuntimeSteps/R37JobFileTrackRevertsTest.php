<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R37JobFileTrackReverts;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The step adds the record's column, keeps the rows, and a second run changes nothing. */
final class R37JobFileTrackRevertsTest extends TestCase
{
    public function testAddsTheColumnOnce(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.job_files (id INTEGER PRIMARY KEY, job_id INTEGER NOT NULL)'));
        self::assertTrue($main->exec('INSERT INTO runtime.job_files (id, job_id) VALUES (1, 7)'));
        $step = new R37JobFileTrackReverts();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(37, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertNull($main->querySingle('SELECT track_revert_json FROM runtime.job_files WHERE id = 1'));
        self::assertSame(7, $main->querySingle('SELECT job_id FROM runtime.job_files WHERE id = 1'));
        $main->close();
    }

    public function testAMissingTableIsAFailure(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));

        self::assertTrue((new R37JobFileTrackReverts())->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isFailure());
        $main->close();
    }
}
