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
 * v222 to v223: `plexmatch_files` names the folder each `.plexmatch` is in, and keeps one row for
 * each. A row gets the folder of the series it was written for, which is where the app wrote it.
 */
final class V223PlexmatchFolders implements MigrationStep
{
    public function targetVersion(): int
    {
        return 223;
    }

    public function describe(): string
    {
        return 'Remembering the folder of each .plexmatch file Tabularr wrote';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->querySingle("SELECT COUNT(*) FROM pragma_table_info('plexmatch_files') WHERE name = 'folder_path'") === 1) {
            return Result::success('Folders of .plexmatch files ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return self::failure('Could not begin transaction: ' . $db->lastErrorMsg());
        }
        foreach ([
            'ALTER TABLE plexmatch_files RENAME TO plexmatch_files_v220',
            CurrentSchema::plexmatchFilesDdl(),
            '/* plan-audit-allow */ INSERT INTO plexmatch_files (folder_path, media_title_id, state_kind, content_hash, lines_json, episode_order, read_owed, written_at)
             SELECT t.title_path, f.media_title_id, f.state_kind, f.content_hash, f.lines_json, f.episode_order, f.read_owed, f.written_at
               FROM plexmatch_files_v220 f JOIN media_titles t ON t.id = f.media_title_id',
            'DROP TABLE plexmatch_files_v220',
        ] as $sql) {
            /* sql-identifier: literals of this class and CurrentSchema's own DDL */
            if ($db->exec($sql) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return self::failure('Could not rebuild plexmatch_files: ' . $error);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return self::failure('Could not commit transaction: ' . $error);
        }

        return Result::success('Folders of .plexmatch files added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    private static function failure(string $message): Result
    {
        return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
    }
}
