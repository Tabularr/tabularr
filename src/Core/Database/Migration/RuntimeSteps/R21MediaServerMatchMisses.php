<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/** Records the media-server connections whose last full sync matched no file. */
final class R21MediaServerMatchMisses implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 21;
    }
    public function describe(): string
    {
        return 'Recording media servers that matched no file';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$main->exec('CREATE TABLE IF NOT EXISTS "runtime"."mediaserver_match_misses" (
                connection_config_key TEXT PRIMARY KEY,
                first_seen_at         TEXT NOT NULL,
                last_seen_at          TEXT NOT NULL
            )')) {
            return Result::databaseFailure('Cannot create media-server match misses: ' . $main->lastErrorMsg());
        }
        return Result::success('Media-server match misses prepared.', LogLevel::Debug);
    }
}
