<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

/**
 * A file's File Added date counts only the media servers whose connections are in use, as a
 * title's date already does.
 *
 * The step replaces the triggers that keep `media_file_server_added_dates` with the ones
 * {@see CurrentSchema::currentAddedDateStatements()} makes, which read only a connection in use,
 * makes `media_file_server_added_dates_owed`, and records there every media server connection
 * that is off or deleted and holds file rows. The step dates no file itself, because a server
 * can hold half a million file rows: Rebuild Title Metadata dates the files of each recorded
 * connection again in small batches, which the background runner starts within a minute of the
 * update, see {@see \App\Tasks\System\FileAddedDatesOwedDuty}. One transaction covers the
 * step, so a failure changes nothing, and a second run records the same connections again.
 */
final class V328FileAddedDatesFromServersInUse implements MigrationStep
{
    public function targetVersion(): int
    {
        return 328;
    }

    public function describe(): string
    {
        return 'Dating each file only by the media servers whose connections are in use';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin dating files by the media servers in use: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $error = $this->applyInTransaction($db);
        if ($error !== null) {
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not date files by the media servers in use: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit dating files by the media servers in use: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Files are dated by the media servers in use.')->withCategory(LogCategory::forClass(self::class));
    }

    /** The error that stopped the step, or null when every statement ran. */
    private function applyInTransaction(SqliteConnection $db): ?string
    {
        $statements = [];
        foreach (CurrentSchema::FILE_ADDED_DATE_TRIGGERS as $trigger) {
            $statements[] = "DROP TRIGGER IF EXISTS {$trigger}";
        }
        $statements = [
            ...$statements,
            ...CurrentSchema::currentAddedDateStatements(),
            'INSERT INTO media_file_server_added_dates_owed (connection_id, after_file_id)
             SELECT c.id, 0 FROM connections c
              WHERE NOT ' . ConnectionInUseSql::row('c') . '
                AND EXISTS (SELECT 1 FROM mediaserver_files WHERE connection_id = c.id)
             ON CONFLICT(connection_id) DO UPDATE SET after_file_id = 0',
        ];
        foreach ($statements as $sql) {
            /* sql-identifier: the trigger names, currentAddedDateStatements() and ConnectionInUseSql::row() are literal SQL */
            if ($db->exec($sql) === false) {
                return $db->lastErrorMsg();
            }
        }

        return null;
    }
}
