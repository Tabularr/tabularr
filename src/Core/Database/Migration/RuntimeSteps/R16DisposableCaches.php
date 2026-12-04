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

/** Creates the regenerable Lidarr and MKVMerge caches in runtime.db. */
final class R16DisposableCaches implements RuntimeMigrationStep
{
    /** The Lidarr cache as this step made it, under the name it had then. */
    private const string LIDARR_ARTIST_FOLDERS = 'CREATE TABLE IF NOT EXISTS "runtime"."lidarr_artist_folders" (
            connection_id INTEGER NOT NULL,
            folder_path TEXT NOT NULL,
            artist_id INTEGER NOT NULL,
            checked_at TEXT NOT NULL,
            PRIMARY KEY (connection_id, folder_path, artist_id)
        ) WITHOUT ROWID';

    public function targetVersion(): int
    {
        return 16;
    }

    public function describe(): string
    {
        return 'Placing the Lidarr and MKVMerge caches in runtime.db';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        (new RuntimeSchema())->ensure($main);
        // The sweep makes today's names, so the cache this step promised is made under its own.
        $main->exec(self::LIDARR_ARTIST_FOLDERS);

        foreach (['lidarr_artist_folders', 'cache_mkvmerge_entries'] as $table) {
            $exists = (int) $main->querySingle(
                "SELECT COUNT(*) FROM runtime.sqlite_master WHERE type = 'table' AND name = '" . $table . "'",
            );
            if ($exists !== 1) {
                return Result::databaseFailure('Could not create runtime.' . $table . ': ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('Disposable caches created.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
