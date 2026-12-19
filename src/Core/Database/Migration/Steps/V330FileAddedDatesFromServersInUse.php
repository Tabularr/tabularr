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
 * title's date already does, and a save that turns a connection on or off records only the
 * connection, whose titles a later run owes a merge.
 *
 * The step replaces the triggers that keep `media_file_server_added_dates` with the ones
 * {@see CurrentSchema::currentAddedDateStatements()} makes, which read only a connection in use,
 * makes `connection_owed_file_dates`, and records there every media server connection
 * that is off or deleted and holds file rows. The step dates no file itself, because a server
 * can hold half a million file rows: Rebuild Title Metadata dates the files of each recorded
 * connection again in small batches, which the background runner starts within a minute of the
 * update, see {@see \App\Tasks\System\ConnectionUseOwedDuty}.
 *
 * The step also makes `connection_owed_title_merges`, where such a save records the connection
 * rather than owing the merge of every title it holds inside its own transaction, which took over
 * 5 seconds for a media server on a large library. It records no connection there, because a
 * connection changed before the update already owed its titles in `media_title_owed_merges`. One
 * transaction covers the step, so a failure changes nothing, and a second run records the same
 * connections again.
 */
final class V330FileAddedDatesFromServersInUse implements MigrationStep
{
    /**
     * The connections turned on or off whose titles a merge has not yet been owed for, as the step
     * made the table. V363OwedTablesIntoTheLedger moves its rows into the owed work ledger and drops it.
     */
    private const string CONNECTION_OWED_TITLE_MERGES_DDL = 'CREATE TABLE IF NOT EXISTS connection_owed_title_merges (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_id INTEGER NOT NULL UNIQUE
            )';

    /**
     * The place each media server connection's files are dated again from, and the trigger that
     * records a connection there, as the step made them. V363OwedTablesIntoTheLedger moves the rows
     * into the owed work ledger, drops the table, and makes the trigger write the ledger.
     */
    private const array OWED_FILE_DATES = [
        'CREATE TABLE IF NOT EXISTS connection_owed_file_dates (
                connection_id INTEGER PRIMARY KEY,
                after_file_id INTEGER NOT NULL DEFAULT 0
            )',
        'DROP TRIGGER IF EXISTS connections_file_added_in_use',
    ];

    public function targetVersion(): int
    {
        return 330;
    }

    public function describe(): string
    {
        return 'Dating each file only by the media servers whose connections are in use, and recording a connection turned on or off for a later merge of its titles';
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
            ...self::OWED_FILE_DATES,
            "CREATE TRIGGER IF NOT EXISTS connections_file_added_in_use
    AFTER UPDATE OF enabled, deleted_at ON connections
    WHEN " . ConnectionInUseSql::row('OLD') . ' IS NOT ' . ConnectionInUseSql::row('NEW') . "
    BEGIN
        INSERT INTO connection_owed_file_dates (connection_id, after_file_id)
        SELECT NEW.id, 0 WHERE EXISTS (SELECT 1 FROM mediaserver_files WHERE connection_id = NEW.id)
        ON CONFLICT(connection_id) DO UPDATE SET after_file_id = 0;
    END",
            'INSERT INTO connection_owed_file_dates (connection_id, after_file_id)
             SELECT c.id, 0 FROM connections c
              WHERE NOT ' . ConnectionInUseSql::row('c') . '
                AND EXISTS (SELECT 1 FROM mediaserver_files WHERE connection_id = c.id)
             ON CONFLICT(connection_id) DO UPDATE SET after_file_id = 0',
            self::CONNECTION_OWED_TITLE_MERGES_DDL,
        ];
        foreach ($statements as $sql) {
            /* sql-identifier: the trigger names, currentAddedDateStatements(), ConnectionInUseSql::row() and the table's DDL are literal SQL */
            if ($db->exec($sql) === false) {
                return $db->lastErrorMsg();
            }
        }

        return null;
    }
}
