<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R130AlertsOfDeletedNewSubtitles;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The alerts kept for a row of New Subtitles that is gone go, and those of every other row stay. */
final class R130AlertsOfDeletedNewSubtitlesTest extends TestCase
{
    public function testTheAlertsOfARowThatIsGoneGo(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE media_new_subtitles (id INTEGER PRIMARY KEY); INSERT INTO media_new_subtitles VALUES (2), (5)'));
        self::assertTrue($main->exec('CREATE TABLE runtime.cache_new_subtitle_alerts (new_subtitle_id INTEGER PRIMARY KEY); INSERT INTO runtime.cache_new_subtitle_alerts VALUES (1), (2), (3), (5)'));
        $step = new R130AlertsOfDeletedNewSubtitles();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(130, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame('2,5', $main->querySingle('SELECT group_concat(new_subtitle_id) FROM runtime.cache_new_subtitle_alerts'));
        $main->close();
    }
}
