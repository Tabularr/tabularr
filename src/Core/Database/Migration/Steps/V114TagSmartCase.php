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

/** Renames the tag import casing setting while preserving each connection's choice. */
final class V114TagSmartCase implements MigrationStep
{
    public function targetVersion(): int
    {
        return 114;
    }

    public function describe(): string
    {
        return 'Renaming tag import casing to Smart case';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        // A start that ended before the version was stamped runs this again, with the column renamed.
        if ($ddl->columnExists('tag_sync_connections', 'smart_case') && !$ddl->columnExists('tag_sync_connections', 'title_case')) {
            return Result::success('Tag import Smart case is available.', LogLevel::Debug);
        }
        if (!$db->exec('ALTER TABLE tag_sync_connections RENAME COLUMN title_case TO smart_case')) {
            return Result::databaseFailure('Could not rename tag import casing: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Tag import Smart case is available.', LogLevel::Debug);
    }
}
