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
 * Adds to `runtime.trigger_refusals` the refused calls the health list counts and the address a
 * trigger last accepted a call from. Each trigger keeps its newest refusal.
 */
final class R58TriggerRefusalRuns implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 58;
    }

    public function describe(): string
    {
        return 'Counting the refused calls of each trigger';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($ddl->columnExists($main, 'trigger_refusals', 'reason')
            && !$ddl->columnExists($main, 'trigger_refusals', 'counted')
            && !$main->exec('ALTER TABLE "runtime"."trigger_refusals" RENAME TO "trigger_refusals_r57"')) {
            return Result::databaseFailure('Could not set the trigger refusals aside: ' . $main->lastErrorMsg())->withCategory($category);
        }
        foreach (RuntimeSchema::triggerRefusalStatements() as $sql) {
            /* sql-identifier: triggerRefusalStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.trigger_refusals: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }
        if ($ddl->columnExists($main, 'trigger_refusals_r57', 'reason')
            && (!$main->exec('INSERT OR IGNORE INTO "runtime"."trigger_refusals" (trigger_id, refused_at, reason)
                    SELECT trigger_id, refused_at, reason FROM "runtime"."trigger_refusals_r57"')
                || !$main->exec('DROP TABLE "runtime"."trigger_refusals_r57"'))) {
            return Result::databaseFailure('Could not carry the trigger refusals over: ' . $main->lastErrorMsg())->withCategory($category);
        }

        return Result::success('runtime.trigger_refusals counts refused calls.', LogLevel::Debug)->withCategory($category);
    }
}
