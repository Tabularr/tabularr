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
 * subtitle file that a comparison of that time was made with. R117 drops the column and every
 * comparison kept, because a subtitle is compared only with a track inside its video.
 */
final class R77SubtitleComparisonReferenceStamp implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 77;
    }

    public function describe(): string
    {
        return 'Dating the kept timing comparison of each new subtitle';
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
