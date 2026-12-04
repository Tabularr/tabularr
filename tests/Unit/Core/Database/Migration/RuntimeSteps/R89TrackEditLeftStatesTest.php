<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R89TrackEditLeftStates;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The step creates the table of the tracks Edit Tracks left, empty, a second run keeps its rows, and it keeps one row per preset key and tracks key. */
final class R89TrackEditLeftStatesTest extends TestCase
{
    public function testTheStepCreatesTheTableOnce(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R89TrackEditLeftStates();
        self::assertSame(89, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.task_track_edit_left_states'), 'the table starts empty');
        self::assertTrue($main->exec("INSERT INTO runtime.task_track_edit_left_states VALUES ('p', 's', 1)"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.task_track_edit_left_states'), 'a second run keeps the rows');
        self::assertFalse(@$main->exec("INSERT INTO runtime.task_track_edit_left_states VALUES ('p', 's', 2)"), 'one row per preset key and tracks key');
        self::assertTrue($main->exec("INSERT INTO runtime.task_track_edit_left_states VALUES ('p', 't', 2)"), 'another tracks key of the same presets');
        $main->close();
    }
}
