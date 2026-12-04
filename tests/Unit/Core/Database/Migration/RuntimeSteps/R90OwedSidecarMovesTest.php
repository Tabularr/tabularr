<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R90OwedSidecarMoves;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The step creates the table of the sidecars owed a move, empty, and a second run keeps its rows. */
final class R90OwedSidecarMovesTest extends TestCase
{
    public function testTheStepCreatesTheTableOnce(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R90OwedSidecarMoves();
        self::assertSame(90, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.media_file_owed_sidecar_moves'), 'the table starts empty');
        self::assertTrue($main->exec("INSERT INTO runtime.media_file_owed_sidecar_moves (video_path, new_video_path, moves_json, worker_pid, worker_start_mark, written_at) VALUES ('/a.mkv', '/b.mkv', '[]', 1, '', 1)"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.media_file_owed_sidecar_moves'), 'a second run keeps the rows');
        $main->close();
    }
}
