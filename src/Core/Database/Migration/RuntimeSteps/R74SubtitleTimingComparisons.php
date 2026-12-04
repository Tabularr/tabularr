<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Creates `runtime.cache_subtitle_timing_comparisons`, where the New Subtitles page keeps what it
 * found when it compared a subtitle's timing with another subtitle of the same video, so the page
 * never opens a subtitle file while it draws. It starts empty, and each subtitle is compared when
 * it is shown on the page.
 */
final class R74SubtitleTimingComparisons implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 74;
    }

    public function describe(): string
    {
        return 'Keeping how each new subtitle\'s timing compares with another subtitle of its video';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::subtitleTimingComparisonStatements() as $sql) {
            /* sql-identifier: subtitleTimingComparisonStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.cache_subtitle_timing_comparisons: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.cache_subtitle_timing_comparisons is ready.', LogLevel::Debug)->withCategory($category);
    }
}
