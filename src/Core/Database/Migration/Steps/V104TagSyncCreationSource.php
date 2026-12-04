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

/** Adds the connection that creates a tag during sync. Existing tags keep an unknown source. */
final class V104TagSyncCreationSource implements MigrationStep
{
    private const string CATEGORY = self::class;

    public function targetVersion(): int
    {
        return 104;
    }

    public function describe(): string
    {
        return 'Recording the creating connection for new synced tags';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        // A start that ended before the version was stamped runs this again, with the column there.
        if (!$ddl->addColumnIfMissing('tags', 'created_by_sync_connection_id', 'INTEGER REFERENCES connections(id)')) {
            return Result::databaseFailure('Could not add the title tag sync creation source: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if (!$db->exec('CREATE INDEX IF NOT EXISTS idx_tags_sync_creator ON tags(created_by_sync_connection_id)')) {
            return Result::databaseFailure('Could not index the title tag sync creation source: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Title tag sync creation source present.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
