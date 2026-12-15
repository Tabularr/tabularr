<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R109SubtitleLineCounts;
use App\Core\Database\Migration\RuntimeSteps\R117ComparisonsWithTracksOnly;
use App\Core\Database\Migration\RuntimeSteps\R74SubtitleTimingComparisons;
use App\Core\Database\Migration\RuntimeSteps\R77SubtitleComparisonReferenceStamp;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/RuntimeSteps/R117ComparisonsWithTracksOnly.php
 *
 * The step takes away every kept comparison and every kept kind of alert, those made from another
 * subtitle file with them, and the column that dated such a file, and names the count of lines after
 * the track it counts. A second run, or a runtime.db without the tables, changes nothing.
 */
final class R117ComparisonsWithTracksOnlyTest extends TestCase
{
    public function testNoAnswerMadeFromAnotherSubtitleFileSurvives(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new RuntimeSchema())->ensure($main);
        $fresh = self::columns($main);
        self::assertTrue($main->exec("ALTER TABLE runtime.cache_subtitle_timing_comparisons ADD COLUMN reference_stamp TEXT NOT NULL DEFAULT ''"));
        self::assertTrue($main->exec('ALTER TABLE runtime.cache_subtitle_timing_comparisons RENAME COLUMN track_lines TO sibling_lines'));
        self::assertTrue($main->exec("INSERT INTO runtime.cache_subtitle_timing_comparisons
            (subtitle_key, video_file_id, video_stamp, rules_key, status, reference_name, reference_key, method, offset_ms, speed, agreeing, subject_lines, reference_lines, confidence, compared_at, reference_stamp)
            VALUES ('a', 1, '1:1', '6', 'found', 'the English subtitle file beside the video', 'file:/tv/S01E01.en.srt', 'text', -1400, 'none', 40, 40, 40, 0.9, 5, '9:9')"));
        self::assertTrue($main->exec("INSERT INTO runtime.cache_new_subtitle_alerts (new_subtitle_id, subtitle_hash, listed_at, rules_key, alert_kinds)
            VALUES (1, 'a', '2026-12-01 10:00:00', '11:x', 16)"));
        $step = new R117ComparisonsWithTracksOnly();
        self::assertSame(117, $step->targetVersion());

        foreach ([1, 2] as $run) {
            self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess(), 'Run ' . $run);
            self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_subtitle_timing_comparisons'), 'Run ' . $run);
            self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_new_subtitle_alerts'), 'Run ' . $run);
            self::assertFalse((new RuntimeDdlOperations())->columnExists($main, 'cache_subtitle_timing_comparisons', 'reference_stamp'), 'Run ' . $run);
            self::assertSame($fresh, self::columns($main), 'The table is as a new runtime.db has it. Run ' . $run);
        }
        $main->close();
    }

    /**
     * A runtime.db from before the table gets it from R74 as a new database has it, so R109 adds the
     * old name beside the new one, and the step still leaves the table as a new runtime.db has it.
     */
    public function testARuntimeDatabaseFromBeforeTheTableEndsAsANewOne(): void
    {
        $fresh = new SqliteConnection(':memory:');
        self::assertTrue($fresh->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new RuntimeSchema())->ensure($fresh);
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));

        foreach ([new R74SubtitleTimingComparisons(), new R77SubtitleComparisonReferenceStamp(), new R109SubtitleLineCounts(), new R117ComparisonsWithTracksOnly()] as $step) {
            $applied = $step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class));
            self::assertTrue($applied->isSuccess(), $applied->getMessage());
        }

        self::assertSame(self::columns($fresh), self::columns($main));
        $fresh->close();
        $main->close();
    }

    public function testARuntimeDatabaseWithoutTheTablesIsLeftAlone(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));

        self::assertTrue((new R117ComparisonsWithTracksOnly())->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        $main->close();
    }

    /** @return list<string> the names of the columns of the table of comparisons, in their order */
    private static function columns(SqliteConnection $db): array
    {
        $columns = [];
        $result = $db->query('PRAGMA runtime.table_info(cache_subtitle_timing_comparisons)');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $columns[] = Cast::toString($row['name']);
        }

        return $columns;
    }
}
