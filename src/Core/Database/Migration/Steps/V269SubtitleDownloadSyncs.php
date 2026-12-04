<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v268 to v269: gives `media_subtitle_downloads` the subtitle manager's own sync of each
 * subtitle, `sync_offset_ms` and `sync_scale`, so the New Subtitles page can say what Bazarr's
 * ffsubsync moved, such as "Bazarr moved it 1.3 seconds later".
 *
 * Both columns start empty on every row, and nothing else changes. A row stored before the
 * update says nothing of a sync until its subtitle changes and its download is read again. See
 * docs/SUBTITLE_MANAGER_CONNECTIONS.md "What Tabularr keeps of a download".
 */
final class V269SubtitleDownloadSyncs implements MigrationStep
{
    public function targetVersion(): int
    {
        return 269;
    }

    public function describe(): string
    {
        return 'Holding what a subtitle manager\'s own sync moved in each subtitle it downloaded';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $ddl->addColumnIfMissing('media_subtitle_downloads', 'sync_offset_ms', 'INTEGER');
        $ddl->addColumnIfMissing('media_subtitle_downloads', 'sync_scale', 'REAL');
        $failures = $ddl->takeFailures();
        if ($failures !== []) {
            return Result::databaseFailure('Could not add the sync columns to the subtitle download table: ' . implode(' ', $failures))->withCategory($category);
        }

        return Result::success('The subtitle download table holds the sync columns.', LogLevel::Debug)->withCategory($category);
    }
}
