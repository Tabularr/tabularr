<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

/**
 * v138 to v139: folder counts are stamped with library file generations.
 *
 * It creates `library_file_generations` and its triggers, see
 * {@see CurrentSchema::libraryFileGenerationStatements()}, and drops `cache_folder_counts`,
 * whose rows carry no stamp. {@see \App\Core\Database\Schema\CacheSchema} recreates the table
 * in its new shape after the walk. One transaction covers both, so a failure changes nothing.
 */
final class V139LibraryFileGenerations implements MigrationStep
{
    public function targetVersion(): int
    {
        return 139;
    }

    public function describe(): string
    {
        return 'Tracking library file generations for folder counts';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        foreach (CurrentSchema::libraryFileGenerationStatements() as $sql) {
            /* sql-identifier: libraryFileGenerationStatements() returns only literal DDL */
            if ($db->exec($sql) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');
                return Result::databaseFailure('Could not create the library file generations: ' . $error)->withCategory(LogCategory::forClass(self::class));
            }
        }

        if ($db->exec('DROP TABLE IF EXISTS cache_folder_counts') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not drop cache_folder_counts: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        $logger->info('Folder counts now follow library file generations.', LogCategory::forClass(self::class));
        return Result::success('Library file generations created.')->withCategory(LogCategory::forClass(self::class));
    }
}
