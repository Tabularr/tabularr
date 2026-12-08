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
 * Creates `runtime.mediaserver_order_follow_ups`, which keeps the series whose order Set Episode
 * Order set while the server still showed some of their files as before, so Finish Media Server
 * Reads reads them again after 1, 5, and 15 minutes. The table starts empty, because a run before
 * the step waited for the server instead.
 */
final class R106OrderFollowUps implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 106;
    }

    public function describe(): string
    {
        return 'Keeping the series whose new episode order the media server has not shown yet';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::orderFollowUpStatements() as $sql) {
            /* sql-identifier: orderFollowUpStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the table of the episode order follow-ups: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.mediaserver_order_follow_ups is ready.', LogLevel::Debug)->withCategory($category);
    }
}
