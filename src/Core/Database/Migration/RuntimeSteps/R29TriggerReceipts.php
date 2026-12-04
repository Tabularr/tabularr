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

/** Adds `runtime.trigger_receipts`, the recent requests each trigger received. */
final class R29TriggerReceipts implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 29;
    }

    public function describe(): string
    {
        return 'Recording the requests each trigger receives';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (RuntimeSchema::triggerReceiptStatements() as $sql) {
            /* sql-identifier: triggerReceiptStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.trigger_receipts: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('runtime.trigger_receipts created.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
