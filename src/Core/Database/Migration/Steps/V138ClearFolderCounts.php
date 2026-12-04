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

/** Discards persisted folder counts so every view recounts its indexed files. */
final class V138ClearFolderCounts implements MigrationStep
{
    public function targetVersion(): int
    {
        return 138;
    }

    public function describe(): string
    {
        return 'Clearing cached folder counts';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->columnExists('cache_folder_counts', 'cache_key')) {
            return Result::success('Folder count cache absent.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $statement = $db->prepare('DELETE FROM cache_folder_counts');
        if ($statement === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not prepare the folder count deletion: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }
        $result = $statement->execute();
        if ($result === false) {
            $error = $db->lastErrorMsg();
            $statement->close();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not delete cached folder counts: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }
        $deleted = $db->changes();
        $result->finalize();
        $statement->close();

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        $logger->info(sprintf('Cleared %d cached folder counts.', $deleted), LogCategory::forClass(self::class));
        return Result::success('Folder count cache cleared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
