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
 * Creates `runtime.scan_owed_handovers`, where a scan's relink writes down which items it moved a
 * file between, so that the hand-over of an emptied title's matches that a killed scan never
 * reached is finished by the next scan. It starts empty, so a scan stopped before this version
 * leaves its hand-over undone, as it did before.
 */
final class R93ScanOwedHandovers implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 93;
    }

    public function describe(): string
    {
        return 'Writing down the relinks of a scan, so a stopped scan cannot leave the hand-over of a title\'s matches undone';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::scanOwedHandoverStatements() as $sql) {
            /* sql-identifier: scanOwedHandoverStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the table of the hand-overs a scan owes: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.scan_owed_handovers is ready.', LogLevel::Debug)->withCategory($category);
    }
}
