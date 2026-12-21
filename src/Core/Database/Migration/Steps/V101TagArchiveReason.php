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
use App\Core\Utils\CountFormatter;

/**
 * v100 to v101: a tag records when it was archived and why.
 *
 * `archive_kind` is `user` for an archive from the tag list and `remote_deleted` when a sync
 * archived the tag because its app deleted the remote tag, and `archive_connection_id` names
 * that app's connection. A tag archived before this step reads as archived by the user at an
 * unknown time. See docs/TITLE_TAG_SYNC.md "Identity and catalog".
 */
final class V101TagArchiveReason implements MigrationStep
{
    private const string CATEGORY = self::class;

    public const string ARCHIVE_KIND_DEFINITION = "TEXT CHECK (archive_kind IS NULL OR archive_kind IN ('user', 'remote_deleted'))";

    public const string ARCHIVE_CONNECTION_DEFINITION = 'INTEGER REFERENCES connections(id)';

    public function targetVersion(): int
    {
        return 101;
    }

    public function describe(): string
    {
        return 'Adding archived_at, archive_kind, and archive_connection_id to tags';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $present = $ddl->columnExists('tags', 'archived_at')
            && $ddl->columnExists('tags', 'archive_kind')
            && $ddl->columnExists('tags', 'archive_connection_id');
        if ($present) {
            return Result::success('Tag archive columns already present.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $ddl->addColumnIfMissing('tags', 'archived_at', 'TEXT');
        $ddl->addColumnIfMissing('tags', 'archive_kind', self::ARCHIVE_KIND_DEFINITION);
        $ddl->addColumnIfMissing('tags', 'archive_connection_id', self::ARCHIVE_CONNECTION_DEFINITION);
        $filled = $ddl->columnExists('tags', 'archived_at')
            && $ddl->columnExists('tags', 'archive_kind')
            && $ddl->columnExists('tags', 'archive_connection_id')
            && $db->exec("UPDATE tags SET archive_kind = 'user' WHERE is_archived = 1 AND archive_kind IS NULL");
        if (!$filled) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not add the tag archive columns: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $archived = $db->changes();

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $logger->info(sprintf('Added the tag archive columns; %s read as archived by the user.', CountFormatter::withNoun($archived, 'archived tag', 'archived tags')), LogCategory::forClass(self::CATEGORY));

        return Result::success('Tag archive columns added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
