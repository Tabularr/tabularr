<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R109SubtitleLineCounts;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/RuntimeSteps/R109SubtitleLineCounts.php
 *
 * The step gives the table of timing comparisons the columns of the line counts as a fresh
 * runtime.db has them, a kept row reads as not counted, and a second run changes nothing.
 */
final class R109SubtitleLineCountsTest extends TestCase
{
    /** The table as runtime step 108 left it. */
    private const string BEFORE = 'CREATE TABLE "runtime"."cache_subtitle_timing_comparisons" (
        subtitle_key TEXT NOT NULL, video_file_id INTEGER NOT NULL, video_stamp TEXT NOT NULL, rules_key TEXT NOT NULL,
        status TEXT NOT NULL, reference_name TEXT NOT NULL, reference_key TEXT NOT NULL, method TEXT NOT NULL,
        offset_ms INTEGER NOT NULL, speed TEXT NOT NULL, agreeing INTEGER NOT NULL, subject_lines INTEGER NOT NULL,
        reference_lines INTEGER NOT NULL, confidence REAL NOT NULL, compared_at INTEGER NOT NULL,
        reference_stamp TEXT NOT NULL DEFAULT \'\', PRIMARY KEY (subtitle_key, video_file_id)
    ) WITHOUT ROWID';

    public function testTheStepAddsTheColumnsAFreshRuntimeDatabaseHas(): void
    {
        $fresh = new SqliteConnection(':memory:');
        self::assertTrue($fresh->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new RuntimeSchema())->ensure($fresh);
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec(self::BEFORE));
        self::assertTrue($main->exec("INSERT INTO runtime.cache_subtitle_timing_comparisons VALUES ('k', 7, '1:1', '3', 'found', 'the English subtitle', 'track:2', 'text', 0, 'none', 40, 40, 40, 0.9, 5, '')"));
        $step = new R109SubtitleLineCounts();
        self::assertSame(109, $step->targetVersion());

        foreach ([1, 2] as $run) {
            self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess(), 'Run ' . $run);
            // A later step, R117, drops the stamp of a reference file and renames sibling_lines, so a
            // fresh database has neither.
            $columns = array_values(array_filter(self::columns($main), static fn(string $column): bool => !str_starts_with($column, 'reference_stamp ')));
            $columns = str_replace('sibling_lines ', 'track_lines ', $columns);
            self::assertSame(self::columns($fresh), $columns, 'Run ' . $run);
        }
        self::assertSame(['spoken_lines' => -1, 'sibling_lines' => -1, 'line_gaps' => ''], $main->querySingle('SELECT spoken_lines, sibling_lines, line_gaps FROM runtime.cache_subtitle_timing_comparisons', true));
        $fresh->close();
        $main->close();
    }

    /** @return list<string> each column with its type, whether it may be null, and its default */
    private static function columns(SqliteConnection $db): array
    {
        $columns = [];
        $result = $db->query('PRAGMA runtime.table_info(cache_subtitle_timing_comparisons)');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $columns[] = Cast::toString($row['name']) . ' ' . Cast::toString($row['type']) . ' ' . Cast::toString($row['notnull']) . ' ' . var_export($row['dflt_value'], true);
        }

        return $columns;
    }
}
