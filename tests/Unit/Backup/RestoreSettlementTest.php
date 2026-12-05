<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Backup\RestoreSettlement;
use App\Core\Database\Schema\MediaChangeJournal;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use App\Core\Utils\Cast;
use App\Tasks\Execution\Models\JobLifecycle;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class RestoreSettlementTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testEveryRunThatHasNotFinishedEndsAsCanceledWithTheReason(): void
    {
        $path = $this->backupWithJobs([
            1 => 'queued', 2 => 'starting', 3 => 'running', 4 => 'cancel_requested', 5 => 'paused_by_an_older_build',
            6 => 'completed', 7 => 'completed_with_errors', 8 => 'failed', 9 => 'canceled',
        ]);

        $settled = RestoreSettlement::settle($path, []);

        self::assertTrue($settled->isSuccess(), $settled->getMessage());
        self::assertSame(1, $settled->getValue(), 'Only the run that waited in the queue is counted.');
        $rows = $this->jobs($path);
        foreach ([1, 2, 3, 4, 5] as $id) {
            self::assertSame(JobLifecycle::Canceled->value, $rows[$id]['status'], 'Run ' . $id);
            self::assertSame(RestoreSettlement::REASON, $rows[$id]['error_message'], 'Run ' . $id);
            self::assertNotNull($rows[$id]['canceled_at'], 'Run ' . $id);
            self::assertNotNull($rows[$id]['finished_at'], 'Run ' . $id);
            self::assertNull($rows[$id]['current_media_file_id'], 'Run ' . $id);
        }
        foreach ([6 => 'completed', 7 => 'completed_with_errors', 8 => 'failed', 9 => 'canceled'] as $id => $status) {
            self::assertSame($status, $rows[$id]['status']);
            self::assertSame('earlier message', $rows[$id]['error_message']);
        }
        self::assertSame(0, Cast::toInt($this->read($path, 'SELECT COUNT(*) FROM job_path_locks')), 'No path stays locked by an ended run.');
    }

    public function testABackupAtAnOlderShapeEndsItsRunsWithTheColumnsItHas(): void
    {
        $path = $this->createTemporaryDirectory('settle-old') . '/old.db';
        $db = new SqliteConnection($path);
        $db->exec("CREATE TABLE jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, task_key TEXT, status TEXT NOT NULL DEFAULT 'queued', error_message TEXT)");
        $db->exec("INSERT INTO jobs (task_key, status) VALUES ('move-to-trash', 'queued')");
        $db->close();

        $settled = RestoreSettlement::settle($path, ['jobs' => 30]);

        self::assertTrue($settled->isSuccess(), $settled->getMessage());
        self::assertSame('canceled', $this->read($path, 'SELECT status FROM jobs WHERE id = 1'));
        self::assertSame(30, Cast::toInt($this->read($path, "SELECT seq FROM sqlite_sequence WHERE name = 'jobs'")));
    }

    public function testADatabaseWithoutRunsIsSettledWithoutError(): void
    {
        $path = $this->createTemporaryDirectory('settle-none') . '/none.db';
        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY AUTOINCREMENT)');
        $db->close();

        $settled = RestoreSettlement::settle($path, ['media_files' => 12]);

        self::assertTrue($settled->isSuccess(), $settled->getMessage());
        self::assertSame(0, $settled->getValue());
        self::assertSame(12, Cast::toInt($this->read($path, "SELECT seq FROM sqlite_sequence WHERE name = 'media_files'")));
    }

    /** The restored file's change journal gets a new token, so no Folder view kept of the replaced database is read. */
    public function testTheChangeJournalGetsANewToken(): void
    {
        $path = $this->createTemporaryDirectory('settle-journal') . '/journal.db';
        $db = new SqliteConnection($path);
        foreach (MediaChangeJournal::statements([]) as $sql) {
            $db->exec($sql);
        }
        $db->close();
        $before = $this->read($path, 'SELECT token FROM media_change_marks');

        $settled = RestoreSettlement::settle($path, []);

        self::assertTrue($settled->isSuccess(), $settled->getMessage());
        self::assertIsString($before);
        self::assertNotSame($before, $this->read($path, 'SELECT token FROM media_change_marks'));
    }

    /**
     * A stored count names the change counts it was read at. The backup holds the counts of the
     * day it was made, so without a jump a few writes after the restore reach a count the
     * replaced database already reached, and runtime.db's count of that moment is read as current.
     */
    public function testTheChangeCountsRiseAboveEveryCountTheReplacedDatabaseReached(): void
    {
        $path = $this->createTemporaryDirectory('settle-counts') . '/counts.db';
        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE app_table_changes (name TEXT PRIMARY KEY, changes INTEGER NOT NULL DEFAULT 0, columns TEXT)');
        $db->exec("INSERT INTO app_table_changes (name, changes) VALUES ('media_titles', 100), ('media_title_move_pairs', 40)");
        $db->close();
        // The replaced database took five more writes to each table after the backup was made.
        $replaced = ['media_titles' => 105, 'media_title_move_pairs' => 45];

        $settled = RestoreSettlement::settle($path, []);
        self::assertTrue($settled->isSuccess(), $settled->getMessage());

        foreach ($replaced as $table => $reached) {
            $restored = Cast::toInt($this->read($path, "SELECT changes FROM app_table_changes WHERE name = '$table'"));
            self::assertGreaterThan($reached + 1_000_000, $restored, $table . ' could reach a count the replaced database reached.');
        }
    }

    /**
     * A stored Posters set holds while the files' stamp, the sum of the library generations and
     * the newest file id, stands. Every library of the restored file, the one with no generation
     * yet among them, and the files outside every library rise past any stamp the replaced
     * database could have reached.
     */
    public function testEveryLibraryGenerationRisesAboveEveryStampTheReplacedDatabaseReached(): void
    {
        $path = $this->createTemporaryDirectory('settle-generations') . '/generations.db';
        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE libraries (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        $db->exec("INSERT INTO libraries (id, name) VALUES (1, 'Movies'), (2, 'Music')");
        $db->exec('CREATE TABLE library_file_generations (library_id INTEGER PRIMARY KEY, generation INTEGER NOT NULL)');
        $db->exec('INSERT INTO library_file_generations (library_id, generation) VALUES (1, 40)');
        $db->close();

        $settled = RestoreSettlement::settle($path, []);
        self::assertTrue($settled->isSuccess(), $settled->getMessage());

        foreach ([0 => 0, 1 => 40, 2 => 0] as $library => $before) {
            $after = Cast::toInt($this->read($path, 'SELECT generation FROM library_file_generations WHERE library_id = ' . $library));
            self::assertGreaterThanOrEqual($before + 1_000_000_000_000, $after, 'Library ' . $library . ' could keep a stamp the replaced database reached.');
        }
    }

    public function testABackupWithoutChangeCountsIsSettledWithoutError(): void
    {
        $path = $this->createTemporaryDirectory('settle-no-counts') . '/no-counts.db';
        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY AUTOINCREMENT)');
        $db->close();

        self::assertTrue(RestoreSettlement::settle($path, [])->isSuccess());
    }

    public function testTheFloorsOfTheFilesAreTheHigherOfTheOutgoingSequencesAndTheRuntimeIds(): void
    {
        $dir = $this->createTemporaryDirectory('settle-floors');
        $outgoing = new SqliteConnection($dir . '/tabularr.db');
        $outgoing->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY AUTOINCREMENT)');
        $outgoing->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY AUTOINCREMENT)');
        $outgoing->exec('INSERT INTO jobs (id) VALUES (70)');
        $outgoing->exec('INSERT INTO media_files (id) VALUES (500)');
        $outgoing->close();
        $runtime = new SqliteConnection($dir . '/runtime.db');
        $runtime->exec('CREATE TABLE job_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL)');
        $runtime->exec('CREATE TABLE job_listed_files (job_id INTEGER NOT NULL, seq INTEGER NOT NULL, media_file_id INTEGER NOT NULL)');
        $runtime->exec('INSERT INTO job_logs (job_id) VALUES (95)');
        $runtime->exec('INSERT INTO job_listed_files (job_id, seq, media_file_id) VALUES (3, 1, 450)');
        $runtime->close();

        $floors = RestoreSettlement::floorsOfFiles($dir . '/tabularr.db', $dir . '/runtime.db');

        self::assertTrue($floors->isSuccess(), $floors->getMessage());
        $value = $floors->getValue();
        ksort($value);
        self::assertSame(['jobs' => 95, 'media_files' => 500], $value);
    }

    public function testADamagedOutgoingDatabaseLeavesTheRuntimeIds(): void
    {
        $dir = $this->createTemporaryDirectory('settle-damaged');
        file_put_contents($dir . '/tabularr.db', str_repeat('not a database ', 400));
        $runtime = new SqliteConnection($dir . '/runtime.db');
        $runtime->exec('CREATE TABLE job_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL)');
        $runtime->exec('INSERT INTO job_logs (job_id) VALUES (41)');
        $runtime->close();

        $floors = RestoreSettlement::floorsOfFiles($dir . '/tabularr.db', $dir . '/runtime.db');

        self::assertTrue($floors->isSuccess(), $floors->getMessage());
        self::assertSame(['jobs' => 41], $floors->getValue());
    }

    public function testAParkedRestoreRisesAboveTheIdsGivenOutWhileItWaited(): void
    {
        $dir = $this->createTemporaryDirectory('settle-parked');
        $dbPath = $dir . '/tabularr.db';
        $live = new SqliteConnection($dbPath);
        $live->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT)');
        $live->exec("INSERT INTO jobs (id, status) VALUES (120, 'completed')");
        $live->close();
        $parked = new SqliteConnection(SqliteFileSwap::pendingPath($dbPath));
        $parked->exec("CREATE TABLE jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT NOT NULL DEFAULT 'queued')");
        $parked->exec("INSERT INTO jobs (id, status) VALUES (90, 'queued')");
        $parked->close();

        $settled = RestoreSettlement::settleParked($dbPath, $dir . '/runtime.db');

        self::assertTrue($settled->isSuccess(), $settled->getMessage());
        $pending = SqliteFileSwap::pendingPath($dbPath);
        self::assertSame(120, Cast::toInt($this->read($pending, "SELECT seq FROM sqlite_sequence WHERE name = 'jobs'")));
        self::assertSame('canceled', $this->read($pending, 'SELECT status FROM jobs WHERE id = 90'), 'A file parked by an older build has its runs ended here.');
    }

    public function testAFileThatCannotBeWrittenIsAFailureAndStaysAsItWas(): void
    {
        $path = $this->backupWithJobs([1 => 'queued']);
        $holder = new SqliteConnection($path);
        $holder->exec('BEGIN IMMEDIATE');

        try {
            $settled = RestoreSettlement::settle($path, ['jobs' => 9]);
        } finally {
            $holder->exec('ROLLBACK');
            $holder->close();
        }

        self::assertTrue($settled->isFailure());
        self::assertSame('queued', $this->read($path, 'SELECT status FROM jobs WHERE id = 1'));
    }

    /** @param array<int, string> $statuses */
    private function backupWithJobs(array $statuses): string
    {
        $path = $this->createTemporaryDirectory('settle') . '/backup.db';
        $db = new SqliteConnection($path);
        $db->exec("CREATE TABLE jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT, task_key TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'queued',
            error_message TEXT, cancel_requested_at TEXT, canceled_at TEXT, finished_at TEXT,
            current_media_file_id INTEGER, updated_at TEXT
        )");
        $db->exec('CREATE TABLE job_path_locks (path TEXT NOT NULL PRIMARY KEY, job_id INTEGER NOT NULL)');
        foreach ($statuses as $id => $status) {
            $finished = JobLifecycle::isUnfinishedStatus($status) || $status === 'paused_by_an_older_build' ? 'NULL' : "'2026-10-01 10:00:00'";
            $db->exec("INSERT INTO jobs (id, task_key, status, error_message, finished_at, current_media_file_id)
                VALUES ($id, 'move-to-trash', '$status', 'earlier message', $finished, 33)");
            $db->exec("INSERT INTO job_path_locks (path, job_id) VALUES ('/media/film-$id.mkv', $id)");
        }
        $db->close();

        return $path;
    }

    /** @return array<int, array<string, mixed>> */
    private function jobs(string $path): array
    {
        $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        $rows = $db->query('SELECT * FROM jobs');
        self::assertNotFalse($rows);
        $jobs = [];
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $jobs[Cast::toInt($row['id'] ?? 0)] = $row;
        }
        $rows->finalize();
        $db->close();

        return $jobs;
    }

    private function read(string $path, string $sql): mixed
    {
        $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        try {
            return $db->querySingle($sql);
        } finally {
            $db->close();
        }
    }
}
