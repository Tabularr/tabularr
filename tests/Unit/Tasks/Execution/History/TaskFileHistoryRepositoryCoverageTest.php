<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\History;

use App\Core\Database\SqliteRunnerFactory;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;
use Tests\Support\Tasks\ListsSeededJobFiles;

/** Pins history paging, file lineage, and query failures against migrated databases. */
final class TaskFileHistoryRepositoryCoverageTest extends TestCase
{
    use AssertsResults;
    use CreatesMigratedJobDatabase;
    use ListsSeededJobFiles;

    private TaskFileHistoryRepository $repo;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->repo = new TaskFileHistoryRepository($this->library, new SqliteRunnerFactory(), $this->logger);
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at) VALUES
            (10, '/media/old.mkv', 'old.mkv', 'mkv', 10, 1, CURRENT_TIMESTAMP, '2026-10-01 00:00:00'),
            (11, '/media/renamed.mkv', 'renamed.mkv', 'mkv', 10, 1, CURRENT_TIMESTAMP, NULL)");
        $this->db->exec("INSERT INTO media_file_trash_entries (media_file_id, trashed_path) VALUES (10, '/trash/old.mkv')");
        $this->db->exec("INSERT INTO runtime.job_files (id, job_id, media_file_id, new_media_file_id, file_path, status, resolved_at) VALUES
            (100, 1, 10, 11, '/snapshot/old.mkv', 'evaluated', '2026-10-01 10:00:00'),
            (101, 2, 10, NULL, NULL, 'failed', '2026-10-01 10:00:01'),
            (102, 1, 0, NULL, '/missing/deleted.mkv', 'failed', '2026-10-01 10:00:00')");
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /** The repository, after the fixture's job_files rows are listed in their runs. */
    private function repo(): TaskFileHistoryRepository
    {
        $this->listSeededJobFiles($this->db);

        return $this->repo;
    }

    /** History retains deleted originals, resolves replacements, and falls back to saved paths. */
    public function testDeletedAndRenamedFilesRetainTheirHistory(): void
    {
        $result = $this->repo()->getFileHistoryPageForJob(1, 1, 10);
        $rows = $result->isSuccess() && is_array($result->getValue()['rows']) ? $result->getValue()['rows'] : [];
        $original = is_array($rows[0] ?? null) ? $rows[0] : [];
        $missing = is_array($rows[1] ?? null) ? $rows[1] : [];
        self::assertSame(['success', [100, 102], [
            '/media/old.mkv', 'old.mkv', '2026-10-01 00:00:00', '/trash/old.mkv',
            '/media/renamed.mkv', 'renamed.mkv', '/missing/deleted.mkv', null,
        ]], [
            $result->getStatus()->value, array_column($rows, 'id'), [
                $original['file_path'] ?? null, $original['filename'] ?? null, $original['original_deleted_at'] ?? null,
                $original['original_trashed_path'] ?? null, $original['new_file_path'] ?? null,
                $original['new_filename'] ?? null, $missing['file_path'] ?? null, $missing['filename'] ?? null,
            ],
        ]);
    }

    /**
     * A monitor row lists the copies its run kept and says whether its run recorded a track
     * edit, both from the main database. Another run's records never show on it.
     */
    public function testAMonitorRowCarriesItsRunsCopiesAndTrackEditRecord(): void
    {
        $this->db->exec("INSERT INTO task_trash_copies (id, media_file_id, source_path, job_id, task_key, role, trash_path, track, created_at) VALUES
            (7, 10, '/media/old.mkv', 1, 'scan', 'extracted_subtitle', '/media/.trash/old.en.srt', 3, '2026-10-01 10:00:00'),
            (8, 10, '/media/old.mkv', 2, 'other', 'cleaned_subtitle', '/media/.trash/old.clean.srt', NULL, '2026-10-01 10:00:00')");
        $this->db->exec("INSERT INTO task_track_reverts VALUES (10, 11, 1, '{}', '2026-10-01 10:00:00')");

        $page = self::assertSucceeded($this->repo()->getFileHistoryPageForJob(1, 1, 10));
        $rows = is_array($page['rows'] ?? null) ? $page['rows'] : [];

        self::assertSame([
            ['[{"id":7,"role":"extracted_subtitle","trash_path":"/media/.trash/old.en.srt","track":3,"track_json":null}]', 1],
            ['[]', 0],
        ], array_map(static fn(mixed $row): array => is_array($row) ? [$row['trash_copies_json'] ?? null, $row['has_track_revert'] ?? null] : [], $rows));
    }

    /**
     * A row whose file a later scan recorded as a new version names the live file now at the
     * same path, so the monitor can offer it. A row whose run made the new file itself names
     * none, because its After file is that one, and a row whose file is gone with nothing at
     * its path names none either.
     */
    public function testARowNamesTheNewerVersionAtItsPath(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at) VALUES
            (20, '/media/touched.mkv', 'touched.mkv', 'mkv', 10, 1, CURRENT_TIMESTAMP, '2026-10-02 00:00:00'),
            (21, '/media/touched.mkv', 'touched.mkv', 'mkv', 12, 2, CURRENT_TIMESTAMP, NULL),
            (22, '/media/gone.mkv', 'gone.mkv', 'mkv', 10, 1, CURRENT_TIMESTAMP, '2026-10-02 00:00:00')");
        $this->db->exec("INSERT INTO runtime.job_files (id, job_id, media_file_id, new_media_file_id, file_path, status, resolved_at) VALUES
            (103, 3, 20, NULL, NULL, 'evaluated', '2026-10-01 10:00:00'),
            (104, 3, 22, NULL, NULL, 'evaluated', '2026-10-01 10:00:00'),
            (105, 3, 10, 11, NULL, 'evaluated', '2026-10-01 10:00:00')");

        $page = self::assertSucceeded($this->repo()->getFileHistoryPageForJob(3, 1, 10));
        $rows = is_array($page['rows'] ?? null) ? $page['rows'] : [];

        self::assertSame(
            [[20, 21], [22, null], [10, null]],
            array_map(static fn(mixed $row): array => is_array($row) ? [$row['media_file_id'] ?? null, $row['later_media_file_id'] ?? null] : [], $rows),
        );
    }

    /** A history row is read only within its own job. */
    public function testHistoryIdScope(): void
    {
        $byId = $this->repo()->getFileHistoryByIdForJob(1, 100);
        self::assertSame(['/media/renamed.mkv', ['success', []], ['success', []]], [
            $byId->isSuccess() ? ($byId->getValue()['new_file_path'] ?? null) : null,
            $this->outcome($this->repo()->getFileHistoryByIdForJob(2, 100)),
            $this->outcome($this->repo()->getLatestFileHistoryForJobAndMediaFile(1, 99)),
        ]);
    }

    /** Monitor availability includes only requested jobs with surviving runtime rows. */
    public function testJobIdsWithHistoryAfterPruning(): void
    {
        $before = $this->repo()->jobIdsWithFileHistory([1, 1, 2, 999]);
        $subset = $this->repo()->jobIdsWithFileHistory([1]);
        $this->db->exec('DELETE FROM runtime.job_listed_files WHERE job_id = 1');
        $this->db->exec('DELETE FROM runtime.job_files WHERE job_id = 1');
        self::assertSame([['success', [1, 2]], ['success', [1]], ['success', []], ['success', [2]], 0, 'running'], [
            $this->outcome($before), $this->outcome($subset), $this->outcome($this->repo()->jobIdsWithFileHistory([])),
            $this->outcome($this->repo()->jobIdsWithFileHistory([1, 2])),
            self::assertSucceeded($this->repo()->getTabCountsForJob(1))['all'],
            $this->db->querySingle('SELECT status FROM jobs WHERE id = 1'),
        ]);
    }

    /** Paging clamps bounds, keeps the list order, and searches replacement paths. */
    public function testPagingBoundsOrderingAndSearch(): void
    {
        $values = [];
        foreach ([
            $this->repo()->getFileHistoryPageForJob(1, -1, 0), $this->repo()->getFileHistoryPageForJob(1, 999, 1),
            $this->repo()->getFileHistoryPageForJob(1, 1, 2000, '  RENAMED  '),
            $this->repo()->getFileHistoryPageForJob(1, 99, 3, 'absent'),
        ] as $result) {
            $row = $result->isSuccess() ? $result->getValue() : [];
            $values[] = [$row['page'] ?? null, $row['page_size'] ?? null, $row['total'] ?? null,
                $row['total_pages'] ?? null, array_column(is_array($row['rows'] ?? null) ? $row['rows'] : [], 'id')];
        }
        self::assertSame([[1, 1, 2, 2, [100]], [2, 1, 2, 2, [102]], [1, 1000, 1, 1, [100]], [1, 3, 0, 1, []]], $values);
    }

    /** Failure groups mask current and recorded paths and combine errors across folders. */
    public function testFailureGroupingMasksPathsAndSortsByCount(): void
    {
        $stmt = $this->db->prepare('UPDATE runtime.job_files SET status = :status, file_path = :path, report_json = :report WHERE id = 100');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':status', 'failed', SQLITE3_TEXT);
        $stmt->bindValue(':path', 'C:\\saved\\old.mkv', SQLITE3_TEXT);
        $stmt->bindValue(':report', '{"v":1,"summary":"Cannot open /media/old.mkv or C:/saved/old.mkv or old.mkv","details":[]}', SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        $this->db->exec("INSERT INTO runtime.job_files (id, job_id, media_file_id, file_path, status, report_json) VALUES
            (103, 1, 0, '/a/one.mkv', 'failed', '{\"v\":1,\"summary\":\"Disk full\",\"details\":[]}'),
            (104, 1, 0, '/b/two.mkv', 'failed', '{\"v\":1,\"summary\":\"Disk full\",\"details\":[]}' )");
        $groups = $this->repo()->getFailureGroupsForJob(1);

        self::assertTrue($groups->isSuccess());
        self::assertSame(['reason' => 'Disk full', 'count' => 2, 'folder' => ''], $groups->getValue()[0]);
        self::assertContains(['reason' => 'Cannot open … or … or …', 'count' => 1, 'folder' => '/media'], $groups->getValue());
        self::assertContains(['reason' => 'Failed', 'count' => 1, 'folder' => '/missing'], $groups->getValue());
    }

    /** Every read returns a database failure when its table or selected column cannot be read. */
    #[DataProvider('readFailures')]
    public function testQueryFailures(string $operation): void
    {
        $repo = $this->repo();
        $this->db->enableExceptions(false);
        if ($operation === 'pageRows') {
            $this->db->setAuthorizer(static fn(int $action, ?string $table, ?string $column): int
                => $action === 20 && $table === 'task_trash_copies' && $column === 'trash_path'
                    ? \Pdo\Sqlite::DENY : \Pdo\Sqlite::OK);
        } else {
            // The list answers every read of a run's files, and job_files the reads by its own id.
            $this->db->exec('DROP TABLE ' . ($operation === 'byId' ? 'runtime.job_files' : 'runtime.job_listed_files'));
        }
        $result = match ($operation) {
            'ids' => $repo->jobIdsWithFileHistory([1]),
            'pageCount', 'pageRows' => $repo->getFileHistoryPageForJob(1, 1, 10),
            'tabs' => $repo->getTabCountsForJob(1),
            'groups' => $repo->getFailureGroupsForJob(1),
            'paths' => $repo->getFailedFilePathsForJob(1),
            'latest' => $repo->getLatestFileHistoryForJobAndMediaFile(1, 10),
            default => $repo->getFileHistoryByIdForJob(1, 100),
        };
        self::assertSame(['failure', 'database_failure'], $this->outcome($result));
    }

    /** @return array<string, array{string}> */
    public static function readFailures(): array
    {
        $cases = [];
        foreach (['ids', 'pageCount', 'pageRows', 'tabs', 'groups', 'paths', 'latest', 'byId'] as $name) {
            $cases[$name] = [$name];
        }
        return $cases;
    }

    /** Paging retains middle pages, rounds upward, and searches lowercase Unicode paths. */
    public function testPagingAndUnicodeSubstringSearch(): void
    {
        $this->db->exec("INSERT INTO runtime.job_files (id, job_id, media_file_id, file_path, status)
            VALUES (103, 1, 0, '/x/café-abc.mkv', 'failed'), (104, 1, 0, '/x/last.mkv', 'failed'),
                (105, 2, 0, '/x/café-other.mkv', 'failed')");
        $page = $this->repo()->getFileHistoryPageForJob(1, 2, 2);
        self::assertTrue($page->isSuccess());
        self::assertSame(2, $page->getValue()['page']);
        self::assertSame(2, $page->getValue()['total_pages']);
        self::assertIsArray($page->getValue()['rows']);
        self::assertCount(2, $page->getValue()['rows']);
        $this->db->exec("INSERT INTO runtime.job_files (id, job_id, media_file_id, file_path, status) VALUES (106, 1, 0, '/x/tail.mkv', 'failed')");
        $last = $this->repo()->getFileHistoryPageForJob(1, 3, 2);
        self::assertTrue($last->isSuccess());
        self::assertSame(3, $last->getValue()['total_pages']);
        self::assertIsArray($last->getValue()['rows']);
        self::assertCount(1, $last->getValue()['rows']);
        $searched = $this->repo()->getFileHistoryPageForJob(1, 1, 2, 'FÉ-ab');
        self::assertTrue($searched->isSuccess());
        self::assertIsArray($searched->getValue()['rows']);
        self::assertSame([103], array_column($searched->getValue()['rows'], 'id'));
        $rounded = $this->repo()->getFileHistoryPageForJob(1, 99, 3);
        self::assertTrue($rounded->isSuccess());
        self::assertSame(2, $rounded->getValue()['page']);
        self::assertSame(2, $rounded->getValue()['total_pages']);
        self::assertIsArray($rounded->getValue()['rows']);
        self::assertCount(2, $rounded->getValue()['rows']);
    }
}
