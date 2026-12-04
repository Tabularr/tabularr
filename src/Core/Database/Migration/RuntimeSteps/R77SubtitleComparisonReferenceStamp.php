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
 * Adds `cache_subtitle_timing_comparisons.reference_stamp`, the size and modified time of the
 * subtitle file a kept timing comparison was made with, so a comparison is made again when that
 * file changes. A row kept before it has an empty stamp, which no reference file matches, so
 * each such row is compared again once, the next time its subtitle is shown.
 */
final class R77SubtitleComparisonReferenceStamp implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 77;
    }

    public function describe(): string
    {
        return 'Comparing a subtitle\'s timing again when the subtitle it was compared with changes';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$ddl->addColumnIfMissing($main, 'cache_subtitle_timing_comparisons', 'reference_stamp', "TEXT NOT NULL DEFAULT ''")) {
            return Result::databaseFailure('Could not add runtime.cache_subtitle_timing_comparisons.reference_stamp: ' . $main->lastErrorMsg())->withCategory($category);
        }

        return Result::success('runtime.cache_subtitle_timing_comparisons.reference_stamp added.', LogLevel::Debug)->withCategory($category);
    }
}
