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
 * Creates `runtime.cache_new_subtitle_alerts`, which holds the kinds of alert each row of New
 * Subtitles shows. It starts empty, so every row is Not Read until Read New Subtitles, which
 * the background runner starts once it finds rows with no kinds, reads it.
 */
final class R104NewSubtitleAlerts implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 104;
    }

    public function describe(): string
    {
        return 'Keeping the kinds of alert each row of New Subtitles shows';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::newSubtitleAlertStatements() as $sql) {
            /* sql-identifier: newSubtitleAlertStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.cache_new_subtitle_alerts: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.cache_new_subtitle_alerts is ready.', LogLevel::Debug)->withCategory($category);
    }
}
