<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Takes away every kept timing comparison and every kind of alert kept for New Subtitles, and drops
 * `cache_subtitle_timing_comparisons.reference_stamp`. A comparison kept before the step could rest
 * on another subtitle file beside the video, as could its count of lines and the alerts made from
 * it, and a subtitle is compared only with a track inside its video. The column dated such a file,
 * and a track is dated by its video. `sibling_lines`, which counted the lines of another subtitle of
 * the video, becomes `track_lines`, because it now counts those of a track inside the video. Read New Subtitles compares and reads every row again in the
 * background, and until then a row is under Not Read.
 */
final class R117ComparisonsWithTracksOnly implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 117;
    }

    public function describe(): string
    {
        return 'Comparing every new subtitle again, only with the subtitle tracks inside its video';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        // The alerts go first, so a step that stopped partway and runs again leaves no alert made
        // from a comparison that is gone.
        foreach (['cache_new_subtitle_alerts' => 'alert_kinds', 'cache_subtitle_timing_comparisons' => 'reference_key'] as $table => $column) {
            if ($ddl->columnExists($main, $table, $column) && !$main->exec('DELETE FROM "runtime"."' . $table . '"')) {
                return Result::databaseFailure('Could not empty runtime.' . $table . ': ' . $main->lastErrorMsg())->withCategory($category);
            }
        }
        if (!$ddl->dropColumnIfPresent($main, 'cache_subtitle_timing_comparisons', 'reference_stamp')) {
            return Result::databaseFailure('Could not drop runtime.cache_subtitle_timing_comparisons.reference_stamp: ' . $main->lastErrorMsg())->withCategory($category);
        }
        // R74 creates the table as a new database has it, with track_lines, and R109 then adds the old
        // name beside it, so a database from before R74 only loses that name.
        if ($ddl->columnExists($main, 'cache_subtitle_timing_comparisons', 'track_lines')) {
            if (!$ddl->dropColumnIfPresent($main, 'cache_subtitle_timing_comparisons', 'sibling_lines')) {
                return Result::databaseFailure('Could not drop runtime.cache_subtitle_timing_comparisons.sibling_lines: ' . $main->lastErrorMsg())->withCategory($category);
            }
        } elseif ($ddl->columnExists($main, 'cache_subtitle_timing_comparisons', 'sibling_lines')
            && !$main->exec('ALTER TABLE "runtime"."cache_subtitle_timing_comparisons" RENAME COLUMN sibling_lines TO track_lines')) {
            return Result::databaseFailure('Could not rename runtime.cache_subtitle_timing_comparisons.sibling_lines: ' . $main->lastErrorMsg())->withCategory($category);
        }

        return Result::success('Every new subtitle is compared again with the tracks inside its video.', LogLevel::Debug)->withCategory($category);
    }
}
