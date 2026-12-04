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
 * Records which libraries a scan has settled with the media servers, which titles a server has
 * answered it does not hold, and the scan stamp and first fill of each pending read.
 *
 * Every library that holds a live file is recorded as settled, because the scans before this
 * step settled each one they changed. A fresh install records none, so its first scan is a
 * first fill. A runtime.db that never had the pending reads table gains it from the sweep.
 */
final class R48MediaServerScanFills implements RuntimeMigrationStep
{
    private const string SEED = 'INSERT OR IGNORE INTO "runtime"."mediaserver_library_fills" (library_id, filled_at)
        SELECT l.id, strftime(\'%Y-%m-%d %H:%M:%S\', \'now\')
          FROM "main"."libraries" l
         WHERE EXISTS (SELECT 1 FROM "main"."media_files" mf WHERE mf.library_id = l.id AND mf.deleted_at IS NULL)';

    public function targetVersion(): int
    {
        return 48;
    }

    public function describe(): string
    {
        return 'Recording the libraries a scan has settled with the media servers';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ((int) $main->querySingle("SELECT COUNT(*) FROM \"runtime\".sqlite_master WHERE type = 'table' AND name = 'mediaserver_pending_reads'") > 0) {
            foreach (['scan_mark' => 'TEXT', 'first_fill' => 'INTEGER NOT NULL DEFAULT 0'] as $column => $type) {
                if (!$ddl->addColumnIfMissing($main, 'mediaserver_pending_reads', $column, $type)) {
                    return Result::databaseFailure('Could not add runtime.mediaserver_pending_reads.' . $column . ': ' . $main->lastErrorMsg())
                        ->withCategory(LogCategory::forClass(self::class));
                }
            }
        }

        $fresh = (int) $main->querySingle("SELECT COUNT(*) FROM \"runtime\".sqlite_master WHERE type = 'table' AND name = 'mediaserver_library_fills'") === 0;
        if (!$main->exec('CREATE TABLE IF NOT EXISTS "runtime"."mediaserver_library_fills" (
                library_id INTEGER NOT NULL PRIMARY KEY,
                filled_at  TEXT    NOT NULL,
                open_since TEXT
            ) WITHOUT ROWID')
            || !$main->exec('CREATE TABLE IF NOT EXISTS "runtime"."mediaserver_title_absences" (
                connection_id  INTEGER NOT NULL,
                media_title_id INTEGER NOT NULL,
                answered_at    TEXT    NOT NULL,
                PRIMARY KEY (connection_id, media_title_id)
            ) WITHOUT ROWID')) {
            return Result::databaseFailure('Could not create the media-server scan fill tables: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        $hasFiles = (int) $main->querySingle("SELECT COUNT(*) FROM \"main\".sqlite_master WHERE type = 'table' AND name IN ('libraries', 'media_files')") === 2;
        /* sql-identifier: SEED is a literal above */
        if ($fresh && $hasFiles && !$main->exec(self::SEED)) {
            return Result::databaseFailure('Could not record the settled libraries: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('The media-server scan fills are recorded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
