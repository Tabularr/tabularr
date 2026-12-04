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

/** Adds `mediaserver_pending_reads.rescan_requested_at`, when a follow-up read asked again. */
final class R24PendingReadRescanRequests implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 24;
    }

    public function describe(): string
    {
        return 'Recording when a follow-up read asked a media server to scan a title again';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->addColumnIfMissing($main, 'mediaserver_pending_reads', 'rescan_requested_at', 'TEXT')) {
            return Result::databaseFailure('Could not add runtime.mediaserver_pending_reads.rescan_requested_at: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('runtime.mediaserver_pending_reads.rescan_requested_at added.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
