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
 * Creates `runtime.media_file_owed_track_listings`, the videos a scan noted for the New
 * Subtitles page whose MediaInfo it could not read, so their subtitle tracks are listed when a
 * later scan reads it. It starts empty, because a video an earlier version noted was lost with
 * that scan.
 */
final class R68OwedTrackListings implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 68;
    }

    public function describe(): string
    {
        return 'Keeping the videos whose subtitle tracks New Subtitles still lists';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::owedTrackListingStatements() as $sql) {
            /* sql-identifier: owedTrackListingStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.media_file_owed_track_listings: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.media_file_owed_track_listings is ready.', LogLevel::Debug)->withCategory($category);
    }
}
