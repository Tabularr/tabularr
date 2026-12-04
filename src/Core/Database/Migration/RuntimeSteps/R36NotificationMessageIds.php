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
 * Adds `message_id` and `failing_since` to `runtime.notification_deliveries`, and gives every
 * existing row a random message id.
 *
 * The message id is the `webhook-id` a receiver reads, so it must never repeat once runtime.db
 * is lost and its row ids start again. `failing_since` dates a target's failing attempts.
 */
final class R36NotificationMessageIds implements RuntimeMigrationStep
{
    /** @var array<string, string> column => definition */
    private const array COLUMNS = [
        'message_id'    => 'TEXT',
        'failing_since' => 'TEXT',
    ];

    public function targetVersion(): int
    {
        return 36;
    }

    public function describe(): string
    {
        return 'Giving each notification its own message ID';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (self::COLUMNS as $column => $definition) {
            if (!$ddl->addColumnIfMissing($main, 'notification_deliveries', $column, $definition)) {
                return Result::databaseFailure('Could not add runtime.notification_deliveries.' . $column . ': ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }
        if (!$main->exec("UPDATE \"runtime\".\"notification_deliveries\" SET message_id = 'msg_' || lower(hex(randomblob(16))) WHERE message_id IS NULL")) {
            return Result::databaseFailure('Could not give runtime.notification_deliveries their message ids: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('runtime.notification_deliveries message IDs added.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
