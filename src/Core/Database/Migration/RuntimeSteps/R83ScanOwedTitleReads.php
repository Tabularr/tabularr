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
 * Creates `runtime.scan_owed_title_reads`, which holds the titles Read Missing MediaInfo changed
 * after the scan that found them, so the next Library Scan over them reads them from the media
 * managers and the media servers. It starts empty, so a title such a run changed before this step
 * is read by the next Scan & Update.
 */
final class R83ScanOwedTitleReads implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 83;
    }

    public function describe(): string
    {
        return 'Recording the titles Read Missing MediaInfo changed for the next Library Scan';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::scanOwedTitleReadStatements() as $sql) {
            /* sql-identifier: scanOwedTitleReadStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.scan_owed_title_reads: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.scan_owed_title_reads is ready.', LogLevel::Debug)->withCategory($category);
    }
}
