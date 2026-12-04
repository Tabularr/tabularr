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

/** Records whether a pending read confirms a change made by the app. */
final class R26PendingReadOrigins implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 26;
    }

    public function describe(): string
    {
        return 'Recording the origin of pending media-server reads';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->addColumnIfMissing($main, 'mediaserver_pending_reads', 'app_change', 'INTEGER NOT NULL DEFAULT 0 CHECK (app_change IN (0, 1))')) {
            return Result::databaseFailure('Could not add runtime.mediaserver_pending_reads.app_change: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Pending media-server read origins recorded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
