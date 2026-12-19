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
 * v362 to v363: the owed work of five tables of the main database moves into the owed work ledger
 * `scan_owed_work_items`, each table as a reason of its own, and the tables go with their indexes
 * and triggers, as docs/LIBRARY_SCAN_CONTRACT.md "The owed work ledger" says.
 *
 * The titles owed a merge, `media_title_owed_merges`, become rows of the reason `title-merge` whose
 * detail says whether data went. The connections whose titles are not yet owed a merge,
 * `connection_owed_title_merges`, become `connection-title-merges` rows, and the connections whose
 * files are not yet dated again, `connection_owed_file_dates`, `file-added-dates` rows whose detail
 * is the last file dated. The folders a media manager owes a moved title, `mediamanager_owed_paths`,
 * become `media-manager-path` rows of the connection and the title, with the item, the folder, and the
 * last send it did not take in the detail. The moves into the trash no ledger records yet,
 * `media_owed_trash_records`, become `trash-record` rows of the run, the file, and the trash path, in
 * the order they were written, with the rest in the detail. Two records of one move by one run, of one
 * file to one trash path, become one row.
 *
 * The trigger that records a media server connection turned on or off writes the ledger, and the three
 * that settle a trash record delete its ledger row, see {@see CurrentSchema::movedOwedWorkStatements()},
 * which also gives the ledger the index on the trash path and the index on a media manager's item that
 * the tables had. Every moved row takes one number of the ledger's sequence. One transaction covers the
 * step, so a failure changes nothing, and a second run finds no table left to move.
 */
final class V363OwedTablesIntoTheLedger implements MigrationStep
{
    /** The triggers of the tables before, which name a table the step drops or write one. */
    private const array OLD_TRIGGERS = [
        'media_owed_trash_records_settle_entry',
        'media_owed_trash_records_settle_entry_path',
        'media_owed_trash_records_settle_copy',
        'connections_file_added_in_use',
    ];

    /** Each moved table and the statement that moves its rows. */
    private const array MOVES = [
        'media_title_owed_merges' => "INSERT OR IGNORE INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
            SELECT 'title-merge', '', media_title_id, '', CAST(data_went AS TEXT), owed_at, %s FROM media_title_owed_merges ORDER BY media_title_id",
        'connection_owed_title_merges' => "INSERT OR IGNORE INTO scan_owed_work_items (reason, source, subject_id, subject_path, written_at, written_seq)
            SELECT 'connection-title-merges', '', connection_id, '', strftime('%%Y-%%m-%%d %%H:%%M:%%S', 'now'), %s FROM connection_owed_title_merges ORDER BY id",
        'connection_owed_file_dates' => "INSERT OR IGNORE INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
            SELECT 'file-added-dates', '', connection_id, '', CAST(after_file_id AS TEXT), strftime('%%Y-%%m-%%d %%H:%%M:%%S', 'now'), %s
              FROM connection_owed_file_dates ORDER BY connection_id",
        'mediamanager_owed_paths' => "INSERT OR IGNORE INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, attempts, written_at, written_seq)
            SELECT 'media-manager-path', CAST(connection_id AS TEXT), media_title_id, '',
                   json_object('remote_id', CAST(remote_id AS TEXT), 'from_path', from_path, 'attempted_at', attempted_at, 'last_error', last_error),
                   CASE WHEN attempted_at IS NULL THEN 0 ELSE 1 END, owed_at, %s
              FROM mediamanager_owed_paths ORDER BY connection_id, media_title_id",
        'media_owed_trash_records' => "INSERT OR IGNORE INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
            SELECT 'trash-record', CAST(job_id AS TEXT), media_file_id, trash_path,
                   json_object('source_path', source_path, 'anchor_path', anchor_path, 'role', role, 'original_path', original_path,
                               'held_title_path', held_title_path, 'task_key', task_key, 'owner_pid', owner_pid, 'owner_start', owner_start),
                   created_at, %s
              FROM media_owed_trash_records ORDER BY id",
    ];

    public function targetVersion(): int
    {
        return 363;
    }

    public function describe(): string
    {
        return 'Moving the owed merges, file dates, media manager folders, and trash records into the owed work ledger';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin moving the owed work into the ledger: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $error = $this->applyInTransaction($db);
        if ($error !== null) {
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not move the owed work into the ledger: ' . $error)->withCategory($category);
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not keep the owed work moved into the ledger: ' . $error)->withCategory($category);
        }

        return Result::success('The owed work is in the ledger.', LogLevel::Debug)->withCategory($category);
    }

    /** The error that stopped the step, or null when every statement ran. */
    private function applyInTransaction(SqliteConnection $db): ?string
    {
        $statements = array_map(static fn(string $trigger): string => 'DROP TRIGGER IF EXISTS ' . $trigger, self::OLD_TRIGGERS);
        $statements[] = "UPDATE scan_owed_sequences SET value = value + 1 WHERE name = 'scan_owed_work_items'";
        $sequence = "(SELECT value FROM scan_owed_sequences WHERE name = 'scan_owed_work_items')";
        foreach (self::MOVES as $table => $move) {
            /* sql-identifier: the table name is a key of MOVES */
            if ($db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '" . $table . "'") !== null) {
                $statements[] = sprintf($move, $sequence);
                $statements[] = 'DROP TABLE ' . $table;
            }
        }
        $statements = [...$statements, ...CurrentSchema::movedOwedWorkStatements()];
        foreach ($statements as $sql) {
            /* sql-identifier: the trigger and table names are the constants above, and the rest is literal SQL */
            if ($db->exec($sql) === false) {
                return $db->lastErrorMsg();
            }
        }

        return null;
    }
}
