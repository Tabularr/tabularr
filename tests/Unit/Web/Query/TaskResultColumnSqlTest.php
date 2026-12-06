<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaTable\Presets\AdditionalFiles;
use App\Web\Models\MediaQueryState;
use App\Web\Models\MediaTableRow;
use App\Web\Query\AdditionalFilesMaterializer;
use App\Web\Query\CalculatedRollupMaterializer;
use App\Web\Query\FilterSetMaterializer;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\FolderSetMaterializer;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\TaskResultColumnSql;
use App\Web\Query\TransientCountMemo;
use App\Web\Repositories\FolderInterleavedPaginator;
use App\Web\Repositories\MediaTableRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\ListsSeededJobFiles;
use Tests\Support\Web\MissingCountCache;
use Tests\Support\Web\RowHydratorFactory;
use Tests\Support\Web\SeedsMediaTableRows;

/**
 * A results view sorted and filtered by its run's recorded values, against a seeded run.
 *
 * Season 01 holds a match, a Majority row, a skipped file linked to its group and a file
 * outside the run. Season 02 holds two matches, one without a deviation. Each season's
 * group records its average size, and every file records its deviation and resolution.
 */
final class TaskResultColumnSqlTest extends TestCase
{
    use ListsSeededJobFiles;
    use SeedsMediaTableRows;

    private const int JOB = 9;

    /** @var array<int, array{key: string, label: string, type: string, scope: string}> */
    private const array COLUMNS = [
        ['key' => 'average_filesize', 'label' => 'Season Avg Size', 'type' => 'bytes', 'scope' => 'group'],
        ['key' => 'deviation_pct', 'label' => 'Size Deviation %', 'type' => 'decimal', 'scope' => 'file'],
        ['key' => 'resolution', 'label' => 'Resolution', 'type' => 'text', 'scope' => 'file'],
    ];

    private SqliteConnection $db;
    private MediaTableRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($this->db);
        $database->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($database, new SchemaDdlOperations($database, $logger)))->create();
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new RuntimeSchema())->ensure($this->db);

        $clock = new SystemMonotonicClock();
        $builder = new MediaTableQueryBuilder();
        $factory = new SqliteRunnerFactory();
        $cache = new MissingCountCache();
        $handler = new ResultHandler($logger);
        $hydrator = RowHydratorFactory::withoutDiskCheck();
        $memo = new TransientCountMemo(new ConnectionChangeProbe($database, $factory, $logger, $handler));
        $this->repository = new MediaTableRepository(
            $clock,
            $database,
            $logger,
            $builder,
            $factory,
            $hydrator,
            new FolderInterleavedPaginator($clock, $database, $logger, $builder, new FolderGroupQueryBuilder(), $factory, $cache, $handler, $hydrator, $memo, self::createStub(FolderSetMaterializer::class), self::createStub(\App\Web\Query\FolderStructureKeeper::class), new \App\Web\Query\FolderCountLock(sys_get_temp_dir()), self::createStub(\App\Web\Query\KeptFolderViews::class)),
            self::createStub(CalculatedRollupMaterializer::class),
            self::createStub(FilterSetMaterializer::class),
            new AdditionalFilesMaterializer($clock, $database, $factory, $logger, $handler, $builder, new ConnectionChangeProbe($database, $factory, $logger, $handler), \Tests\Support\Web\SharedQuerySetsFixture::store($database, $logger)),
            $cache,
            $handler,
            $memo,
            self::createStub(\App\Web\Repositories\SearchFileEstimate::class),
        );

        $this->seedTitle(1, 'Show', '/lib/Show');
        $this->seedFile(101, 1, '/lib/Show/Season 01/S01E01.mkv');
        $this->seedFile(102, 1, '/lib/Show/Season 01/S01E02.mkv');
        $this->seedFile(103, 1, '/lib/Show/Season 01/S01E03.mkv');
        $this->seedFile(104, 1, '/lib/Show/Season 01/S01E04.mkv');
        $this->seedFile(201, 1, '/lib/Show/Season 02/S02E01.mkv');
        $this->seedFile(202, 1, '/lib/Show/Season 02/S02E02.mkv');
        self::assertTrue($this->db->exec(sprintf(<<<'SQL'
            INSERT INTO runtime.job_data_groups (id, job_id, group_key, data_json) VALUES
                (1, %1$d, 'Season 01', '{"average_filesize":5000}'),
                (2, %1$d, 'Season 02', '{"average_filesize":9000}'),
                (3, 8, 'Season 01', '{"average_filesize":1}');
            INSERT INTO runtime.job_files (job_id, media_file_id, status, matched, data_group_id, data_json) VALUES
                (%1$d, 101, 'evaluated', 1, 1, '{"deviation_pct":40.5,"resolution":"1080p"}'),
                (%1$d, 102, 'evaluated', 0, 1, '{"deviation_pct":-20,"resolution":"720p"}'),
                (%1$d, 103, 'skipped', 0, 1, NULL),
                (%1$d, 201, 'evaluated', 1, 2, '{"deviation_pct":300,"resolution":"2160p"}'),
                (%1$d, 202, 'evaluated', 1, 2, '{"deviation_pct":"","resolution":"480p"}'),
                (8, 104, 'evaluated', 1, 3, '{"deviation_pct":999,"resolution":"1080p"}');
            SQL, self::JOB)));
        $this->listSeededJobFiles($this->db);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{string, string, list<int>}> */
    public static function sorts(): iterable
    {
        yield 'a deviation, largest first, with the files that have none last' => ['task_result.deviation_pct', 'desc', [201, 101, 102, 103, 202]];
        yield 'a deviation, smallest first, with the files that have none last' => ['task_result.deviation_pct', 'asc', [102, 101, 201, 103, 202]];
        yield 'the Result column, matches first in path order' => ['task_result.match', 'asc', [101, 201, 202, 102, 103]];
        yield 'the Result column, matches last' => ['task_result.match', 'desc', [103, 102, 101, 201, 202]];
        yield 'a group value, read from each file\'s group' => ['task_result.average_filesize', 'desc', [201, 202, 101, 102, 103]];
        yield 'a text value' => ['task_result.resolution', 'asc', [101, 201, 202, 102, 103]];
    }

    /** @param list<int> $expected */
    #[DataProvider('sorts')]
    public function testAResultColumnSortsTheRunsFiles(string $sort, string $dir, array $expected): void
    {
        $state = $this->resultsState();
        $state->sort = $sort;
        $state->dir = $dir;

        self::assertSame($expected, $this->rowIds($state));
    }

    public function testTheFolderViewSortsEachFolderByTheRunsValue(): void
    {
        $state = $this->resultsState();
        $state->view = 'folder';
        $state->sort = 'task_result.deviation_pct';
        $state->dir = 'desc';

        self::assertSame([101, 102, 103, 201, 202], $this->rowIds($state));
    }

    public function testAWidenedViewSortsTheFilesOutsideTheRunLast(): void
    {
        $state = $this->resultsState();
        $state->additionalFiles = AdditionalFiles::WholeFolder;
        $state->sort = 'task_result.match';
        $state->dir = 'asc';

        self::assertSame([101, 201, 202, 102, 103, 104], $this->rowIds($state));
    }

    /** @return iterable<string, array{array<string, mixed>, list<int>}> */
    public static function rules(): iterable
    {
        yield 'a number above a value' => [['field' => 'deviation_pct', 'operator' => 'gt', 'values' => ['30']], [101, 201]];
        yield 'a number equal to a value' => [['field' => 'deviation_pct', 'operator' => 'eq', 'values' => ['-20']], [102]];
        yield 'a number with no value' => [['field' => 'deviation_pct', 'operator' => 'is_null', 'values' => []], [103, 202]];
        yield 'a group size above a size' => [['field' => 'average_filesize', 'operator' => 'gte', 'values' => ['9000']], [201, 202]];
        yield 'text in any case' => [['field' => 'resolution', 'operator' => 'contains', 'values' => ['1080P']], [101]];
        yield 'text equal in any case' => [['field' => 'resolution', 'operator' => 'eq', 'values' => ['720P']], [102]];
        yield 'the matches' => [['field' => 'match', 'operator' => 'eq', 'values' => ['match']], [101, 201, 202]];
        yield 'everything but the matches' => [['field' => 'match', 'operator' => 'neq', 'values' => ['match']], [102, 103]];
        yield 'an operator the kind does not offer' => [['field' => 'deviation_pct', 'operator' => 'contains', 'values' => ['4']], []];
        yield 'a field the run did not record' => [['field' => 'bitrate', 'operator' => 'gt', 'values' => ['1']], []];
    }

    /**
     * @param array<string, mixed> $rule
     * @param list<int> $expected
     */
    #[DataProvider('rules')]
    public function testAResultRuleFiltersTheRunsFiles(array $rule, array $expected): void
    {
        $state = $this->resultsState();
        $state->filterRules = [['source' => 'task_result', 'enabled' => true] + $rule];

        self::assertSame($expected, $this->rowIds($state));
    }

    public function testAResultRuleMatchesNothingOutsideAResultsView(): void
    {
        $state = $this->resultsState();
        $state->taskResultJobId = null;
        $state->taskResultColumns = null;
        $state->filterRules = [['source' => 'task_result', 'field' => 'deviation_pct', 'operator' => 'gt', 'values' => ['30'], 'enabled' => true]];

        self::assertSame([], $this->rowIds($state));
    }

    public function testAResultSortWithoutItsRunFallsBackToPathOrder(): void
    {
        $state = $this->resultsState();
        $state->taskResultColumns = null;
        $state->sort = 'task_result.deviation_pct';

        self::assertSame([101, 102, 103, 201, 202], $this->rowIds($state));
    }

    /**
     * A list of the results view holds its rows in its order, whichever column it sorts by, with
     * the empty values last, the files shown around it, and the files it removed.
     */
    public function testAListOfTheResultsViewHoldsItsRowsInOrder(): void
    {
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-11-01 00:00:00', deleted_reason = 'deleted' WHERE id IN (102, 202)");
        $compared = 0;
        foreach (['task_result.deviation_pct', 'task_result.match', 'task_result.average_filesize', 'task_result.resolution', 'task_result.bitrate', 'file.file_path', 'duration', 'title'] as $sort) {
            foreach (['asc', 'desc'] as $dir) {
                foreach (['flat', 'folder'] as $view) {
                    foreach ([[false, AdditionalFiles::MatchingFiles], [true, AdditionalFiles::MatchingFiles], [false, AdditionalFiles::WholeFolder], [false, AdditionalFiles::WholeTitle]] as [$removed, $additional]) {
                        $state = $this->resultsState();
                        [$state->sort, $state->dir, $state->view, $state->taskResultListsRemovedFiles, $state->additionalFiles] = [$sort, $dir, $view, $removed, $additional];
                        $shown = $this->rowIds($state);
                        self::assertCount($removed || $additional !== AdditionalFiles::MatchingFiles ? 4 : 3, $shown);
                        self::assertSame($shown, $this->listedIds($state), implode(' ', [$sort, $dir, $view, $removed ? 'removed' : '', $additional->value]));
                        $compared++;
                    }
                }
            }
        }
        self::assertSame(128, $compared);
    }

    public function testTheValueExpressionsReadTheRunsOwnRows(): void
    {
        $sql = TaskResultColumnSql::forRun(self::JOB, self::COLUMNS, true);

        self::assertTrue($sql->has('match'));
        self::assertFalse(TaskResultColumnSql::forRun(self::JOB, self::COLUMNS, false)->has('match'));
        self::assertSame('number', $sql->kind('average_filesize'));
        self::assertNull($sql->kind('bitrate'));
        self::assertNull($sql->valueExpression('bitrate'));
        self::assertNull($sql->sortExpression('bitrate', 'NOCASE'));
        $value = (string) $sql->valueExpression('deviation_pct');
        self::assertStringContainsString('trf.job_id = 9 AND trf.media_file_id = mf.id AND trf.media_file_id > 0', $value);
        self::assertStringContainsString("'$.\"deviation_pct\"'", $value);
    }

    private function resultsState(): MediaQueryState
    {
        $state = MediaQueryState::forFilterRules([]);
        $state->perPage = 100;
        $state->mode = 'virtual';
        $state->taskResultJobId = self::JOB;
        $state->taskResultColumns = TaskResultColumnSql::forRun(self::JOB, self::COLUMNS, true);

        return $state;
    }

    /** @return list<int> */
    private function rowIds(MediaQueryState $state): array
    {
        $result = $this->repository->fetchRows($state);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        /** @var array{rows: list<MediaTableRow>} $payload */
        $payload = $result->getValue();

        return array_map(static fn(MediaTableRow $row): int => $row->id, $payload['rows']);
    }

    /**
     * The file ids of a list of the whole table, in its order.
     *
     * @return list<int>
     */
    private function listedIds(MediaQueryState $state): array
    {
        $opened = $this->repository->openRowList(clone $state);
        self::assertTrue($opened->isSuccess(), $opened->getMessage());
        $ids = $this->repository->rowListIds(0, 100);
        self::assertTrue($ids->isSuccess(), $ids->getMessage());
        $this->repository->closeRowList();
        self::assertSame($opened->getValue(), count($ids->getValue()));

        return $ids->getValue();
    }
}
