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
 * Adds `claimed_pid`, `claim_token` and `claimed_at` to `runtime.notification_deliveries`.
 *
 * A sender claims a delivery with them before it sends it, so two senders never send one
 * delivery twice even where the sender's lock file does not lock.
 */
final class R35NotificationDeliveryClaims implements RuntimeMigrationStep
{
    /** @var array<string, string> column => definition */
    private const array COLUMNS = [
        'claimed_pid' => 'INTEGER',
        'claim_token' => 'TEXT',
        'claimed_at'  => 'TEXT',
    ];

    public function targetVersion(): int
    {
        return 35;
    }

    public function describe(): string
    {
        return 'Recording which sender is sending each notification';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (self::COLUMNS as $column => $definition) {
            if (!$ddl->addColumnIfMissing($main, 'notification_deliveries', $column, $definition)) {
                return Result::databaseFailure('Could not add runtime.notification_deliveries.' . $column . ': ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('runtime.notification_deliveries claim columns added.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
