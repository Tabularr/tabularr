<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Core\Database\MainDatabase;
use App\Core\Database\QueryPlanAuditor;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Models\LogLevel;
use App\Core\Utils\RowCast;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Web\SeedsMediaTableRows;

/** Task results seek job membership without rebuilding the job's input list per folder. */
final class TaskResultMembershipPlanTest extends TestCase
{
    use SeedsMediaTableRows;

    private SqliteConnection $db;
    private MediaTableQueryBuilder $builder;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($this->db);
        $logger = new SpyLogger();
        (new CurrentSchema($database, new SchemaDdlOperations($database, $logger)))->create();
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        $this->builder = new MediaTableQueryBuilder();
        $this->seedTitle(1, 'Alpha', '/lib/Alpha');
        foreach (range(1, 6) as $id) {
            $this->seedFile($id, 1, '/lib/Alpha/' . $id . '.mkv', $id === 6 ? '2026-10-25 00:00:00' : null);
        }
        $this->insert('runtime.job_files', ['job_id' => 42, 'media_file_id' => 1, 'matched' => 1]);
        $this->insert('runtime.job_files', ['job_id' => 42, 'media_file_id' => 2, 'data_group_id' => 7]);
        $this->insert('runtime.job_files', ['job_id' => 42, 'media_file_id' => 3, 'data_json' => '{}']);
        $this->insert('runtime.job_files', ['job_id' => 42, 'media_file_id' => 4, 'matched' => 0]);
        $this->insert('runtime.job_files', ['job_id' => 43, 'media_file_id' => 5, 'matched' => 1]);
        $this->insert('runtime.job_files', ['job_id' => 42, 'media_file_id' => 6, 'matched' => 1]);
        $this->insert('runtime.job_files', ['job_id' => 42, 'media_file_id' => 0, 'file_path' => '/lib/Alpha/unresolved.mkv', 'matched' => 1]);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testFolderSliceSeeksTheJobAndFileKey(): void
    {
        $query = $this->builder->buildFolderSliceQuery($this->state(), [])->forDirectory('/lib/Alpha', 0, 200);

        $this->assertJobFileSeek($query);
    }

    public function testSingleResultRowSeeksTheJobAndFileKey(): void
    {
        $this->assertJobFileSeek($this->builder->buildSingleRowQuery(1, [], 42));
    }

    public function testSmallResultGroupsSeekMediaFilesById(): void
    {
        $builder = new FolderGroupQueryBuilder();
        foreach ([$builder->buildGroupCountQuery($this->state()), $builder->buildGroupStructureQuery($this->state(), [], 3)] as $query) {
            self::assertMatchesRegularExpression('/SEARCH mf .*\browid=\?/', $this->plan($query));
            self::assertStringNotContainsString('SCAN mf', $this->plan($query));
        }
    }

    public function testTheResultsJobIsBoundInTheMembershipStatement(): void
    {
        $query = $this->builder->buildCountQuery($this->state());

        self::assertContains([42, SQLITE3_INTEGER], $query->bindings);
        self::assertStringNotContainsString('job_id = 42', $query->sql);
        self::assertStringContainsString('idx_job_files_job_media (job_id=? AND media_file_id>?)', $this->plan($query));
    }

    public function testSelectedFolderCountDoesNotAttributeTheMediaPathToJobFiles(): void
    {
        $query = $this->builder->buildSelectionCountQuery($this->state(), [], ['/lib/Alpha']);
        $logger = new SpyLogger();

        (new QueryPlanAuditor($logger))->audit($this->db, $query->sql);

        self::assertSame([], $logger->messagesAt(LogLevel::Notice));
        self::assertSame(3, $this->rows($query)[0]['cnt']);
    }

    public function testOnlyLiveResultBearingFilesOfThisJobAreShown(): void
    {
        $query = $this->builder->buildFolderSliceQuery($this->state(), [])->forDirectory('/lib/Alpha', 0, 200);

        self::assertSame([1, 2, 3], array_column($this->rows($query), 'id'));
        self::assertSame([], $this->rows($this->builder->buildSingleRowQuery(4, [], 42)));
        self::assertSame([], $this->rows($this->builder->buildSingleRowQuery(5, [], 42)));
    }

    public function testAResultsSliceShowsTheRenamedSuccessorUnderItsNewName(): void
    {
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-10-25 00:00:00' WHERE id = 1");
        $this->seedFile(7, 1, '/lib/Alpha/renamed.mkv');
        $this->db->exec('UPDATE runtime.job_files SET media_file_id = 7 WHERE job_id = 42 AND media_file_id = 1');
        $query = $this->builder->buildFolderSliceQuery($this->state(), [])->forDirectory('/lib/Alpha', 0, 200);
        $rows = $this->rows($query);

        self::assertSame([2, 3, 7], array_column($rows, 'id'));
        self::assertSame('renamed.mkv', $rows[2]['filename']);
    }

    public function testARunThatListsRemovedFilesShowsEveryFileItSettledLiveOrNot(): void
    {
        $this->listRun();
        $state = $this->state();
        $state->taskResultListsRemovedFiles = true;
        $query = $this->builder->buildFolderSliceQuery($state, [])->forDirectory('/lib/Alpha', 0, 200);

        self::assertSame([1, 6], array_column($this->rows($query), 'id'), 'A skipped or queued file is not listed, and a removed one is.');
        self::assertSame([2], array_values($this->rows($this->builder->buildCountQuery($state))[0] ?? []));
    }

    public function testARemovedFilesSliceSeeksItsFolderPathRangeAndKeepsOutSubfolders(): void
    {
        $this->listRun();
        $this->seedFile(8, 1, '/lib/Alpha/Extras/8.mkv', '2026-10-25 00:00:00');
        $this->seedFile(9, 1, '/lib/Alpha0/9.mkv', '2026-10-25 00:00:00');
        $this->db->exec('INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id, state) VALUES (42, 5, 8, 3), (42, 6, 9, 3)');
        $state = $this->state();
        $state->taskResultListsRemovedFiles = true;
        $query = $this->builder->buildFolderSliceQuery($state, [])->forDirectory('/lib/Alpha', 0, 200);

        self::assertStringContainsString('SEARCH mf USING INDEX idx_media_files_path_range (file_path>? AND file_path<?)', $this->plan($query), 'No directory index holds removed rows, and a scan read every file row per folder.');
        self::assertStringNotContainsString('SCAN mf', $this->plan($query));
        self::assertSame([1, 6], array_column($this->rows($query), 'id'), 'A file in a subfolder or a sibling folder belongs to its own folder.');
        self::assertSame([8], array_column($this->rows($this->builder->buildFolderSliceQuery($state, [])->forDirectory('/lib/Alpha/Extras', 0, 200)), 'id'));
    }

    public function testARemovedRowRefreshesOnlyInARunThatListsRemovedFiles(): void
    {
        $this->listRun();

        self::assertSame([6], array_column($this->rows($this->builder->buildSingleRowQuery(6, [], 42, true)), 'id'));
        self::assertSame([], $this->rows($this->builder->buildSingleRowQuery(4, [], 42, true)), 'A skipped file stays out.');
        self::assertSame([], $this->rows($this->builder->buildSingleRowQuery(6, [], 42)), 'Any other run shows live files only.');
    }

    /** Job 42's list: 1 changed, 6 unchanged though removed, 4 skipped and 3 still queued. */
    private function listRun(): void
    {
        foreach ([[1, 1, 2], [2, 6, 3], [3, 4, 4], [4, 3, 0]] as [$seq, $mediaFileId, $state]) {
            $this->db->exec("INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id, state) VALUES (42, $seq, $mediaFileId, $state)");
        }
    }

    private function assertJobFileSeek(BuiltQuery $query): void
    {
        self::assertMatchesRegularExpression('/SEARCH .* USING INDEX idx_job_files_job_media \(job_id=\? AND media_file_id=\?\)/', $this->plan($query));
        self::assertStringNotContainsString('LIST SUBQUERY', $this->plan($query));
    }

    private function plan(BuiltQuery $query): string
    {
        $rows = $this->rows(new BuiltQuery('EXPLAIN QUERY PLAN ' . $query->sql, $query->bindings));
        return implode(' | ', array_map(static fn(array $row): string => RowCast::string($row['detail'] ?? null), $rows));
    }

    /** @return list<array<string, mixed>> */
    private function rows(BuiltQuery $query): array
    {
        $statement = $this->db->prepare($query->sql);
        self::assertNotFalse($statement, $this->db->lastErrorMsg());
        foreach ($query->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }
        $result->finalize();
        $statement->close();
        return $rows;
    }

    private function state(): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->path = '';
        $state->sort = 'filename';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 200;
        $state->view = 'folder';
        $state->mode = 'virtual';
        $state->taskResultJobId = 42;
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        return $state;
    }
}
