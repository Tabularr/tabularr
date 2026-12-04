<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R74SubtitleTimingComparisons;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The step makes the empty comparisons table, and a second run keeps what the first one's table holds. */
final class R74SubtitleTimingComparisonsTest extends TestCase
{
    public function testTheStepCreatesTheTableOnceAndKeepsItsRows(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R74SubtitleTimingComparisons();
        self::assertSame(74, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_subtitle_timing_comparisons'));
        self::assertTrue($main->exec("INSERT INTO runtime.cache_subtitle_timing_comparisons (subtitle_key, video_file_id, video_stamp, rules_key, status, reference_name, reference_key, method, offset_ms, speed, agreeing, subject_lines, reference_lines, confidence, compared_at) VALUES ('h', 4, '10:20', '1', 'found', 'the English subtitle inside the video', 'track:4:text:uid:9', 'text', -1400, 'none', 300, 320, 330, 0.9, 1)"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_subtitle_timing_comparisons'));
        $main->close();
    }
}
