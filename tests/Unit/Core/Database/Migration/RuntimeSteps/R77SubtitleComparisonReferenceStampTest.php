<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R77SubtitleComparisonReferenceStamp;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The step adds the reference stamp to the table R74 made, keeps every kept comparison with an
 * empty stamp, which no reference file matches, and a second run changes nothing.
 */
final class R77SubtitleComparisonReferenceStampTest extends TestCase
{
    public function testTheStepAddsTheStampOnceAndKeepsTheRows(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        // The table as R74 made it.
        self::assertTrue($main->exec('CREATE TABLE runtime.cache_subtitle_timing_comparisons (
            subtitle_key TEXT NOT NULL, video_file_id INTEGER NOT NULL, video_stamp TEXT NOT NULL, rules_key TEXT NOT NULL,
            status TEXT NOT NULL, reference_name TEXT NOT NULL, reference_key TEXT NOT NULL, method TEXT NOT NULL,
            offset_ms INTEGER NOT NULL, speed TEXT NOT NULL, agreeing INTEGER NOT NULL, subject_lines INTEGER NOT NULL,
            reference_lines INTEGER NOT NULL, confidence REAL NOT NULL, compared_at INTEGER NOT NULL,
            PRIMARY KEY (subtitle_key, video_file_id)) WITHOUT ROWID'));
        self::assertTrue($main->exec("INSERT INTO runtime.cache_subtitle_timing_comparisons VALUES ('h', 4, '10:20', '1', 'found', 'the English subtitle file beside the video', 'file:/tv/e.en.srt', 'text', -1400, 'none', 300, 320, 330, 0.9, 1)"));
        $step = new R77SubtitleComparisonReferenceStamp();
        self::assertSame(77, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_subtitle_timing_comparisons'));
        self::assertSame('', $main->querySingle("SELECT reference_stamp FROM runtime.cache_subtitle_timing_comparisons WHERE subtitle_key = 'h'"));
        $main->close();
    }
}
