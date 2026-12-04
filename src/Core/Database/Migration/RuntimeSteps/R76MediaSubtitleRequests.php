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
 * Creates `runtime.media_subtitle_requests`, the requests the New Subtitles page sends a
 * subtitle manager such as Bazarr, Delete and Blacklist and Ask Bazarr to Sync, so a row says
 * that it waits for one while a task sends it, and what it did once it ended. It starts empty.
 */
final class R76MediaSubtitleRequests implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 76;
    }

    public function describe(): string
    {
        return 'Keeping the requests New Subtitles sends a subtitle manager';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::subtitleManagerRequestStatements() as $sql) {
            /* sql-identifier: subtitleManagerRequestStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.media_subtitle_requests: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.media_subtitle_requests is ready.', LogLevel::Debug)->withCategory($category);
    }
}
