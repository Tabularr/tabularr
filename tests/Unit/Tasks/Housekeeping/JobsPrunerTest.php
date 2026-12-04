<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Housekeeping;

use App\Config\AppSettingsRepository;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V83StagedOutputs;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteResultSet;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Tasks\Housekeeping\JobsPruner;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

final class JobsPrunerTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("CREATE TABLE jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT, task_key TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'queued', finished_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT
        )");
        $this->db->exec(\App\Core\Database\Schema\CurrentSchema::stagedOutputRejectionsDdl());
        $this->db->exec("CREATE TABLE job_path_locks (
            path TEXT NOT NULL PRIMARY KEY, job_id INTEGER NOT NULL, worker_pid INTEGER NOT NULL DEFAULT 0
        )");
        $this->db->exec(V83StagedOutputs::ddl());
        $this->db->exec('ALTER TABLE staged_outputs RENAME COLUMN task_id TO task_key');
        $this->db->exec("CREATE TABLE media_file_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT, media_file_id INTEGER NOT NULL, job_id INTEGER, kind TEXT NOT NULL
        )");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testDeletesOldFinishedJobsButKeepsRecentAndActive(): void
    {
        $this->insertJob(1, 'completed', gmdate('Y-m-d H:i:s', (int) strtotime('-100 days')));
        $this->insertJob(2, 'completed', gmdate('Y-m-d H:i:s', (int) strtotime('-10 days')));
        $this->insertJob(3, 'running', null); // active, never finished

        $result = $this->createPruner()->run();
        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue());
        self::assertSame(LogLevel::Info, $result->getLogLevel());
        self::assertSame('Pruned 1 jobs finished more than 90 days ago.', $result->getMessage());

        self::assertFalse($this->jobExists(1), 'old finished job pruned');
        self::assertTrue($this->jobExists(2), 'recent job kept');
        self::assertTrue($this->jobExists(3), 'active job kept');
    }

    /**
 * A job that ended without a finished_at must still age out.
 *
     * A progress emit carrying a terminal status would trip markFinished()'s
 * first-terminal-write-wins WHERE, so the column stayed NULL forever. Both
 * pruners keyed on `finished_at IS NOT NULL`, which made those rows. And
 * their task.job_logs, the bulkiest thing in tasks.db. Immortal. 180 of them
 * had accumulated on the reference library across Prune History and Logs,
 * Update Library Statistics and Back Up Database.
 */
    public function testPrunesTerminalJobsThatNeverRecordedAFinishedAt(): void
    {
        $old = gmdate('Y-m-d H:i:s', (int) strtotime('-100 days'));
        $recent = gmdate('Y-m-d H:i:s', (int) strtotime('-10 days'));

        $this->insertJob(1, 'completed', null, $old);
        $this->insertJob(2, 'failed', null, $old);
        $this->insertJob(3, 'canceled', null, $old);
        $this->insertJob(4, 'completed', null, $recent);

        $result = $this->createPruner()->run();
        self::assertTrue($result->isSuccess());
        self::assertSame(3, $result->getValue());

        self::assertFalse($this->jobExists(1), 'terminal completed job with no finished_at must age out');
        self::assertFalse($this->jobExists(2), 'terminal failed job with no finished_at must age out');
        self::assertFalse($this->jobExists(3), 'terminal canceled job with no finished_at must age out');
        self::assertTrue($this->jobExists(4), 'a recent one is still inside the retention window');
    }

    /**
 * The safety property of that repair: only TERMINAL rows may be aged by their
 * fallback timestamp. Queued/starting/running/cancel_requested jobs have a NULL
 * finished_at as a matter of course. Deleting one mid-run is exactly what the
 * original `finished_at IS NOT NULL` predicate existed to prevent, and an old
 * `updated_at` is normal for a long-running job that has not emitted lately.
 */
    public function testAnActiveJobIsNeverPrunedHoweverStaleItLooks(): void
    {
        $ancient = gmdate('Y-m-d H:i:s', (int) strtotime('-500 days'));

        $this->insertJob(1, 'queued', null, $ancient);
        $this->insertJob(2, 'starting', null, $ancient);
        $this->insertJob(3, 'running', null, $ancient);
        $this->insertJob(4, 'cancel_requested', null, $ancient);

        $result = $this->createPruner()->run();
        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue(), 'no active job may be pruned');
        self::assertSame(LogLevel::Debug, $result->getLogLevel());
        self::assertSame('Pruned 0 jobs finished more than 90 days ago.', $result->getMessage());

        foreach ([1, 2, 3, 4] as $id) {
            self::assertTrue($this->jobExists($id), 'active job ' . $id . ' must survive');
        }
    }

    /**
     * Staged output has no expiry, and Accept reads the staging run's options from its job,
     * so a job that still owns staged output outlives the age cutoff.
     */
    public function testAJobThatStillOwnsStagedOutputIsKeptAtAnyAge(): void
    {
        $old = gmdate('Y-m-d H:i:s', (int) strtotime('-400 days'));
        $this->insertJob(1, 'completed', $old);
        $this->insertJob(2, 'completed', $old);
        $this->db->exec("INSERT INTO staged_outputs (job_id, task_key, media_file_id, source_path, source_size, source_mtime, outputs_json, staged_at)
                         VALUES (1, '" . TaskKeys::of(SplitMultiEpisodeFile::class) . "', 5, '/tv/a.mkv', 1, 1, '[]', '" . $old . "')");

        $result = $this->createPruner()->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue());
        self::assertTrue($this->jobExists(1), 'the staging run is kept');
        self::assertFalse($this->jobExists(2));
    }

    /** A rejected output that can still return reads its run's options on Accept, so the run stays. */
    public function testAJobWhoseRejectedOutputCanReturnIsKept(): void
    {
        $old = gmdate('Y-m-d H:i:s', (int) strtotime('-400 days'));
        $this->insertJob(1, 'completed', $old);
        $this->insertJob(2, 'completed', $old);
        $this->db->exec("INSERT INTO staged_output_rejections (job_id, task_key, media_file_id, source_path, source_size, source_mtime, outputs_json, staged_at, rejected_at)
                         VALUES (1, 'split', 5, '/tv/a.mkv', 1, 1, '[]', '" . $old . "', '" . $old . "')");

        $result = $this->createPruner()->run();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($this->jobExists(1), 'the run of a returnable output is kept');
        self::assertFalse($this->jobExists(2));
    }

    public function testSweepsOrphanPathLocksOnly(): void
    {
        $this->insertJob(5, 'running', null);
        $this->insertPathLock('/live', 5);
        $this->insertPathLock('/orphan', 999); // no such job

        self::assertTrue($this->createPruner()->run()->isSuccess());

        self::assertTrue($this->pathLockExists('/live'), 'lock for a live job kept');
        self::assertFalse($this->pathLockExists('/orphan'), 'orphan lock swept');
    }

    public function testDoesNotTouchMediaFileEvents(): void
    {
        $this->insertJob(7, 'completed', gmdate('Y-m-d H:i:s', (int) strtotime('-100 days')));
        $this->db->exec("INSERT INTO media_file_events (media_file_id, job_id, kind) VALUES (1, 7, 'converted')");

        self::assertTrue($this->createPruner()->run()->isSuccess());

        $count = (int) $this->db->querySingle('SELECT COUNT(*) FROM media_file_events');
        self::assertSame(1, $count, 'durable change log must never be pruned');
    }

    public function testDisabledDoesNothing(): void
    {
        $this->insertJob(9, 'completed', gmdate('Y-m-d H:i:s', (int) strtotime('-100 days')));

        $result = $this->createPruner(['jobs.prune.enabled' => '0'])->run();
        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
        self::assertTrue($this->jobExists(9));
    }

    /**
 * The stored `jobs.prune.age_days` decides what is deleted.
 *
 * The same 50-day-old job survives the default and is pruned at 30, so this fails
 * both if the value is ignored and if the key string drifts. Which is the failure
 * with no other net: /settings/tasks writes this key and only this class reads it,
 * so a rename on either side would leave the field silently controlling nothing.
 * `enabled` was covered above; the age was not, and it is the half that decides
 * how much gets deleted.
 */
    public function testTheStoredAgeDaysDecidesWhatIsPruned(): void
    {
        $fiftyDaysAgo = gmdate('Y-m-d H:i:s', (int) strtotime('-50 days'));

        $this->insertJob(11, 'completed', $fiftyDaysAgo);
        self::assertSame(0, $this->createPruner()->run()->getValue(), 'the 90-day default must keep a 50-day-old job');
        self::assertTrue($this->jobExists(11));

        self::assertSame(1, $this->createPruner(['jobs.prune.age_days' => '30'])->run()->getValue());
        self::assertFalse($this->jobExists(11), 'a 30-day cutoff must prune the same job');
    }

    /**
 * Job records must outlive the run data they describe.
 *
 * This class's docblock *guarantees* that a job's per-run bulk is already gone before
 * its metadata row becomes eligible here, and that guarantee holds for exactly one
 * reason: 90 > 30. Three separate places state the ordering in prose. This class,
 * TaskHistoryPruner, and the SETTING_DEFAULTS comment. And until now nothing checked
 * it. Swap the two numbers and every one of those comments becomes a lie while every
 * test stays green: the `jobs` row vanishes first, leaving its own logs and file lists
 * orphaned in tasks.db, pointing at a job that no longer exists.
 *
 * The defaults are what this pins. The two settings can still be edited into the wrong
 * order at runtime (their ranges deliberately overlap), which is the user's call to
 * make. But the shipped pair must be right.
 */
    public function testTheShippedJobRetentionOutlivesTheRunDataRetention(): void
    {
        self::assertGreaterThan(
            SettingsRegistry::defaultInt('tasks.prune.age_days'),
            SettingsRegistry::defaultInt('jobs.prune.age_days'),
            'JobsPruner keeps job metadata; TaskHistoryPruner keeps the bulk that metadata '
            . 'describes. If the bulk outlives the job row, it is orphaned — so jobs.prune '
            . 'must be the longer of the two.',
        );
    }

    /** A stored 0 or a negative is a nonsense cutoff, not "delete everything". */
    public function testANonPositiveAgeFallsBackRatherThanPruningEverything(): void
    {
        $this->insertJob(13, 'completed', gmdate('Y-m-d H:i:s', (int) strtotime('-1 days')));

        $result = $this->createPruner(['jobs.prune.age_days' => '0'])->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
        self::assertTrue($this->jobExists(13), 'a yesterday job must survive a bogus cutoff');
    }

    /**
 * @param array<string, mixed> $settings
 */
    private function createPruner(array $settings = []): JobsPruner
    {
        $settingsRepo = self::createStub(AppSettingsRepository::class);
        $settingsRepo->method('getByKey')->willReturnCallback(function (string $key) use ($settings): Result {
            if (array_key_exists($key, $settings)) {
                return Result::successWithArray(['key' => $key, 'value' => Cast::toString($settings[$key])]);
            }
            return Result::successWithArray([]);
        });

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);

        return new JobsPruner(
            $libraryDb,
            $settingsRepo,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
            self::createStub(ResultHandler::class),
            new \App\Tasks\System\ViewExport\ViewCsvFileSweeper($libraryDb, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class)),
        );
    }

    private function insertJob(int $id, string $status, ?string $finishedAt, ?string $updatedAt = null): void
    {
        $stmt = $this->db->prepare('INSERT INTO jobs (id, task_key, status, finished_at, updated_at) VALUES (:id, :t, :s, :f, :u)');
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':t', 'task-a', SQLITE3_TEXT);
        $stmt->bindValue(':s', $status, SQLITE3_TEXT);
        $stmt->bindValue(':f', $finishedAt, $finishedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':u', $updatedAt, $updatedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->execute();
    }

    private function insertPathLock(string $path, int $jobId): void
    {
        $stmt = $this->db->prepare('INSERT INTO job_path_locks (path, job_id) VALUES (:p, :j)');
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':p', $path, SQLITE3_TEXT);
        $stmt->bindValue(':j', $jobId, SQLITE3_INTEGER);
        $stmt->execute();
    }

    private function jobExists(int $id): bool
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM jobs WHERE id = ' . $id) > 0;
    }

    private function pathLockExists(string $path): bool
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) AS c FROM job_path_locks WHERE path = :p');
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':p', $path, SQLITE3_TEXT);
        $res = $stmt->execute();
        /** @var SqliteResultSet $res */
        $row = $res->fetchArray(SQLITE3_ASSOC);
        $res->finalize();
        return is_array($row) && Cast::toInt($row['c']) > 0;
    }
}
