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
 * Creates `runtime.media_subtitle_download_asks`, which holds the New Subtitles rows an open page
 * asked the background to read the subtitle manager's history for. It starts empty, and nothing
 * else changes, because a subtitle without a stored read is read in the background whether a
 * page asked for it or not.
 */
final class R84SubtitleDownloadAsks implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 84;
    }

    public function describe(): string
    {
        return 'Recording the subtitles the New Subtitles page asks the background to read';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::subtitleDownloadAskStatements() as $sql) {
            /* sql-identifier: subtitleDownloadAskStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.media_subtitle_download_asks: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.media_subtitle_download_asks is ready.', LogLevel::Debug)->withCategory($category);
    }
}
