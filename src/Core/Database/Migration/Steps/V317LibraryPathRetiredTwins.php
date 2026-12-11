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
 * v316 to v317: a library holds one row of a path, so a retired row that shares its library and
 * its path with a live row, in any letter case, is folded into the live row.
 *
 * Move to Library left such a pair when it moved a path into a library that had retired a row of
 * that path before, and every save of the libraries then failed, because the save revived the
 * retired row beside the live one and the unique index of the live paths refused it. The live row
 * stays the path's row, with its id, its media servers, and its first scan. When it has recorded
 * no first scan and a retired twin has, it takes the twin's record while a file row still lies
 * under the path, which is the rule a path added again follows. The twins and their media server
 * rows are then deleted. No file row names a path row, so every file keeps its identity, and a
 * rule that names a removed folder reads it as removed whether its row is kept or not.
 */
final class V317LibraryPathRetiredTwins implements MigrationStep
{
    /** The retired rows that share a library and a path, in any letter case, with a live row. */
    private const string TWINS = "SELECT retired.id FROM library_paths retired
                                    JOIN library_paths live ON live.library_id = retired.library_id
                                                           AND lower(live.path) = lower(retired.path)
                                                           AND live.deleted_at IS NULL
                                   WHERE retired.deleted_at IS NOT NULL";

    public function targetVersion(): int
    {
        return 317;
    }

    public function describe(): string
    {
        return 'Folding each retired library path row that repeats a live row of its library into that row';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return self::failure('Could not begin transaction: ' . $db->lastErrorMsg());
        }

        // The range `path/` to `path0` holds every file path under the folder, because `0`
        // follows `/` in byte order, and it seeks idx_media_files_path_range.
        $statements = [
            'carrying the first scans' => "UPDATE library_paths
                SET first_scan_started_at = (SELECT MAX(retired.first_scan_started_at) FROM library_paths retired
                                              WHERE retired.library_id = library_paths.library_id
                                                AND lower(retired.path) = lower(library_paths.path)
                                                AND retired.deleted_at IS NOT NULL)
              WHERE deleted_at IS NULL
                AND first_scan_started_at IS NULL
                AND EXISTS (SELECT 1 FROM library_paths retired
                             WHERE retired.library_id = library_paths.library_id
                               AND lower(retired.path) = lower(library_paths.path)
                               AND retired.deleted_at IS NOT NULL
                               AND retired.first_scan_started_at IS NOT NULL)
                AND EXISTS (SELECT 1 FROM media_files mf
                             WHERE mf.file_path >= library_paths.path || '/'
                               AND mf.file_path < library_paths.path || '0')",
            'deleting the media servers of the twins' => 'DELETE FROM library_path_media_servers WHERE library_path_id IN (' . self::TWINS . ')',
            'deleting the twins' => 'DELETE FROM library_paths WHERE id IN (' . self::TWINS . ')',
        ];
        $folded = 0;
        foreach ($statements as $what => $sql) {
            if ($db->exec($sql) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return self::failure('Failed ' . $what . ': ' . $error);
            }
            $folded = $db->changes();
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return self::failure('Could not commit: ' . $error);
        }

        /** @var Result<null> */
        return Result::success(
            match ($folded) {
                0 => 'No library holds a retired row of a live path.',
                1 => 'Folded 1 retired library path row into the live row of its path.',
                default => 'Folded ' . $folded . ' retired library path rows into the live rows of their paths.',
            },
            $folded === 0 ? LogLevel::Debug : LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    private static function failure(string $message): Result
    {
        return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
    }
}
