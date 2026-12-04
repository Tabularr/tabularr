<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

/**
 * Adds `notification_targets` and `notification_subscriptions`, where the app sends its
 * events. An existing install starts with no target.
 */
final class V162NotificationTargets implements MigrationStep
{
    public function targetVersion(): int
    {
        return 162;
    }

    public function describe(): string
    {
        return 'Adding the targets that receive notifications';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (CurrentSchema::notificationStatements() as $sql) {
            /* sql-identifier: notificationStatements() returns only literal DDL */
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not create the notification tables: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('Notification tables are present.')->withCategory(LogCategory::forClass(self::class));
    }
}
