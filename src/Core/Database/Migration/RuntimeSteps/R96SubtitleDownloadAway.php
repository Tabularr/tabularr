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
 * Creates `runtime.media_subtitle_download_failures`, which keeps the time of the last pass of the
 * background against a subtitle manager that stored nothing, so a restart of the background runner
 * within the five minutes after it keeps asking only about the rows a page asks for. It starts
 * empty, which is how a runner that has seen no such pass starts.
 */
final class R96SubtitleDownloadAway implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 96;
    }

    public function describe(): string
    {
        return 'Keeping the time a subtitle manager last did not answer across a restart';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::subtitleDownloadAwayStatements() as $sql) {
            /* sql-identifier: subtitleDownloadAwayStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the table of the time a subtitle manager did not answer: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('The table of the time a subtitle manager did not answer is ready.', LogLevel::Debug)->withCategory($category);
    }
}
