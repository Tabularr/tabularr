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
 * Deletes the kinds of alert kept for the rows of New Subtitles that are gone, which are those the
 * step to v377 of the main database deleted, because Tabularr's own work had listed them. The main
 * database is brought current before runtime.db, so the rows are gone when this step runs.
 */
final class R130AlertsOfDeletedNewSubtitles implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 130;
    }

    public function describe(): string
    {
        return 'Deleting the alerts of the new subtitles that Tabularr\'s own work had listed';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($main->querySingle("SELECT 1 FROM main.sqlite_master WHERE type = 'table' AND name = 'media_new_subtitles'") !== 1) {
            return Result::success('The main database holds no new subtitles to compare the alerts with.', LogLevel::Debug)->withCategory($category);
        }
        if (!$main->exec('DELETE FROM "runtime"."cache_new_subtitle_alerts" WHERE new_subtitle_id NOT IN (SELECT id FROM main.media_new_subtitles)')) {
            return Result::databaseFailure('Could not delete the alerts of the new subtitles that are gone: ' . $main->lastErrorMsg())->withCategory($category);
        }

        return Result::success('The alerts of the new subtitles that are gone are deleted.', LogLevel::Debug)->withCategory($category);
    }
}
