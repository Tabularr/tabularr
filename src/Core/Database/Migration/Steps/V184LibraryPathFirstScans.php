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
 * v183 to v184: a library path records when its first scan finished.
 *
 * Every path of a library that already holds an indexed file under one of its paths counts as
 * scanned, stamped with the time of this step, because that library's scans walked its empty
 * folders too. A library with no indexed file waits for its next scan, so a task on it warns
 * until then rather than run on a library the app has never read.
 */
final class V184LibraryPathFirstScans implements MigrationStep
{
    public function targetVersion(): int
    {
        return 184;
    }

    public function describe(): string
    {
        return 'Recording when each library path finished its first scan';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('library_paths', 'first_scanned_at', CurrentSchema::LIBRARY_PATH_FIRST_SCANNED_AT);

        // The range `path/` to `path0` holds every file path under the folder, because `0`
        // follows `/` in byte order, and it seeks idx_media_files_path_range.
        $stamped = $db->exec(
            "UPDATE library_paths SET first_scanned_at = CURRENT_TIMESTAMP
              WHERE first_scanned_at IS NULL
                AND library_id IN (SELECT lp.library_id FROM library_paths lp
                                    WHERE EXISTS (SELECT 1 FROM media_files mf
                                                   WHERE mf.file_path >= lp.path || '/'
                                                     AND mf.file_path < lp.path || '0'))",
        );
        if ($stamped === false) {
            return Result::databaseFailure('Failed stamping the scanned library paths: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Library path first scans recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
