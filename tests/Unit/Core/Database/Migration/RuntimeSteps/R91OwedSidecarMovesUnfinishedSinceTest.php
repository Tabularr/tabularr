<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R91OwedSidecarMovesUnfinishedSince;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The step adds `unfinished_since` to the table of the sidecars owed a move as R90 created it, at 0
 * for every row it holds, so a row of a share that is away gets its 30 days from the next run on.
 */
final class R91OwedSidecarMovesUnfinishedSinceTest extends TestCase
{
    public function testTheStepAddsTheColumnAtZeroAndKeepsTheRows(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        // The table as R90 created it.
        self::assertTrue($main->exec('CREATE TABLE runtime.media_file_owed_sidecar_moves (id INTEGER PRIMARY KEY AUTOINCREMENT, video_path TEXT NOT NULL, new_video_path TEXT NOT NULL,
            moves_json TEXT NOT NULL, worker_pid INTEGER NOT NULL, worker_start_mark TEXT NOT NULL, written_at INTEGER NOT NULL)'));
        self::assertTrue($main->exec("INSERT INTO runtime.media_file_owed_sidecar_moves (video_path, new_video_path, moves_json, worker_pid, worker_start_mark, written_at) VALUES ('/a.mkv', '/b.mkv', '[]', 1, '', 1)"));
        $step = new R91OwedSidecarMovesUnfinishedSince();
        self::assertSame(91, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess(), 'a second run changes nothing');

        self::assertSame(0, $main->querySingle('SELECT unfinished_since FROM runtime.media_file_owed_sidecar_moves WHERE id = 1'));
        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.media_file_owed_sidecar_moves'));
        $main->close();
    }
}
