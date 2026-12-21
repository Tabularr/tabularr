<?php

declare(strict_types=1);

namespace App\Backup;

use App\Core\Database\IdSequenceFloor;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\MediaChangeJournal;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Tasks\Execution\Models\JobLifecycle;

/**
 * Settles a database file that is about to replace the live one, before anything can read it.
 *
 * The `jobs` table comes back with a backup, so every run that waited when the backup was made
 * would wait again, and the runner starts it within seconds: a Move to Trash of last month on
 * today's files. Each run the file holds that has not finished ends as canceled, with
 * {@see REASON}, and the path locks of those runs go with them. A person who wants one again
 * starts it again.
 *
 * The file's id sequences are raised as {@see IdSequenceFloor} says, so no id the replaced
 * database or runtime.db already gave out is issued again.
 *
 * The file's change journal gets a new token, because the files it brings back differ from the
 * replaced database's with no journal row for any of them, so every Folder view runtime.db keeps
 * of the replaced database is built again rather than read, see {@see MediaChangeJournal}. Its
 * change counts move past every count the replaced database reached, so no count runtime.db stored
 * of the replaced database is read as current, see {@see TableChangeCounts::JUMP_AFTER_RESTORE}. Its
 * library generations move the same way, so no set stored under the stamp of the replaced
 * database's files is read as current, see {@see jumpGenerations()}.
 *
 * It works on the file and takes no service, because the start that lands a parked restore runs
 * it before the app has opened its database. Every way a backup lands calls it: Settings →
 * Backups and the API, the restore parked for the next start, the recovery page, and
 * bin/restore-backup.php. docs/DATABASE_RESTORE.md "Waiting tasks end with the restore" has why.
 */
final class RestoreSettlement
{
    /** What a run that waited in the backup says once the restore ended it. */
    public const string REASON = 'The backup was restored.';

    private function __construct() {}

    /**
     * Ends every unfinished run in the file at `$incomingPath` and raises its sequences to
     * `$floors`, in one transaction.
     *
     * @param array<string, int> $floors By table, as {@see floorsOf()} answers them.
     * @return Result<int> How many of them waited in the queue. A failure leaves the file as it was.
     */
    public static function settle(string $incomingPath, array $floors): Result
    {
        try {
            $db = new SqliteConnection($incomingPath, SQLITE3_OPEN_READWRITE);
        } catch (\Exception $e) {
            return Result::fileSystemFailure('The restored database could not be opened to end its waiting tasks: ' . $e->getMessage())
                ->withCategory(LogCategory::forClass(self::class));
        }

        try {
            if (!$db->exec('BEGIN IMMEDIATE')) {
                return self::failure($db, 'Could not begin settling the restored database');
            }
            $ended = self::endUnfinishedRuns($db);
            if ($ended->isFailure()) {
                $db->exec('ROLLBACK');

                return $ended;
            }
            $raised = IdSequenceFloor::raise($db, $floors);
            if ($raised->isFailure()) {
                $db->exec('ROLLBACK');

                return $raised;
            }
            // A backup from before the journal has none, and gets a token of its own when the
            // update creates it.
            if (isset(self::columns($db, 'media_change_marks')['token']) && !$db->exec(MediaChangeJournal::RENEW_TOKEN)) {
                $failure = self::failure($db, 'Could not give the change journal of the restored database a new token');
                $db->exec('ROLLBACK');

                return $failure;
            }
            // A stored count names the change counts it was read at, and the backup's counts are
            // ones the replaced database already passed. A backup from before the counts has none,
            // and gets counts of their own when the update creates them.
            if (isset(self::columns($db, 'app_table_changes')['changes']) && !$db->exec(TableChangeCounts::JUMP_AFTER_RESTORE)) {
                $failure = self::failure($db, 'Could not move the change counts of the restored database');
                $db->exec('ROLLBACK');

                return $failure;
            }
            // A stored set of the Posters view, a Folder view's set, and a prepared sort each hold
            // while the files' stamp stands, and the backup can reach a stamp the replaced database
            // stored one under with other files.
            if (isset(self::columns($db, 'library_file_generations')['generation']) && !self::jumpGenerations($db)) {
                $failure = self::failure($db, 'Could not move the library generations of the restored database');
                $db->exec('ROLLBACK');

                return $failure;
            }
            if (!$db->exec('COMMIT')) {
                $failure = self::failure($db, 'Could not commit the settled restored database');
                $db->exec('ROLLBACK');

                return $failure;
            }

            return Result::successWithInt(
                $ended->getValue(),
                'Ended ' . CountFormatter::withNoun($ended->getValue(), 'waiting task run', 'waiting task runs') . ' and raised ' . CountFormatter::withNoun(count($raised->getValue()), 'sequence', 'sequences') . ' in the restored database.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        } finally {
            $db->close();
        }
    }

    /**
     * Raises the sequences of a restore parked for this start, against what the database it
     * replaces and runtime.db hold now. Its runs were ended when it was parked.
     *
     * The start calls it once the outgoing database is backed up and nothing else holds it, so
     * the jobs made while the restore waited are counted too.
     *
     * @return Result<int>
     */
    public static function settleParked(string $dbPath, string $runtimePath): Result
    {
        $floors = self::floorsOfFiles($dbPath, $runtimePath);
        if ($floors->isFailure()) {
            return $floors;
        }

        return self::settle(SqliteFileSwap::pendingPath($dbPath), $floors->getValue());
    }

    /**
     * The floors a live connection gives: its own sequences and the highest ids of the runtime
     * schema attached to it. A connection with no runtime schema attached gives its sequences.
     *
     * @return Result<array<string, int>>
     */
    public static function floorsOf(SqliteConnection $live, string $runtimeSchema = RuntimeDatabase::SCHEMA_ALIAS): Result
    {
        $sequences = IdSequenceFloor::sequences($live);
        if ($sequences->isFailure()) {
            return $sequences;
        }
        if (!self::isAttached($live, $runtimeSchema)) {
            return $sequences;
        }
        $ceilings = IdSequenceFloor::runtimeCeilings($live, $runtimeSchema);
        if ($ceilings->isFailure()) {
            return $ceilings;
        }

        return Result::successWithArray(
            IdSequenceFloor::highest($sequences->getValue(), $ceilings->getValue()),
            'Read the ID floors of the live database.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The floors read from the files: runtime.db's highest ids, and the sequences of the
     * database at `$outgoingPath` when it can be read. A missing or damaged outgoing database
     * gives none, and a missing runtime.db none either.
     *
     * @return Result<array<string, int>>
     */
    public static function floorsOfFiles(string $outgoingPath, string $runtimePath): Result
    {
        // A database the recovery page replaces may not open, and the runtime ids still count.
        $read = self::outgoingSequences($outgoingPath);
        $outgoing = $read->isSuccess() ? $read->getValue() : [];

        $runtime = [];
        if (is_file($runtimePath) && (int) @filesize($runtimePath) > 0) {
            try {
                $db = new SqliteConnection($runtimePath, SQLITE3_OPEN_READONLY);
            } catch (\Exception $e) {
                return Result::fileSystemFailure('runtime.db could not be opened to read its ids: ' . $e->getMessage())
                    ->withCategory(LogCategory::forClass(self::class));
            }
            try {
                $read = IdSequenceFloor::runtimeCeilings($db, 'main');
                if ($read->isFailure()) {
                    return $read;
                }
                $runtime = $read->getValue();
            } finally {
                $db->close();
            }
        }

        return Result::successWithArray(
            IdSequenceFloor::highest($outgoing, $runtime),
            'Read the ID floors of the database files.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What a restore's report says about the runs it ended.
     *
     * @return list<string>
     */
    public static function endedRunsNotes(int $ended): array
    {
        return match (true) {
            $ended < 1   => [],
            $ended === 1 => ['1 task that waited in the backup was canceled. Run it again if you still want it.'],
            default      => [$ended . ' tasks that waited in the backup were canceled. Run them again if you still want them.'],
        };
    }

    /**
     * The sequences of the database at `$path`, none for a missing or empty file.
     *
     * @return Result<array<string, int>>
     */
    private static function outgoingSequences(string $path): Result
    {
        if (!is_file($path) || (int) @filesize($path) === 0) {
            return Result::successWithArray([], 'No database to read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        try {
            $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        } catch (\Exception $e) {
            return Result::fileSystemFailure('The database being replaced could not be opened: ' . $e->getMessage(), LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        try {
            return IdSequenceFloor::sequences($db);
        } catch (\Exception $e) {
            return Result::databaseFailure('The database being replaced could not be read: ' . $e->getMessage(), LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        } finally {
            $db->close();
        }
    }

    /** @return Result<int> */
    private static function endUnfinishedRuns(SqliteConnection $db): Result
    {
        $columns = self::columns($db, 'jobs');
        if ($columns === []) {
            return Result::successWithInt(0, 'The restored database has no runs.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // A backup at an older schema lacks some of these, and every one it has is set.
        $sets = ["status = 'canceled'"];
        foreach ([
            'error_message'         => ':reason',
            'cancel_requested_at'   => 'COALESCE(cancel_requested_at, CURRENT_TIMESTAMP)',
            'canceled_at'           => 'COALESCE(canceled_at, CURRENT_TIMESTAMP)',
            'finished_at'           => 'COALESCE(finished_at, CURRENT_TIMESTAMP)',
            'current_media_file_id' => 'NULL',
            'updated_at'            => 'CURRENT_TIMESTAMP',
        ] as $column => $value) {
            if (isset($columns[$column])) {
                $sets[] = $column . ' = ' . $value;
            }
        }

        // The report counts the runs that waited in the queue. A run that was working when the
        // backup was made, the backup's own run among them, went on outside the backup and ends
        // without a word.
        $waiting = $db->querySingle("SELECT COUNT(*) FROM jobs WHERE status = 'queued'");
        if (!is_int($waiting)) {
            return self::failure($db, 'Could not count the waiting runs');
        }

        // Any status that is not a finished one ends, an older schema's own names included.
        /* sql-identifier: the column names are this method's literals, and the status list spells JobLifecycle's own cases */
        $statement = $db->prepare('UPDATE jobs SET ' . implode(', ', $sets) . ' WHERE status NOT IN (' . JobLifecycle::terminalSqlList() . ')');
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the end of the waiting runs: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }
        if (isset($columns['error_message'])) {
            $statement->bindValue(':reason', self::REASON, SQLITE3_TEXT);
        }
        $ran = $statement->execute() !== false;
        $statement->close();
        if (!$ran) {
            return self::failure($db, 'Could not end the waiting runs');
        }

        // A lock belongs to a run that is working, and none is now.
        if (self::columns($db, 'job_path_locks') !== [] && !$db->exec('DELETE FROM job_path_locks')) {
            return self::failure($db, 'Could not release the path locks of the ended runs');
        }

        return Result::successWithInt($waiting, 'Ended the unfinished runs.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Gives every library of the restored file a generation, and moves every generation up as
     * {@see TableChangeCounts::JUMP_AFTER_RESTORE} moves the change counts, so the stamp of every
     * scope of libraries, which {@see \App\Library\Libraries\FolderGroupCountCacheRepository::stamp()}
     * sums from them, is one no set stored of the replaced database names. A library a view names
     * after the restore is one of the restored file or one with an id no database gave out before,
     * because the id sequences were raised, so no scope is left out.
     */
    private static function jumpGenerations(SqliteConnection $db): bool
    {
        $libraries = self::columns($db, 'libraries') === [] ? true : $db->exec(
            'INSERT INTO library_file_generations (library_id, generation) SELECT id, 0 FROM libraries WHERE true ON CONFLICT(library_id) DO NOTHING',
        );

        return $libraries
            && $db->exec('INSERT INTO library_file_generations (library_id, generation) VALUES (0, 0) ON CONFLICT(library_id) DO NOTHING')
            && $db->exec('UPDATE library_file_generations SET generation = generation + 1000000000000 + abs(random() % 1000000000000)');
    }

    /** @return array<string, true> The columns of `$table`, none when it does not exist. */
    private static function columns(SqliteConnection $db, string $table): array
    {
        /* sql-identifier: the table is this class's literal */
        $rows = $db->query("PRAGMA table_info('" . $table . "')");
        if ($rows === false) {
            return [];
        }
        $columns = [];
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            if (is_string($row['name'] ?? null)) {
                $columns[$row['name']] = true;
            }
        }
        $rows->finalize();

        return $columns;
    }

    private static function isAttached(SqliteConnection $db, string $schema): bool
    {
        $rows = $db->query('PRAGMA database_list');
        if ($rows === false) {
            return false;
        }
        $found = false;
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $found = $found || ($row['name'] ?? null) === $schema;
        }
        $rows->finalize();

        return $found;
    }

    /** @return Result<never> */
    private static function failure(SqliteConnection $db, string $what): Result
    {
        return Result::databaseFailure($what . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
    }
}
