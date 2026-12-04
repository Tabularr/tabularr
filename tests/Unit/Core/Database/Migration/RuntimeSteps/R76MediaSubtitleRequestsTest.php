<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R76MediaSubtitleRequests;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The step makes the empty table of the requests New Subtitles sends a subtitle manager, a second
 * run keeps its rows, and an action or a state it does not know is refused.
 */
final class R76MediaSubtitleRequestsTest extends TestCase
{
    public function testTheStepCreatesTheTableOnceAndKeepsItsRows(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R76MediaSubtitleRequests();
        self::assertSame(76, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.media_subtitle_requests'));
        self::assertTrue($main->exec("INSERT INTO runtime.media_subtitle_requests (new_subtitle_id, media_file_id, action, state, asked_at) VALUES (4, 9, 'resync', 'waiting', 1764500000)"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.media_subtitle_requests'));
        self::assertFalse(@$main->exec("INSERT INTO runtime.media_subtitle_requests (new_subtitle_id, media_file_id, action, state, asked_at) VALUES (4, 9, 'search', 'waiting', 1)"));
        self::assertFalse(@$main->exec("INSERT INTO runtime.media_subtitle_requests (new_subtitle_id, media_file_id, action, state, asked_at) VALUES (4, 9, 'reject', 'maybe', 1)"));
        $main->close();
    }
}
