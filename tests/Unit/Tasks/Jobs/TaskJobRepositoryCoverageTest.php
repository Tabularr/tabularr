<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Config\SettingsRegistry;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskHistoryFilter;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\NoSuchProcess;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;
use Tests\Support\Tasks\TaskKeys;

/** Pins repository queries and maintenance failures against migrated SQLite databases. */
final class TaskJobRepositoryCoverageTest extends TestCase
{
    use CreatesMigratedJobDatabase;

    private TaskJobRepository $repo;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->repo = new TaskJobRepository(new \App\Core\Utils\SystemMonotonicClock(), $this->library, new SqliteRunnerFactory(), $this->logger, taskRegistry: new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler($this->logger), );
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /** Active rows carry nonempty preset names in snapshot order. */
    public function testActiveJobsLoadOrderedSnapshotNamesAndRespectTheLimit(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (3, 'scan', 'starting'), (4, 'scan', 'completed')");
        $this->db->exec("INSERT INTO job_preset_snapshots (job_id, position, preset_name, task_key, options_json) VALUES
            (3, 2, 'Last', 'scan', '{}'), (3, 0, 'First', 'scan', '{\"rename\":false}'), (3, 1, '', 'scan', '{}')");
        $result = $this->repo->listActiveJobs(2);
        $rows = $result->isSuccess() ? $result->getValue() : [];
        self::assertSame(['success', [[3, ['First', 'Last']], [2, []]]], [
            $result->getStatus()->value,
            array_map(static fn(TaskJob $job): array => [$job->id, $job->presetNames], $rows),
        ]);
    }

    /** Snapshot options come only from position zero. */
    public function testPresetOptionsUseTheFirstSnapshotAndReturnEmptyWhenMissing(): void
    {
        $this->db->exec("INSERT INTO job_preset_snapshots (job_id, position, preset_name, task_key, options_json) VALUES
            (1, 1, 'Later', 'scan', '{\"rename\":true}'), (1, 0, 'First', 'scan', '{\"rename\":false}')");
        self::assertSame([['success', ['rename' => false]], ['success', []]], [
            $this->outcome($this->repo->presetSnapshotOptions(1)), $this->outcome($this->repo->presetSnapshotOptions(2)),
        ]);
    }

    /** Recent terminal counts prefer finished time, then cancellation time, then update time. */
    public function testRecentFinishedCountsExcludeActiveOldAndOtherTasks(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, finished_at, canceled_at, updated_at) VALUES
            (3, 'scan', 'completed', CURRENT_TIMESTAMP, NULL, '2000-01-01 00:00:00'),
            (4, 'scan', 'canceled', NULL, CURRENT_TIMESTAMP, '2000-01-01 00:00:00'),
            (5, 'scan', 'failed', NULL, NULL, CURRENT_TIMESTAMP),
            (6, 'scan', 'completed_with_errors', '2000-01-01 00:00:00', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
            (7, 'other', 'failed', CURRENT_TIMESTAMP, NULL, CURRENT_TIMESTAMP)");
        self::assertSame([['success', 3], ['success', 1]], [
            $this->outcome($this->repo->countFinishedWithinSeconds('scan', 60)),
            $this->outcome($this->repo->countActiveByTaskKey('scan')),
        ]);
    }

    /**
     * The last run a person stopped counts from its start, and one stopped before it started from
     * its cancel. A run that ended because Tabularr was stopped or updated is canceled too, but no
     * person asked for that.
     */
    public function testLatestStopByAPersonReadsOnlyTheTasksRunsAPersonStopped(): void
    {
        $none = $this->outcome($this->repo->latestStopByAPerson('posters'));
        $this->db->exec("INSERT INTO jobs (id, task_key, status, created_at, started_at, cancel_requested_at, canceled_at) VALUES
            (3, 'posters', 'canceled', '2026-01-01 00:00:00', '2026-01-01 00:00:05', '2026-01-01 08:59:59', '2026-01-01 09:00:00'),
            (4, 'posters', 'completed', '2026-01-03 00:00:00', '2026-01-03 00:00:05', NULL, NULL),
            (5, 'other', 'canceled', '2026-01-04 00:00:00', '2026-01-04 00:00:05', '2026-01-04 00:01:00', '2026-01-04 00:01:00'),
            (7, 'posters', 'canceled', '2026-01-05 00:00:00', '2026-01-05 00:00:05', NULL, '2026-01-05 00:01:00')");
        $started = $this->outcome($this->repo->latestStopByAPerson('posters'));
        $this->db->exec("INSERT INTO jobs (id, task_key, status, created_at, started_at, cancel_requested_at, canceled_at) VALUES
            (6, 'posters', 'canceled', '2026-01-02 00:00:00', NULL, '2026-01-02 00:03:00', '2026-01-02 00:03:00')");

        self::assertSame([['success', ''], ['success', '2026-01-01 00:00:05'], ['success', '2026-01-02 00:03:00']], [
            $none, $started, $this->outcome($this->repo->latestStopByAPerson('posters')),
        ]);
    }

    /** The scan summary selects the latest successful scan and retains its skipped count. */
    public function testLatestCompletedScanUsesTheScanFamilyAndCompletionTime(): void
    {
        $empty = $this->outcome($this->repo->latestCompletedScanJob());
        $this->db->exec("INSERT INTO jobs (id, task_key, status, finished_at, updated_at, result_skipped) VALUES
            (3, '" . TaskKeys::scan('scan') . "', 'completed', '2026-01-01 00:00:00', '2026-02-01 00:00:00', 2),
            (4, '" . TaskKeys::scan('scan') . "', 'completed', NULL, '2026-01-02 00:00:00', 7),
            (5, '" . TaskKeys::scan('scan') . "', 'failed', '2026-01-03 00:00:00', '2026-01-03 00:00:00', 9),
            (6, 'other', 'completed', '2026-01-04 00:00:00', '2026-01-04 00:00:00', 10)");
        self::assertSame([['success', []], ['success', ['id' => 4, 'skipped' => 7]]], [
            $empty, $this->outcome($this->repo->latestCompletedScanJob()),
        ]);
    }

    /**
     * Administrative transitions normalize statuses and preserve existing terminal timestamps.
     * A run marked completed reads 100 percent, and one marked failed or canceled keeps its 42.
     */
    #[DataProvider('terminalStatuses')]
    public function testBulkStatusTransitions(string $status, int $percent): void
    {
        $this->db->exec("UPDATE jobs SET percent = 42, finished_at = '2026-01-01 00:00:00', updated_at = '2000-01-01 00:00:00',
            canceled_at = '2026-01-02 00:00:00', cancel_requested_at = '2026-01-03 00:00:00' WHERE id = 1");
        $result = $this->repo->bulkSetStatus([1, 1, 0, -1, 999], ' ' . strtoupper($status) . ' ');
        self::assertSame([['success', ['changed' => 1, 'finished' => 0, 'live' => 0]], [
            'status' => $status, 'percent' => $percent, 'finished_at' => '2026-01-01 00:00:00',
            'canceled_at' => '2026-01-02 00:00:00', 'cancel_requested_at' => '2026-01-03 00:00:00',
        ], 'queued'], [
            $this->outcome($result),
            $this->db->querySingle('SELECT status, percent, finished_at, canceled_at, cancel_requested_at FROM jobs WHERE id = 1', true),
            $this->db->querySingle('SELECT status FROM jobs WHERE id = 2'),
        ]);
    }

    /** A run whose worker is alive keeps its status, because the override would orphan that worker. */
    public function testBulkStatusLeavesARunWhoseWorkerIsAlive(): void
    {
        $this->db->exec('UPDATE jobs SET worker_pid = ' . (int) getmypid() . " WHERE id = 1");
        self::assertSame([['success', ['changed' => 0, 'finished' => 0, 'live' => 1]], 'running'], [
            $this->outcome($this->repo->bulkSetStatus([1], 'completed')),
            $this->db->querySingle('SELECT status FROM jobs WHERE id = 1'),
        ]);
    }

    /**
     * Only unfinished runs change. A finished run keeps its history, a claimed run whose
     * worker answers or has not recorded itself yet is live, and a queued run has no worker.
     */
    public function testBulkStatusChangesOnlyStuckRunsAndCountsTheRest(): void
    {
        $pid = (int) getmypid();
        $mark = \SQLite3::escapeString(ProcessIdentity::current()->startMark);
        $this->db->exec("UPDATE jobs SET worker_pid = " . NoSuchProcess::PID . ", updated_at = '2000-01-01 00:00:00' WHERE id = 1");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, worker_pid, worker_start_mark, updated_at) VALUES
            (3, 'scan', 'completed', NULL, '', '2000-01-01 00:00:00'),
            (4, 'scan', 'failed', NULL, '', '2000-01-01 00:00:00'),
            (5, 'scan', 'completed_with_errors', NULL, '', '2000-01-01 00:00:00'),
            (6, 'scan', 'starting', NULL, '', CURRENT_TIMESTAMP),
            (7, 'scan', 'cancel_requested', " . $pid . ", '" . $mark . "', '2000-01-01 00:00:00'),
            (8, 'scan', 'starting', NULL, '', '2000-01-01 00:00:00'),
            (9, 'scan', 'running', " . $pid . ", '" . $mark . "', '2000-01-01 00:00:00')");
        self::assertSame([
            ['success', ['changed' => 3, 'finished' => 3, 'live' => 3]],
            'failed,failed,completed,failed,completed_with_errors,starting,cancel_requested,failed,running',
        ], [
            $this->outcome($this->repo->bulkSetStatus([1, 2, 3, 4, 5, 6, 7, 8, 9, 999], 'failed')),
            $this->db->querySingle('SELECT group_concat(status) FROM (SELECT status FROM jobs ORDER BY id)'),
        ]);
    }

    /**
     * Select all resolves every run the filter matches, finished ones included, and the
     * override still changes only the stuck runs among them.
     */
    public function testBulkStatusOverEveryMatchingRunChangesOnlyTheStuckOnes(): void
    {
        $this->db->exec("UPDATE jobs SET worker_pid = " . NoSuchProcess::PID . ", updated_at = '2000-01-01 00:00:00' WHERE id = 1");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, updated_at) VALUES
            (3, 'scan', 'completed', '2000-01-01 00:00:00'), (4, 'scan', 'failed', '2000-01-01 00:00:00')");
        $matching = $this->repo->historyJobIds(new TaskHistoryFilter());
        self::assertTrue($matching->isSuccess(), $matching->getMessage());

        self::assertSame([
            ['success', ['changed' => 2, 'finished' => 2, 'live' => 0]],
            'canceled,canceled,completed,failed',
        ], [
            $this->outcome($this->repo->bulkSetStatus($matching->getValue(), 'canceled')),
            $this->db->querySingle('SELECT group_concat(status) FROM (SELECT status FROM jobs ORDER BY id)'),
        ]);
    }

    /** @return array<string, array{string, int}> */
    public static function terminalStatuses(): array
    {
        return ['complete' => ['completed', 100], 'fail' => ['failed', 42], 'cancel' => ['canceled', 42]];
    }

    /** Cancellation fills missing timestamps and rejects statuses outside the maintenance vocabulary. */
    public function testBulkCancellationAndEmptyMaintenanceInputs(): void
    {
        $this->db->exec("UPDATE jobs SET updated_at = '2000-01-01 00:00:00' WHERE id = 1");
        $canceled = $this->repo->bulkSetStatus([1], 'canceled');
        self::assertSame([
            ['success', ['changed' => 1, 'finished' => 0, 'live' => 0]], 1, ['failure', 'invalid_argument_failure'],
            ['success', ['changed' => 0, 'finished' => 0, 'live' => 0]],
            ['success', ['deleted' => 0, 'kept' => 0, 'active' => 0]],
        ], [
            $this->outcome($canceled),
            $this->db->querySingle('SELECT finished_at IS NOT NULL AND canceled_at IS NOT NULL AND cancel_requested_at IS NOT NULL FROM jobs WHERE id = 1'),
            $this->outcome($this->repo->bulkSetStatus([1], 'running')),
            $this->outcome($this->repo->bulkSetStatus([0, -1], 'completed')),
            $this->outcome($this->repo->bulkDelete([0, -1])),
        ]);
    }

    /** Bulk deletion removes runtime history and cascading main records together. */
    public function testBulkDeletePrunesEveryRuntimeChildAndMainSnapshot(): void
    {
        $this->db->exec("UPDATE jobs SET status = 'completed' WHERE id = 1");
        $this->db->exec("INSERT INTO runtime.job_files (job_id, media_file_id) VALUES (1, 10), (2, 10)");
        $this->db->exec("INSERT INTO runtime.job_logs (job_id, raw_output) VALUES (1, 'one'), (2, 'two')");
        $this->db->exec("INSERT INTO runtime.job_data_groups (job_id, group_key) VALUES (1, 'one'), (2, 'two')");
        $this->db->exec("INSERT INTO runtime.job_data_group_items (job_id, group_key, list_key, position, item_json) VALUES (1, 'one', 'moves', 0, '{}'), (2, 'two', 'moves', 0, '{}')");
        $this->db->exec("INSERT INTO runtime.job_awaited_outages (job_id, connection_config_key, fingerprint, met_at) VALUES (1, 'sonarr', 'print', '2026-12-19'), (2, 'sonarr', 'print', '2026-12-19')");
        $this->db->exec("INSERT INTO job_preset_snapshots (job_id, position, preset_name, task_key, options_json) VALUES (1, 0, 'First', 'scan', '{}')");
        self::assertSame([['success', ['deleted' => 1, 'kept' => 0, 'active' => 1]], [2, 2, 2, 2, '2', '2', 0]], [
            $this->outcome($this->repo->bulkDelete([1, 1, 2, 999])),
            [
                $this->db->querySingle('SELECT id FROM jobs'),
                $this->db->querySingle('SELECT job_id FROM runtime.job_files'),
                $this->db->querySingle('SELECT job_id FROM runtime.job_logs'),
                $this->db->querySingle('SELECT job_id FROM runtime.job_data_groups'),
                $this->db->querySingle('SELECT group_concat(job_id) FROM runtime.job_data_group_items'),
                $this->db->querySingle('SELECT group_concat(job_id) FROM runtime.job_awaited_outages'),
                $this->db->querySingle('SELECT COUNT(*) FROM job_preset_snapshots'),
            ],
        ]);
    }

    /** Missing jobs remain a file-not-found outcome instead of an empty successful read. */
    public function testMissingJobFails(): void
    {
        self::assertSame(['failure', 'file_not_found_failure'], $this->outcome($this->repo->getById(999)));
    }

    /** Status summaries bind trimmed trigger sources and empty path inputs need no lookup. */
    public function testFilteredSummaryAndEmptyPaths(): void
    {
        $this->db->exec("UPDATE jobs SET trigger_source = 'watch' WHERE id = 1");
        self::assertSame([['success', ['running' => 1]], ['success', []]], [
            $this->outcome($this->repo->summarizeByStatus(' watch ')),
            $this->outcome($this->repo->getMediaFileRowsByPaths([' ', ''])),
        ]);
    }

    /** Stage reads preserve the stored payload and tolerate a job without a checklist. */
    public function testProgressStagesLoadStoredAndMissingSnapshots(): void
    {
        $this->db->exec("UPDATE jobs SET progress_stages_json = '{\"stages\":[],\"tail\":\"Merging\",\"metrics\":[{\"label\":\"Files\",\"value\":7}]}' WHERE id = 1");
        $stored = $this->repo->progressStages(1);
        $missing = $this->repo->progressStages(999);
        self::assertSame([
            ['stages' => [], 'tail' => 'Merging', 'metrics' => [['label' => 'Files', 'value' => 7]]],
            ['stages' => [], 'tail' => '', 'metrics' => []],
        ], [
            $stored->isSuccess() ? $stored->getValue()->toArray() : null,
            $missing->isSuccess() ? $missing->getValue()->toArray() : null,
        ]);
    }

    /**
     * A run that waits in the queue reads with every unfinished stage as waiting, even when its
     * stored checklist still says a stage runs, as one stored before an upgrade does.
     */
    public function testAQueuedRunReadsItsUnfinishedStagesAsWaiting(): void
    {
        $stages = '{"stages":[{"key":"read","label":"Read files","state":"done","done":30,"total":30},{"key":"process","label":"Process files","state":"active","done":1,"total":30,"note":"a.mkv"}],"tail":"","metrics":[]}';
        $statement = $this->db->prepare("UPDATE jobs SET status = :status, progress_stages_json = :stages WHERE id = 1");
        self::assertNotFalse($statement);
        $statement->bindValue(':stages', $stages, SQLITE3_TEXT);
        $states = [];
        foreach (['running', 'queued'] as $status) {
            $statement->bindValue(':status', $status, SQLITE3_TEXT);
            $statement->execute();
            $statement->reset();
            $read = $this->repo->progressStages(1);
            $states[$status] = $read->isSuccess() ? array_map(static fn(array $stage): mixed => $stage['state'], $read->getValue()->toArray()['stages']) : null;
        }

        self::assertSame(['running' => ['done', 'active'], 'queued' => ['done', 'pending']], $states);
    }

    /** SQLite preparation failures propagate through every read boundary. */
    #[DataProvider('readFailures')]
    public function testReadFailures(string $operation, string $table, ?string $column): void
    {
        $this->db->enableExceptions(false);
        $this->db->exec("UPDATE jobs SET status = 'failed' WHERE id = 1");
        $this->db->setAuthorizer(static fn(int $action, ?string $name, ?string $field): int
            => $action === 20 && $name === $table && ($column === null || $field === $column)
                ? \Pdo\Sqlite::DENY : \Pdo\Sqlite::OK);
        self::assertSame(['failure', 'database_failure'], $this->outcome($this->readOperation($operation)));
    }

    /** @return array<string, array{string, string, ?string}> */
    public static function readFailures(): array
    {
        $cases = [];
        foreach (['get', 'list', 'active', 'summary', 'count', 'active count', 'task count', 'recent count', 'scan', 'deadlines', 'schedule', 'stages', 'alert aggregate'] as $operation) {
            $cases[$operation] = [$operation, 'jobs', null];
        }
        foreach (['get', 'list', 'active', 'options'] as $operation) {
            $cases[$operation . ' snapshots'] = [$operation, 'job_preset_snapshots', null];
        }
        $cases['result files'] = ['results', 'job_files', null];
        $cases['media paths'] = ['paths', 'media_files', null];
        $cases['alert latest'] = ['alert aggregate', 'jobs', 'error_message'];
        return $cases;
    }

    /** @return Result<mixed> The read uses its own SQLite connection and runner. */
    private function readOperation(string $operation): Result
    {
        return match ($operation) {
            'get' => $this->repo->getById(1),
            'list' => $this->repo->listJobs(),
            'active' => $this->repo->listActiveJobs(),
            'summary' => $this->repo->summarizeByStatus(),
            'count' => $this->repo->countJobs(),
            'active count' => $this->repo->countActiveJobs(),
            'task count' => $this->repo->countActiveByTaskKey('scan'),
            'recent count' => $this->repo->countFinishedWithinSeconds('scan', 60),
            'scan' => $this->repo->latestCompletedScanJob(),
            'deadlines' => $this->repo->pastDeadlines(1000.0),
            'schedule' => $this->repo->scheduleRuns(1, 10),
            'stages' => $this->repo->progressStages(1),
            'options' => $this->repo->presetSnapshotOptions(1),
            'results' => $this->repo->listRecentCompletedWithResults(),
            'paths' => $this->repo->getMediaFileRowsByPaths(['/media/a.mkv']),
            default => $this->repo->alertableFailureSnapshot(0),
        };
    }

    /** Preparation, execution and transaction failures preserve all bulk-deletion history. */
    #[DataProvider('maintenanceFailures')]
    public function testMaintenanceFailures(string $operation, string $failure, string $table): void
    {
        $this->db->enableExceptions(false);
        $kept = $operation === 'status' ? 'running' : 'completed';
        $this->db->exec("UPDATE jobs SET status = '" . $kept . "', updated_at = '2000-01-01 00:00:00' WHERE id = 1");
        $this->db->exec("INSERT INTO runtime.job_files (job_id, media_file_id) VALUES (1, 10)");
        $this->db->exec("INSERT INTO runtime.job_logs (job_id, raw_output) VALUES (1, 'history')");
        $this->db->exec("INSERT INTO runtime.job_data_groups (job_id, group_key) VALUES (1, 'group')");
        if ($failure === 'prepare' || $failure === 'read') {
            $action = $failure === 'read' ? 20 : ($operation === 'status' ? 23 : 9);
            $this->db->setAuthorizer(static fn(int $code, ?string $name): int
                => $code === $action && $name === $table ? \Pdo\Sqlite::DENY : \Pdo\Sqlite::OK);
        } elseif ($failure === 'begin' || $failure === 'commit') {
            $this->db->setAuthorizer(static fn(int $code, ?string $name): int
                => $code === 22 && $name === strtoupper($failure) ? \Pdo\Sqlite::DENY : \Pdo\Sqlite::OK);
        } elseif ($failure === 'readonly') {
            $this->db->exec('PRAGMA query_only = ON');
        } else {
            $schema = $table === 'jobs' ? 'main' : 'runtime';
            $action = $operation === 'status' ? 'UPDATE' : 'DELETE';
            $this->db->exec('CREATE TRIGGER ' . $schema . '.reject_write BEFORE ' . $action . ' ON ' . $table . " BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        }
        $result = $operation === 'status' ? $this->repo->bulkSetStatus([1], 'failed') : $this->repo->bulkDelete([1]);
        $this->db->setAuthorizer(null);
        $this->db->exec('PRAGMA query_only = OFF');
        self::assertSame([['failure', 'database_failure'], [$kept, 1, 1, 1]], [
            $this->outcome($result), [
                $this->db->querySingle('SELECT status FROM jobs WHERE id = 1'),
                $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_files'),
                $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_logs'),
                $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_data_groups'),
            ],
        ]);
    }

    /** @return array<string, array{string, string, string}> */
    public static function maintenanceFailures(): array
    {
        $cases = ['delete read' => ['delete', 'read', 'jobs'], 'status read' => ['status', 'read', 'jobs']];
        foreach (['job_files', 'job_data_groups', 'job_logs', 'jobs'] as $table) {
            foreach (['prepare', 'execute'] as $failure) {
                $cases['delete ' . $table . ' ' . $failure] = ['delete', $failure, $table];
            }
        }
        foreach (['begin', 'commit', 'readonly'] as $failure) {
            $cases['delete ' . $failure] = ['delete', $failure, 'jobs'];
        }
        foreach (['prepare', 'execute', 'readonly'] as $failure) {
            $cases['status ' . $failure] = ['status', $failure, 'jobs'];
        }
        return $cases;
    }

    /** Range-query failures fall back to path lookups with the same public result. */
    #[DataProvider('rangeFailures')]
    public function testRangeFailuresFallBackToPathLookup(string $failure): void
    {
        $paths = array_map(static fn(int $id): string => '/media/season/' . $id . '.mkv', range(1, SettingsRegistry::TASK_PATH_RESOLVE_RANGE_MIN_PATHS));
        $this->db->exec("INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ('/media/season/1.mkv', '1.mkv', 'mkv', 100, 1, CURRENT_TIMESTAMP)");
        $this->db->enableExceptions(false);
        $denied = 0;
        $this->db->setAuthorizer(static function (int $action, ?string $table, ?string $column) use (&$denied, $failure): int {
            $target = $failure === 'count' ? $action === 21 : $action === 20 && $table === 'media_files' && $column === 'filename';
            if ($target && $denied < 2) {
                $denied++;
                return \Pdo\Sqlite::DENY;
            }
            return \Pdo\Sqlite::OK;
        });
        $result = $this->repo->getMediaFileRowsByPaths($paths);
        self::assertSame(['success', ['/media/season/1.mkv']], [
            $result->getStatus()->value, $result->isSuccess() ? array_keys($result->getValue()) : [],
        ]);
    }

    /** @return array<string, array{string}> */
    public static function rangeFailures(): array
    {
        return ['count' => ['count'], 'fetch' => ['fetch']];
    }
}
