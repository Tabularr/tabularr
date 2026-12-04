<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\MediaFilesBackbone;

use App\Core\Database\SqliteConnection;
use App\Core\Database\Schema\SchemaDdlOperations;

/**
 * Flagged: a new migration widens the append-only backbone, through the DDL helper and
 * through raw SQL. Both are the same decision. Every row that will ever exist pays for
 * the column. And both have the same answer: a side table keyed by `media_file_id`.
 */
final class MigrationWideningTheBackbone
{
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl): void
    {
        $ddl->addColumnIfMissing('media_files', 'last_played_at', 'TEXT');
        $db->exec('ALTER TABLE media_files ADD COLUMN play_count INTEGER NOT NULL DEFAULT 0');
        $db->exec('ALTER TABLE "media_files" ADD watched_at TEXT');
    }
}

/**
 * NOT flagged: the same operation against the side tables the rule points people at, and
 * the DDL verbs that do not make the row wider. A generated column is computed on read
 * and stores nothing (which is why `directory` is exempt from the backbone test too),
 * while dropping and renaming a column obviously cost nothing.
 */
final class SideTableAndNonWideningDdl
{
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl): void
    {
        $ddl->addColumnIfMissing('media_file_trash_entries', 'deleted_reason', 'TEXT');
        $db->exec('ALTER TABLE media_file_events ADD COLUMN detail_json TEXT');

        $ddl->addGeneratedColumnIfMissing('media_files', 'directory', 'TEXT GENERATED ALWAYS AS (1) VIRTUAL');
        $db->exec('ALTER TABLE media_files DROP COLUMN trashed_path');
        $ddl->renameColumnIfExists('media_files', 'edge_hash', 'edge_sample');
        $db->exec('DELETE FROM media_files WHERE id = 1');
    }
}
