<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Results;

use App\Core\Database\SqliteRunnerFactory;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\Results\TaskResultState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;
use Tests\Support\Tasks\ListsSeededJobFiles;

/** Pins result reads, pruning, and write failures against migrated databases. */
final class TaskResultRepositoryCoverageTest extends TestCase
{
    use ListsSeededJobFiles;
    use CreatesMigratedJobDatabase;
    use AssertsResults;

    private TaskResultRepository $repo;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->repo = new TaskResultRepository($this->library, new SqliteRunnerFactory(), $this->logger, new \App\Tasks\Execution\History\JobListedFileRepository($this->library, new SqliteRunnerFactory(), $this->logger));
        $this->db->exec("INSERT INTO runtime.job_data_groups (id, job_id, group_key, group_label, data_json)
            VALUES (5, 1, 'season', 'Season 1', '{\"average\":42}')");
        $this->db->exec("INSERT INTO runtime.job_files (job_id, media_file_id, status, matched, data_group_id, data_json, report_json) VALUES
            (1, 10, 'evaluated', 1, 5, '{\"score\":7}', '{\"v\":1,\"summary\":\"Sonarr tracks another file\",\"details\":[]}'),
            (1, 11, 'evaluated', 0, NULL, '{\"broken\"', NULL),
            (1, 12, 'evaluated', NULL, NULL, NULL, NULL), (2, 10, 'evaluated', 0, NULL, '{\"other\":true}', NULL)");
        // Each run lists its files, pointing at their job_files rows.
        $this->db->exec('INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id, state, job_file_id)
            VALUES (1, 1, 10, 2, 1), (1, 2, 11, 3, 2), (1, 3, 12, 3, 3), (2, 1, 10, 3, 4)');
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /** Result reads bind job and file ids and preserve the three match states. */
    public function testResultsMergeGroupAndFileValues(): void
    {
        $result = $this->repo->getResultsForJob(1, [10, 11, 12, 10, 0, -1, 999]);
        $rows = $result->isSuccess() ? $result->getValue() : [];
        ksort($rows);
        self::assertSame(['success', [
            10 => ['group_values' => ['average' => 42], 'file_values' => ['score' => 7], 'group_label' => 'Season 1', 'matched' => true, 'state' => TaskResultState::Match, 'report_summary' => 'Sonarr tracks another file'],
            11 => ['group_values' => [], 'file_values' => [], 'group_label' => null, 'matched' => false, 'state' => TaskResultState::Related, 'report_summary' => ''],
            12 => ['group_values' => [], 'file_values' => [], 'group_label' => null, 'matched' => null, 'state' => TaskResultState::NotRecorded, 'report_summary' => ''],
        ]], [$result->getStatus()->value, $rows]);
    }

    /** The state reads the stored status before the match, and an unreadable report reads as none. */
    public function testResultStatesFollowTheStoredStatus(): void
    {
        $this->db->exec("INSERT INTO runtime.job_files (job_id, media_file_id, status, matched, report_json) VALUES
            (1, 13, 'skipped', NULL, '{\"v\":1,\"summary\":\"In use by another program\",\"details\":[]}'),
            (1, 14, 'failed', NULL, 'not json'), (1, 15, 'evaluated', 0, NULL), (1, 16, 'queued', NULL, NULL)");
        $this->listSeededJobFiles($this->db);
        $result = $this->repo->getResultsForJob(1, [13, 14, 15, 16]);
        $rows = $result->isSuccess() ? $result->getValue() : [];
        ksort($rows);

        self::assertSame([
            13 => [TaskResultState::Skipped, 'In use by another program'],
            14 => [TaskResultState::Failed, ''],
            15 => [TaskResultState::NotMatch, ''],
            16 => [TaskResultState::NotChecked, ''],
        ], array_map(static fn(mixed $row): array => is_array($row) ? [$row['state'] ?? null, $row['report_summary'] ?? null] : [], $rows));
    }

    /** Pruned runtime rows produce empty results while the durable job remains. */
    public function testPrunedResultsAndInvalidIds(): void
    {
        $this->db->exec('DELETE FROM runtime.job_data_groups WHERE job_id = 1');
        $orphan = $this->repo->getResultsForJob(1, [10]);
        $this->db->exec('DELETE FROM runtime.job_listed_files WHERE job_id = 1');
        $this->db->exec('DELETE FROM runtime.job_files WHERE job_id = 1');
        self::assertSame([
            ['success', [10 => ['group_values' => [], 'file_values' => ['score' => 7], 'group_label' => null, 'matched' => true, 'state' => TaskResultState::Match, 'report_summary' => 'Sonarr tracks another file']]],
            ['success', []], ['success', []], ['success', []], 'running',
        ], [
            $this->outcome($orphan), $this->outcome($this->repo->getResultsForJob(1, [10])),
            $this->outcome($this->repo->getFileIdsForJob(1)),
            $this->outcome($this->repo->getResultsForJob(1, [0, -1])),
            $this->db->querySingle('SELECT status FROM jobs WHERE id = 1'),
        ]);
    }

    /** Blank upsert labels preserve existing labels while values replace the previous object. */
    public function testGroupUpsertPreservesBlankLabelsAndFetchesExistingId(): void
    {
        $this->library->close();
        $this->library->reopen();
        $this->db = $this->library->getDb();
        $this->repo = new TaskResultRepository($this->library, new SqliteRunnerFactory(), $this->logger, new \App\Tasks\Execution\History\JobListedFileRepository($this->library, new SqliteRunnerFactory(), $this->logger));
        $result = $this->repo->upsertGroup(1, 'season', '  ', ['average' => 99]);
        self::assertSame([['success', 5], ['group_label' => 'Season 1', 'data_json' => '{"average":99}']], [
            $this->outcome($result),
            $this->db->querySingle('SELECT group_label, data_json FROM runtime.job_data_groups WHERE id = 5', true),
        ]);
    }

    /** Updating a group preserves its identity and the values shown for its files. */
    #[DataProvider('interveningInserts')]
    public function testGroupUpsertReturnsItsOwnId(bool $insertUnrelatedRow): void
    {
        $groupA = $this->repo->upsertGroup(1, 'group-a', 'Group A', ['average' => 10]);
        self::assertTrue($groupA->isSuccess());
        $groupB = $this->repo->upsertGroup(1, 'group-b', 'Group B', ['average' => 20]);
        self::assertTrue($groupB->isSuccess());
        self::assertNotSame($groupA->getValue(), $groupB->getValue());

        if ($insertUnrelatedRow) {
            $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (99, 'other', 'queued')");
        }

        $updated = $this->repo->upsertGroup(1, 'group-a', 'Group A', ['average' => 30]);
        self::assertTrue($updated->isSuccess());
        self::assertSame($groupA->getValue(), $updated->getValue());
        self::assertSucceeded($this->repo->linkFile(1, 10, $updated->getValue(), ['score' => 7]));
        $results = $this->repo->getResultsForJob(1, [10]);
        self::assertTrue($results->isSuccess());
        self::assertSame([
            10 => ['group_values' => ['average' => 30], 'file_values' => ['score' => 7], 'group_label' => 'Group A', 'matched' => true, 'state' => TaskResultState::Match, 'report_summary' => 'Sonarr tracks another file'],
        ], $results->getValue());
        self::assertSame('{"average":20}', $this->db->querySingle("SELECT data_json FROM runtime.job_data_groups WHERE group_key = 'group-b'"));
    }

    /** @return array<string, array{bool}> */
    public static function interveningInserts(): array
    {
        return ['another group' => [false], 'another table' => [true]];
    }

    /** Linking replaces values only for the requested job and a positive file identity. */
    public function testLinkReplacesValuesAndIgnoresUnresolvedFiles(): void
    {
        $this->db->exec("INSERT INTO runtime.job_files (job_id, media_file_id, file_path, data_json) VALUES (1, 0, '/unresolved', '{}')");
        $linked = $this->repo->linkFile(1, 10, null, []);
        $unresolved = $this->repo->linkFile(1, 0, 5, ['wrong' => true]);
        self::assertSame([['success', null], ['no_op', null], [
            ['data_group_id' => null, 'data_json' => null], ['data_group_id' => null, 'data_json' => '{}'],
            ['data_group_id' => null, 'data_json' => '{"other":true}'],
        ]], [
            $this->outcome($linked), $this->outcome($unresolved), [
                $this->db->querySingle('SELECT data_group_id, data_json FROM runtime.job_files WHERE job_id = 1 AND media_file_id = 10', true),
                $this->db->querySingle('SELECT data_group_id, data_json FROM runtime.job_files WHERE media_file_id = 0', true),
                $this->db->querySingle('SELECT data_group_id, data_json FROM runtime.job_files WHERE job_id = 2', true),
            ],
        ]);
    }

    /** Clearing one job preserves its file rows and leaves another job's data intact. */
    public function testDeleteForJobKeepsRowsAndClearsMatches(): void
    {
        self::assertSame([['success', null], 3, 0, 0, '{"other":true}'], [
            $this->outcome($this->repo->deleteForJob(1)),
            $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_files WHERE job_id = 1'),
            $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_files WHERE job_id = 1 AND (data_json IS NOT NULL OR data_group_id IS NOT NULL OR matched IS NOT NULL)'),
            $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_data_groups WHERE job_id = 1'),
            $this->db->querySingle('SELECT data_json FROM runtime.job_files WHERE job_id = 2'),
        ]);
    }

    /** A failed cleanup preserves both file data and groups and reports a database failure. */
    #[DataProvider('cleanupFailures')]
    public function testDeleteForJobReportsFailures(string $operation, string $phase): void
    {
        $this->db->enableExceptions(false);
        $table = $operation === 'clear' ? 'job_files' : 'job_data_groups';
        if ($operation === 'transaction') {
            $this->db->setAuthorizer(static fn(int $code, ?string $name): int
                => $code === 22 && $name === strtoupper($phase) ? \Pdo\Sqlite::DENY : \Pdo\Sqlite::OK);
        } elseif ($phase === 'prepare') {
            $action = $operation === 'clear' ? 23 : 9;
            $this->db->setAuthorizer(static fn(int $code, ?string $name): int
                => $code === $action && $name === $table ? \Pdo\Sqlite::DENY : \Pdo\Sqlite::OK);
        } else {
            $action = $operation === 'clear' ? 'UPDATE' : 'DELETE';
            $this->db->exec('CREATE TRIGGER runtime.reject_cleanup BEFORE ' . $action . ' ON ' . $table
                . " BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        }

        $result = $this->repo->deleteForJob(1);
        $this->db->setAuthorizer(null);
        self::assertSame(['failure', 'database_failure'], $this->outcome($result));
        self::assertSame(
            ['data_group_id' => 5, 'data_json' => '{"score":7}', 'matched' => 1],
            $this->db->querySingle('SELECT data_group_id, data_json, matched FROM runtime.job_files WHERE job_id = 1 AND media_file_id = 10', true),
        );
        self::assertSame('{"average":42}', $this->db->querySingle('SELECT data_json FROM runtime.job_data_groups WHERE id = 5'));
        self::assertSame('{"other":true}', $this->db->querySingle('SELECT data_json FROM runtime.job_files WHERE job_id = 2'));
    }

    /** @return array<string, array{string, string}> */
    public static function cleanupFailures(): array
    {
        return [
            'clear prepare' => ['clear', 'prepare'], 'clear execute' => ['clear', 'execute'],
            'drop prepare' => ['drop', 'prepare'], 'drop execute' => ['drop', 'execute'],
            'begin' => ['transaction', 'begin'], 'commit' => ['transaction', 'commit'],
        ];
    }

    /** Every result-returning failure preserves stored data and reports a database subtype. */
    #[DataProvider('failures')]
    public function testDatabaseFailures(string $operation, string $phase): void
    {
        $this->db->enableExceptions(false);
        $table = $operation === 'upsert' ? 'job_data_groups' : 'job_files';
        if ($phase === 'prepare') {
            $this->db->setAuthorizer(static fn(int $action, ?string $name): int
                => $name === $table ? \Pdo\Sqlite::DENY : \Pdo\Sqlite::OK);
        } else {
            $action = $operation === 'upsert' ? 'INSERT' : 'UPDATE';
            $this->db->exec('CREATE TRIGGER runtime.reject_write BEFORE ' . $action . ' ON ' . $table
                . " BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        }
        $result = match ($operation) {
            'upsert' => $this->repo->upsertGroup(1, 'season', 'Changed', ['bad' => true]),
            'link' => $this->repo->linkFile(1, 10, null, ['bad' => true]),
            'results' => $this->repo->getResultsForJob(1, [10]),
            default => $this->repo->getFileIdsForJob(1),
        };
        $this->db->setAuthorizer(null);
        self::assertSame([['failure', 'database_failure'], '{"score":7}', '{"average":42}'], [
            $this->outcome($result), $this->db->querySingle('SELECT data_json FROM runtime.job_files WHERE job_id = 1 AND media_file_id = 10'),
            $this->db->querySingle('SELECT data_json FROM runtime.job_data_groups WHERE id = 5'),
        ]);
    }

    /** @return array<string, array{string, string}> */
    public static function failures(): array
    {
        return [
            'upsert prepare' => ['upsert', 'prepare'], 'upsert execute' => ['upsert', 'execute'],
            'link prepare' => ['link', 'prepare'], 'link execute' => ['link', 'execute'],
            'results' => ['results', 'prepare'], 'ids' => ['ids', 'prepare'],
        ];
    }
}
