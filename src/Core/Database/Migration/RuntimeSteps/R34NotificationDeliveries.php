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
 * Adds `runtime.notification_deliveries` and `runtime.notification_seen_health_issues`, the
 * notifications waiting to be sent with the log of those sent, and the issues already announced.
 */
final class R34NotificationDeliveries implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 34;
    }

    public function describe(): string
    {
        return 'Recording the notifications sent and waiting to be sent';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (RuntimeSchema::notificationStatements() as $sql) {
            /* sql-identifier: notificationStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the runtime notification tables: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('runtime notification tables created.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
