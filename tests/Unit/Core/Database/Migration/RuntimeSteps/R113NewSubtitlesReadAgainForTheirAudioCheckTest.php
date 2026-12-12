<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R113NewSubtitlesReadAgainForTheirAudioCheck;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/RuntimeSteps/R113NewSubtitlesReadAgainForTheirAudioCheck.php
 *
 * The step takes away every kept kind of alert of New Subtitles, the No Alerts kept for a row the
 * audio never checked with them, so Read New Subtitles reads every row again, and a runtime.db
 * without the table, or a second run, changes nothing.
 */
final class R113NewSubtitlesReadAgainForTheirAudioCheckTest extends TestCase
{
    public function testEveryKeptKindOfAlertIsTakenAway(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new RuntimeSchema())->ensure($main);
        self::assertTrue($main->exec("INSERT INTO runtime.cache_new_subtitle_alerts (new_subtitle_id, subtitle_hash, listed_at, rules_key, alert_kinds)
            VALUES (1, 'edge:a', '2026-12-01 10:00:00', '11:x', 256), (2, 'edge:b', '2026-12-02 10:00:00', '11:x', 16)"));
        $step = new R113NewSubtitlesReadAgainForTheirAudioCheck();
        self::assertSame(113, $step->targetVersion());

        foreach ([1, 2] as $run) {
            self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess(), 'Run ' . $run);
            self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_new_subtitle_alerts'), 'Run ' . $run);
        }
        $main->close();
    }

    public function testARuntimeDatabaseWithoutTheTableIsLeftAlone(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));

        self::assertTrue((new R113NewSubtitlesReadAgainForTheirAudioCheck())->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        $main->close();
    }
}
