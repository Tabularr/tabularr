<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v247 to v248: a library path records when a library scan first indexed one of its files, in
 * `library_paths.first_scan_started_at`, so a file that a task registers no longer counts as
 * the start of a library's first scan.
 *
 * Until now a path counted as started once it held a stamp or any file row, removed or not. So
 * that no library that was already scanned waits again, every path that holds a stamp or a
 * file row under it, removed or not, is recorded as started now, at its stamp's time when it
 * has one and at the time of this step when it has none. A removed path is recorded too, so a
 * path that comes back keeps the record. A path with no stamp and no file row stays as it was,
 * not started, and nothing a person made changes.
 */
final class V248LibraryPathFirstScanStarts implements MigrationStep
{
    public function targetVersion(): int
    {
        return 248;
    }

    public function describe(): string
    {
        return 'Recording when a library scan first indexed a file of each library path';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->addColumnIfMissing('library_paths', 'first_scan_started_at', CurrentSchema::LIBRARY_PATH_FIRST_SCAN_STARTED_AT)) {
            return Result::databaseFailure('Could not add library_paths.first_scan_started_at: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        // The range `path/` to `path0` holds every file path under the folder, because `0`
        // follows `/` in byte order, and it seeks idx_media_files_path_range.
        $recorded = $db->exec(
            "UPDATE library_paths SET first_scan_started_at = COALESCE(first_scanned_at, CURRENT_TIMESTAMP)
              WHERE first_scan_started_at IS NULL
                AND (first_scanned_at IS NOT NULL
                     OR EXISTS (SELECT 1 FROM media_files mf
                                 WHERE mf.file_path >= library_paths.path || '/'
                                   AND mf.file_path < library_paths.path || '0'))",
        );
        if ($recorded === false) {
            return Result::databaseFailure('Failed recording the started library paths: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Library path first scan starts recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
