<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/** Records the files a scan could not stat, so each warns once until it changes. */
final class R23ScanUnreadableFiles implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 23;
    }

    public function describe(): string
    {
        return 'Recording the files a scan could not read';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$main->exec('CREATE TABLE IF NOT EXISTS "runtime"."scan_unreadable_files" (
                path          TEXT PRIMARY KEY,
                signature     TEXT NOT NULL,
                first_seen_at TEXT NOT NULL
            ) WITHOUT ROWID')) {
            return Result::databaseFailure('Cannot create the unreadable file record: ' . $main->lastErrorMsg());
        }

        return Result::success('Unreadable file record prepared.', LogLevel::Debug);
    }
}
