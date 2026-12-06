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
 * Drops the `accounts` and `marks_json` columns of `runtime.mediaserver_order_reads`, which held the
 * accounts a series was read for and their watch marks. Nothing writes or reads them, because the
 * Set Episode Order in Plex dialog reads no account's watch history when it opens, so every kept read
 * stays with its other columns.
 */
final class R103OrderReadsWithoutMarks implements RuntimeMigrationStep
{
    /** The columns the step drops. */
    private const array COLUMNS = ['accounts', 'marks_json'];

    public function targetVersion(): int
    {
        return 103;
    }

    public function describe(): string
    {
        return 'Dropping the watch marks the Set Episode Order in Plex dialog no longer keeps';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (self::COLUMNS as $column) {
            if (!$ddl->dropColumnIfPresent($main, 'mediaserver_order_reads', $column)) {
                return Result::databaseFailure('Could not drop runtime.mediaserver_order_reads.' . $column . ': ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.mediaserver_order_reads keeps no watch marks.', LogLevel::Debug)->withCategory($category);
    }
}
