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
 * v149 to v150: stores when each title and each file joined the library by its sources.
 *
 * `media_titles` gains `added_at`, and `media_file_server_added_dates` holds the media
 * servers' date for a file. The step fills both from the rows already stored, and the
 * triggers it creates keep them current after. A rerun fills them again to the same values.
 */
final class V150AddedDates implements MigrationStep
{
    /** Fills every title's date from its media manager and media server rows. */
    private const string TITLE_FILL = "UPDATE media_titles SET added_at = (
        SELECT MIN(CAST(strftime('%s', added) AS INTEGER)) FROM (
            SELECT remote_added_at AS added FROM mediamanager_titles
             WHERE media_title_id = media_titles.id AND remote_added_at >= '1990-01-01'
            UNION ALL
            SELECT remote_added_at FROM mediaserver_titles
             WHERE media_title_id = media_titles.id AND remote_added_at >= '1990-01-01'
        ))";

    /** Fills every file's media server date. */
    private const string FILE_FILL = "INSERT INTO media_file_server_added_dates (media_file_id, added_at)
        SELECT media_file_id, MIN(CAST(strftime('%s', remote_added_at) AS INTEGER)) FROM mediaserver_files
         WHERE remote_added_at >= '1990-01-01'
         GROUP BY media_file_id HAVING MIN(CAST(strftime('%s', remote_added_at) AS INTEGER)) IS NOT NULL";

    public function targetVersion(): int
    {
        return 150;
    }

    public function describe(): string
    {
        return 'Storing when each title and file joined the library';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin the added dates migration: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $error = $this->applyInTransaction($db, $ddl);
        if ($error !== null) {
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not store the added dates: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit the added dates migration: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Title and file added dates are stored.')->withCategory(LogCategory::forClass(self::class));
    }

    /** The error that stopped the step, or null when every statement ran. */
    private function applyInTransaction(SqliteConnection $db, SchemaDdlOperations $ddl): ?string
    {
        $ddl->addColumnIfMissing('media_titles', 'added_at', 'INTEGER');
        if (!$ddl->columnExists('media_titles', 'added_at')) {
            return 'media_titles.added_at is missing: ' . $db->lastErrorMsg();
        }

        $statements = [
            ...self::statements(),
            self::TITLE_FILL,
            'DELETE FROM media_file_server_added_dates',
            self::FILE_FILL,
        ];
        foreach ($statements as $sql) {
            /* sql-identifier: statements() and the fills are literal SQL */
            if ($db->exec($sql) === false) {
                return $db->lastErrorMsg();
            }
        }

        return null;
    }

    /**
     * The index, the side table and the triggers as this version made them. They are frozen
     * here rather than read from {@see CurrentSchema::addedDateStatements()}, because the
     * current title triggers also read the file chain, and the steps between this one and
     * {@see V327TitleAddedDatesFromFiles} rebuild `media_items`, which SQLite refuses while a
     * trigger names it. {@see V327TitleAddedDatesFromFiles} replaces the title triggers.
     *
     * @return list<string>
     */
    private static function statements(): array
    {
        $since = "'1990-01-01'";
        $titleRecompute = static fn(string $id): string => "UPDATE media_titles SET added_at = (
            SELECT MIN(CAST(strftime('%s', added) AS INTEGER)) FROM (
                SELECT remote_added_at AS added FROM mediamanager_titles WHERE media_title_id = {$id} AND remote_added_at >= {$since}
                UNION ALL
                SELECT remote_added_at FROM mediaserver_titles WHERE media_title_id = {$id} AND remote_added_at >= {$since}
            )) WHERE id = {$id};";
        $fileRecompute = static fn(string $id): string => "DELETE FROM media_file_server_added_dates WHERE media_file_id = {$id};
        INSERT INTO media_file_server_added_dates (media_file_id, added_at)
        SELECT media_file_id, MIN(CAST(strftime('%s', remote_added_at) AS INTEGER)) FROM mediaserver_files
         WHERE media_file_id = {$id} AND remote_added_at >= {$since}
         GROUP BY media_file_id HAVING MIN(CAST(strftime('%s', remote_added_at) AS INTEGER)) IS NOT NULL;";

        $statements = [
            'CREATE INDEX IF NOT EXISTS idx_media_titles_added_at ON media_titles(added_at)',
            'CREATE TABLE IF NOT EXISTS media_file_server_added_dates (
                media_file_id INTEGER PRIMARY KEY,
                added_at INTEGER NOT NULL,
                FOREIGN KEY (media_file_id) REFERENCES media_files(id)
            )',
            'CREATE INDEX IF NOT EXISTS idx_media_file_server_added_dates_added_at ON media_file_server_added_dates(added_at)',
            "CREATE TRIGGER IF NOT EXISTS mediaserver_files_added_inserted
    AFTER INSERT ON mediaserver_files
    WHEN NEW.remote_added_at >= {$since} AND strftime('%s', NEW.remote_added_at) IS NOT NULL
    BEGIN
        INSERT INTO media_file_server_added_dates (media_file_id, added_at)
        VALUES (NEW.media_file_id, CAST(strftime('%s', NEW.remote_added_at) AS INTEGER))
        ON CONFLICT(media_file_id) DO UPDATE SET added_at = MIN(added_at, excluded.added_at);
    END",
            "CREATE TRIGGER IF NOT EXISTS mediaserver_files_added_updated
    AFTER UPDATE OF media_file_id, remote_added_at ON mediaserver_files
    WHEN OLD.media_file_id IS NOT NEW.media_file_id OR OLD.remote_added_at IS NOT NEW.remote_added_at
    BEGIN
        " . $fileRecompute('OLD.media_file_id') . "
        " . $fileRecompute('NEW.media_file_id') . "
    END",
            "CREATE TRIGGER IF NOT EXISTS mediaserver_files_added_deleted
    AFTER DELETE ON mediaserver_files
    WHEN OLD.remote_added_at >= {$since}
    BEGIN
        " . $fileRecompute('OLD.media_file_id') . "
    END",
        ];
        foreach (['mediamanager_titles', 'mediaserver_titles'] as $table) {
            $statements[] = "CREATE TRIGGER IF NOT EXISTS {$table}_added_inserted
    AFTER INSERT ON {$table}
    WHEN NEW.remote_added_at >= {$since}
    BEGIN
        " . $titleRecompute('NEW.media_title_id') . "
    END";
            $statements[] = "CREATE TRIGGER IF NOT EXISTS {$table}_added_updated
    AFTER UPDATE OF media_title_id, remote_added_at ON {$table}
    WHEN OLD.media_title_id IS NOT NEW.media_title_id OR OLD.remote_added_at IS NOT NEW.remote_added_at
    BEGIN
        " . $titleRecompute('OLD.media_title_id') . "
        " . $titleRecompute('NEW.media_title_id') . "
    END";
            $statements[] = "CREATE TRIGGER IF NOT EXISTS {$table}_added_deleted
    AFTER DELETE ON {$table}
    WHEN OLD.remote_added_at >= {$since}
    BEGIN
        " . $titleRecompute('OLD.media_title_id') . "
    END";
        }

        return $statements;
    }
}
