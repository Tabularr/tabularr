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
 * triggers {@see CurrentSchema::addedDateStatements()} creates keep them current after. A
 * rerun fills them again to the same values.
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
            ...CurrentSchema::addedDateStatements(),
            self::TITLE_FILL,
            'DELETE FROM media_file_server_added_dates',
            self::FILE_FILL,
        ];
        foreach ($statements as $sql) {
            /* sql-identifier: addedDateStatements() and the fills are literal SQL */
            if ($db->exec($sql) === false) {
                return $db->lastErrorMsg();
            }
        }

        return null;
    }
}
