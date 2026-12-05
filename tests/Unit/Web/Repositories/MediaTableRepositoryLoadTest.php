<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Config\SettingsRegistry;
use App\Core\Database\BuiltQuery;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Web\Models\MediaQueryState;
use App\Web\Models\MediaTableRow;
use App\Web\Query\AdditionalFilesMaterializer;
use App\Web\Query\CalculatedRollupMaterializer;
use App\Web\Query\FilterSetMaterializer;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Repositories\FolderInterleavedPaginator;
use App\Web\Repositories\MediaTableRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\MissingCountCache;
use Tests\Support\Web\RowHydratorFactory;
use Tests\Support\Web\SeedsMediaTableRows;

/**
 * The table loads of {@see MediaTableRepository} against the real {@see CurrentSchema}: the
 * page and its total, the id and path lists, the range, the selection count and one row.
 */
#[AllowMockObjectsWithoutExpectations]
final class MediaTableRepositoryLoadTest extends TestCase
{
    use SeedsMediaTableRows;

    private SqliteConnection $db;
    private MediaTableRepository $repository;

    /** @var MockObject&CalculatedRollupMaterializer */
    private CalculatedRollupMaterializer $rollupMaterializer;
    /** @var MockObject&FolderInterleavedPaginator */
    private FolderInterleavedPaginator $folderPaginator;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));

        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);

        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();

        $this->rollupMaterializer = $this->createMock(CalculatedRollupMaterializer::class);
        $this->folderPaginator = $this->createMock(FolderInterleavedPaginator::class);

        $this->repository = new MediaTableRepository(
            new \App\Core\Utils\SystemMonotonicClock(),
            $mainDatabase,
            $logger,
            new MediaTableQueryBuilder(),
            new SqliteRunnerFactory(),
            RowHydratorFactory::withoutDiskCheck(),
            $this->folderPaginator,
            $this->rollupMaterializer,
            self::createStub(FilterSetMaterializer::class),
            self::createStub(AdditionalFilesMaterializer::class),
            new MissingCountCache(),
            self::createStub(ResultHandler::class),
            new \App\Web\Query\TransientCountMemo(new \App\Core\Database\Changes\ConnectionChangeProbe($mainDatabase, new SqliteRunnerFactory(), $logger, new ResultHandler($logger))),
            self::createStub(\App\Web\Repositories\SearchFileEstimate::class),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * Global calculated rollups are materialized into a TEMP table for the duration of one
     * fetch and dropped afterwards. Skipping the cleanup leaks the table into the next
     * request on this worker, which never dies.
     */
    public function testAMaterializedRollupIsCleanedUpAfterTheFetch(): void
    {
        $this->rollupMaterializer->method('materializeForRequest')->willReturn(true);
        $this->rollupMaterializer->expects($this->once())->method('cleanup');

        self::assertTrue($this->repository->fetchRows($this->state())->isSuccess());
    }

    public function testNothingIsCleanedUpWhenNothingWasMaterialized(): void
    {
        $this->rollupMaterializer->method('materializeForRequest')->willReturn(false);
        $this->rollupMaterializer->expects($this->never())->method('cleanup');

        self::assertTrue($this->repository->fetchRows($this->state())->isSuccess());
    }

    /**
     * The folder + virtual-scroll pairing is the one combination that needs folder headers
     * counted in `total_rows` and emitted once at their canonical position, so it goes
     * through the interleaved paginator instead of the file-only path. Any other pairing
     * that reached it would get a different total and a jumping scrollbar.
     */
    public function testOnlyTheFolderVirtualPairingGoesThroughTheInterleavedPaginator(): void
    {
        $this->rollupMaterializer->method('materializeForRequest')->willReturn(false);
        $this->folderPaginator->expects($this->once())
            ->method('fetch')
            ->willReturn(Result::successWithArray(['rows' => [], 'total_rows' => 0]));

        foreach ([['folder', 'virtual'], ['folder', 'paged'], ['flat', 'virtual']] as [$view, $mode]) {
            self::assertTrue(
                $this->repository->fetchRows($this->state(view: $view, mode: $mode))->isSuccess(),
                $view . '/' . $mode . ' should still answer a page',
            );
        }
    }

    public function testFetchRowsReportsTheTotalAlongsideThePageItReturned(): void
    {
        $this->rollupMaterializer->method('materializeForRequest')->willReturn(false);
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/S01E02.mkv');

        $payload = $this->successArray($this->repository->fetchRows($this->state()));

        self::assertSame(2, $payload['total_rows']);
        self::assertIsArray($payload['rows']);
        self::assertCount(2, $payload['rows']);
    }

    /**
     * A virtual-scroll page after the first carries the total the client already holds, and
     * the count it would otherwise recompute is the whole cost of such a page under a wide
     * filter preset: 2.8 to 5.2 s against 10 to 22 ms for the rows.
     *
     * The proof is that no count query is built at all. A total of 999 against two seeded
     * files also shows the reported figure is the client's own and not a recomputed one.
     */
    public function testALaterVirtualPageReportsTheTotalItWasGivenAndBuildsNoCount(): void
    {
        $this->rollupMaterializer->method('materializeForRequest')->willReturn(false);
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/S01E02.mkv');

        $builder = $this->countingBuilder();
        $builder->expects($this->never())->method('buildCountQuery');

        $state = $this->state(mode: 'virtual');
        $state->page = 2;
        $state->perPage = 1;
        $state->knownTotalRows = 999;

        $payload = $this->successArray($this->repositoryUsing($builder)->fetchRows($state));

        self::assertSame(999, $payload['total_rows']);
        self::assertCount(1, $this->nested($payload, 'rows'), 'The page itself is still read.');
    }

    /**
     * The other half, and the one that keeps the skip from becoming the default: a request
     * carrying no client total counts the filtered set as it always did.
     */
    public function testAPageWithNoClientTotalStillCountsTheFilteredSet(): void
    {
        $this->rollupMaterializer->method('materializeForRequest')->willReturn(false);
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/S01E02.mkv');

        $builder = $this->countingBuilder();
        $builder->expects($this->once())->method('buildCountQuery')
            ->willReturnCallback(static function (MediaQueryState $s, array $keys = []): BuiltQuery {
                /** @var string[] $keys */
                return (new MediaTableQueryBuilder())->buildCountQuery($s, $keys);
            });

        $payload = $this->successArray($this->repositoryUsing($builder)->fetchRows($this->state(mode: 'virtual')));

        self::assertSame(2, $payload['total_rows']);
    }

    /**
     * The page's statement is built knowing how many files the request matches, from the count
     * or from the total the client holds, so a filter that matches few files can seek its own
     * index, see {@see \App\Web\Query\MediaTableIndexHints::filterSeekIndex()}.
     */
    public function testThePageStatementIsBuiltKnowingHowManyFilesMatch(): void
    {
        $this->rollupMaterializer->method('materializeForRequest')->willReturn(false);
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/S01E02.mkv');

        foreach ([[null, 2], [999, 999]] as [$known, $expected]) {
            $counted = [];
            $builder = $this->getMockBuilder(MediaTableQueryBuilder::class)->onlyMethods(['buildDataQuery'])->getMock();
            $builder->method('buildDataQuery')->willReturnCallback(static function (MediaQueryState $s, array $keys = []) use (&$counted): BuiltQuery {
                $counted[] = $s->countedRows;

                /** @var string[] $keys */
                return (new MediaTableQueryBuilder())->buildDataQuery($s, $keys);
            });
            $state = $this->state(mode: 'virtual');
            $state->knownTotalRows = $known;

            self::assertTrue($this->repositoryUsing($builder)->fetchRows($state)->isSuccess());
            self::assertSame([$expected], $counted);
        }
    }

    /**
     * The page's statement of a filter of several rules is built knowing which rule's index
     * finds the fewest files, so it never seeks a rule that matches most of the library, see
     * {@see \App\Web\Query\MediaTableIndexHints::filterSeekIndex()}.
     */
    public function testThePageStatementOfSeveralRulesIsBuiltKnowingItsNarrowestRule(): void
    {
        $this->rollupMaterializer->method('materializeForRequest')->willReturn(false);
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/S01E02.mkv');
        $this->seedFile(102, 1, '/media/tv/The Show/S01E02.srt');

        $narrowest = [];
        $sql = [];
        $builder = $this->getMockBuilder(MediaTableQueryBuilder::class)->onlyMethods(['buildDataQuery'])->getMock();
        $builder->method('buildDataQuery')->willReturnCallback(static function (MediaQueryState $s, array $keys = []) use (&$narrowest, &$sql): BuiltQuery {
            $narrowest[] = $s->narrowestRuleIndex;

            /** @var string[] $keys */
            $query = (new MediaTableQueryBuilder())->buildDataQuery($s, $keys);
            $sql[] = $query->sql;

            return $query;
        });
        $state = $this->state(mode: 'virtual');
        $state->activeLibraryIds = [];
        $state->filterRules = [
            ['source' => 'file', 'field' => 'created_at', 'operator' => 'gt', 'values' => ['2000-01-01'], 'connector' => 'and'],
            ['source' => 'file', 'field' => 'file_type', 'operator' => 'eq', 'values' => ['SRT Subtitle'], 'connector' => 'and'],
        ];

        $payload = $this->successArray($this->repositoryUsing($builder)->fetchRows($state));

        self::assertSame(1, $payload['total_rows']);
        self::assertSame(['idx_media_files_sort_file_extension'], $narrowest);
        self::assertStringContainsString('INDEXED BY idx_media_files_sort_file_extension', $sql[0]);
    }

    public function testFetchAllIdsReturnsEveryMatchingIdAndItsOwnTotal(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/S01E02.mkv');

        $payload = $this->successArray($this->repository->fetchAllIds($this->state()));

        // The ids come back as whatever SQLite handed the driver, so compare on value.
        $ids = array_map(Cast::toInt(...), $this->nested($payload, 'ids'));
        self::assertSame([100, 101], $ids);
        self::assertSame(2, $payload['total']);
    }

    public function testRangeIdsFollowTheFlatTablesSortOrder(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/Zebra.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/Alpha.mkv');
        $this->seedFile(102, 1, '/media/tv/The Show/Middle.mkv');

        $state = $this->state();
        $state->sort = 'filename';
        $state->dir = 'asc';
        $payload = $this->successArray($this->repository->fetchIdsInRange($state, 101, 100));

        self::assertSame([101, 102, 100], $payload['ids']);
        self::assertSame([102, 100], $this->successArray($this->repository->fetchIdsInRange($state, 100, 102))['ids']);
    }

    /** The paths line up with the ids, so a Shift range stays draggable once off screen. */
    public function testRangeIdsCarryTheirPathsInTableOrder(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/Zebra.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/Alpha.mkv');
        $this->seedFile(102, 1, '/media/tv/The Show/Middle.mkv');

        $state = $this->state();
        $state->sort = 'filename';
        $state->dir = 'asc';
        $payload = $this->successArray($this->repository->fetchIdsInRange($state, 100, 101));

        self::assertSame([101, 102, 100], $payload['ids']);
        self::assertSame([
            '/media/tv/The Show/Alpha.mkv',
            '/media/tv/The Show/Middle.mkv',
            '/media/tv/The Show/Zebra.mkv',
        ], $payload['paths']);
    }

    /**
     * A listed row is read by its id alone, so a file that left the library or the filter since
     * is still read, in the order asked, and only a purged one is left out.
     */
    public function testListedRowsAreReadWhateverBecameOfThem(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/A.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/B.mkv');
        $this->seedFile(102, 1, '/media/tv/The Show/C.mkv');
        $state = $this->state();
        $state->sort = 'filename';
        $state->filterRules = [['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['mkv'], 'logic' => 'and']];
        self::assertSame(3, $this->successValue($this->repository->openRowList($state)));
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-11-23 00:00:00' WHERE id = 101");
        $this->db->exec("UPDATE media_files SET filename = 'a.avi', file_path = '/media/tv/The Show/a.avi' WHERE id = 100");
        $this->db->exec('DELETE FROM media_files WHERE id = 102');

        $ids = $this->successValue($this->repository->rowListIds(0, 10));
        $rows = $this->successValue($this->repository->fetchListedRows($state, array_reverse($ids), ['file.filename', 'calc_title.file_count', 'title.title']));
        $this->repository->closeRowList();

        self::assertSame([100, 101, 102], $ids);
        self::assertSame([[101, 'B.mkv'], [100, 'a.avi']], array_map(static fn(MediaTableRow $row): array => [$row->id, $row->filename], $rows));
        self::assertTrue($this->repository->rowListIds(0, 10)->isFailure(), 'the list is gone once it is closed');
    }

    /** A soft-deleted row sits in no range, and cannot be an endpoint of one. */
    public function testRangeIdsCoverLiveRowsAlone(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/A.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/B.mkv', '2026-09-01 00:00:00');
        $this->seedFile(102, 1, '/media/tv/The Show/C.mkv');

        $state = $this->state();
        $state->sort = 'filename';
        $state->dir = 'asc';

        self::assertSame([100, 102], $this->successArray($this->repository->fetchIdsInRange($state, 100, 102))['ids']);
        self::assertTrue($this->repository->fetchIdsInRange($state, 100, 101)->isInvalidArgumentFailure());
    }

    public function testASingleRowRangeIsThatRow(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/A.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/B.mkv');

        $payload = $this->successArray($this->repository->fetchIdsInRange($this->state(), 101, 101));

        self::assertSame([101], $payload['ids']);
        self::assertSame(['/media/tv/The Show/B.mkv'], $payload['paths']);
    }

    /** Past the cap the ids still come back, and the paths do not, so nothing carries part of it. */
    public function testRangeIdsWithholdThePathsPastTheCap(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $count = SettingsRegistry::SELECTION_PATHS_MAX + 1;
        self::assertTrue($this->db->exec(
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$count})
             SELECT 1000 + i, 10, '/media/tv/The Show/' || printf('%05d', i) || '.mkv', printf('%05d', i) || '.mkv', 'mkv', 1024, 1, '2026-08-31 00:00:00' FROM n",
        ));

        $atCap = $this->successArray($this->repository->fetchIdsInRange($this->state(), 1001, 999 + $count));
        $paths = array_values($this->nested($atCap, 'paths'));
        self::assertCount(SettingsRegistry::SELECTION_PATHS_MAX, $paths);
        self::assertSame('/media/tv/The Show/00001.mkv', $paths[0]);
        self::assertSame('/media/tv/The Show/10000.mkv', $paths[SettingsRegistry::SELECTION_PATHS_MAX - 1]);

        $payload = $this->successArray($this->repository->fetchIdsInRange($this->state(), 1001, 1000 + $count));

        self::assertCount($count, $this->nested($payload, 'ids'));
        self::assertNull($payload['paths']);
    }

    public function testRangeIdsRejectAnEndpointOutsideTheCurrentTable(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/Zebra.mkv');

        $result = $this->repository->fetchIdsInRange($this->state(), 100, 999);

        self::assertTrue($result->isInvalidArgumentFailure());
    }

    /** A folder view rejects a range even when both file ids exist. */
    public function testRangeIdsRejectTheFolderView(): void
    {
        $this->seedTitle(1, 'Show', '/Show');
        $this->seedFile(100, 1, '/Show/one.mkv');
        $this->seedFile(101, 1, '/Show/two.mkv');

        self::assertTrue($this->repository->fetchIdsInRange($this->state(view: 'folder'), 100, 101)->isInvalidArgumentFailure());
    }

    /** An empty table cannot supply either endpoint of a range. */
    public function testRangeIdsRejectAnEmptyTable(): void
    {
        self::assertTrue($this->repository->fetchIdsInRange($this->state(), 100, 101)->isInvalidArgumentFailure());
    }

    public function testRangeIdsSupportTheDurationSort(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/Zebra.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/Alpha.mkv');
        $this->seedGeneral(100, duration: 120.0);
        $this->seedGeneral(101, duration: 60.0);

        $state = $this->state();
        $state->sort = 'duration';
        $state->dir = 'asc';

        self::assertSame([101, 100], $this->successArray($this->repository->fetchIdsInRange($state, 101, 100))['ids']);
    }

    /**
     * A file that is both checked individually and covered by a checked folder is one file.
     * Counted twice, the confirm dialog offered to convert more files than exist.
     */
    public function testASelectionCountsAFileCoveredTwiceOnlyOnce(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/S01E02.mkv');

        $count = $this->repository->fetchSelectionCount($this->state(), [100], ['/media/tv/The Show']);

        self::assertTrue($count->isSuccess(), $count->getMessage());
        self::assertSame(2, $count->getValue());
    }

    public function testAnEmptySelectionIsZeroWithoutTouchingTheDatabase(): void
    {
        $count = $this->repository->fetchSelectionCount($this->state(), [], []);

        self::assertTrue($count->isSuccess());
        self::assertSame(0, $count->getValue());
        // A real count query would also answer zero here, so the short-circuit is only
        // visible in the message. Which is the point: the selection endpoint is polled
        // on every checkbox, and an empty one must not reach the database at all.
        self::assertStringContainsString('Empty selection', $count->getMessage());
    }

    /** The selection band's figures: each file once however it was selected, and their size. */
    public function testSelectionTotalsCountEachFileOnce(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/S01E02.mkv');
        $this->seedTitle(2, 'Another Show', '/media/tv/Another Show');
        $this->seedFile(200, 2, '/media/tv/Another Show/S01E01.mkv');
        $this->seedTitle(3, 'Zebra', '/media/tv/Zebra');
        $this->seedFile(300, 3, '/media/tv/Zebra/S01E01.mkv');
        $this->seedFile(301, 3, '/media/tv/Zebra/S01E02.mkv', '2026-09-01 00:00:00');

        $totals = $this->repository->fetchSelectionTotals($this->state(), [100, 200, 300, 301], ['/media/tv/The Show']);

        self::assertTrue($totals->isSuccess(), $totals->getMessage());
        $value = $totals->getValue();
        self::assertSame(4, $value->files);
        self::assertSame(4 * 1024, $value->bytes);
    }

    public function testAnEmptySelectionHasNoTotals(): void
    {
        $totals = $this->repository->fetchSelectionTotals($this->state(), [], []);

        self::assertTrue($totals->isSuccess());
        self::assertSame(0, $totals->getValue()->files);
        self::assertSame(0, $totals->getValue()->bytes);
    }

    /** The Files pane reads the first files of a selection in table order, live ones alone. */
    public function testASelectionPageIsTheFirstLiveFilesByPath(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(102, 1, '/media/tv/The Show/S01E03.mkv');
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/S01E02.mkv', '2026-09-01 00:00:00');
        $this->seedFile(103, 1, '/media/tv/The Show/S01E04.mkv');

        $page = $this->repository->fetchSelectionPage($this->state(), [103], ['/media/tv/The Show'], 2);

        self::assertTrue($page->isSuccess(), $page->getMessage());
        self::assertSame([100, 102], $page->getValue());
    }

    public function testASingleRowFetchRefusesANonPositiveId(): void
    {
        $result = $this->repository->fetchRowByMediaFileId(0);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('media_file_id must be > 0', $result->getMessage());
    }

    public function testASingleRowFetchReportsAMissingFile(): void
    {
        $result = $this->repository->fetchRowByMediaFileId(4242);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('4242', $result->getMessage());
    }

    public function testASingleRowFetchHydratesTheSameShapeThePageDoes(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');

        $row = $this->repository->fetchRowByMediaFileId(100);

        self::assertTrue($row->isSuccess(), $row->getMessage());
        self::assertSame(100, $row->getValue()->id);
        self::assertSame('/media/tv/The Show/S01E01.mkv', $row->getValue()->filePath);
    }

    public function testTaskResultSingleRowFetchTracksCollectionMembershipTransitions(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($this->db->exec(
            'CREATE TABLE runtime.job_files ('
            . 'job_id INTEGER NOT NULL, media_file_id INTEGER NOT NULL, matched INTEGER NULL,'
            . 'data_group_id INTEGER NULL, data_json TEXT NULL)',
        ));
        self::assertTrue($this->db->exec(
            'INSERT INTO runtime.job_files (job_id, media_file_id, matched) VALUES (77, 100, 1)',
        ));

        self::assertTrue($this->repository->fetchRowByMediaFileId(100, [], 77)->isSuccess());

        self::assertTrue($this->db->exec(
            'UPDATE runtime.job_files SET matched = 0, data_group_id = NULL, data_json = NULL',
        ));
        self::assertTrue($this->repository->fetchRowByMediaFileId(100, [], 77)->isFailure());

        self::assertTrue($this->db->exec(
            "UPDATE runtime.job_files SET matched = NULL, data_json = '{}'",
        ));
        self::assertTrue($this->repository->fetchRowByMediaFileId(100, [], 77)->isSuccess());

        self::assertTrue($this->db->exec('DELETE FROM runtime.job_files'));
        self::assertTrue($this->repository->fetchRowByMediaFileId(100, [], 77)->isFailure());
    }

    /** An id that no longer names a live file is absent, which the clipboard reports as left out. */
    public function testALookupByIdAnswersLiveFilesAlone(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/S01E02.mkv', '2026-09-01 00:00:00');
        $this->seedFile(102, 1, '/media/tv/The Show/S01E03.mkv');

        $paths = $this->repository->fetchLivePathsByIds([102, 100, 101, 4242, 0]);

        self::assertTrue($paths->isSuccess(), $paths->getMessage());
        $value = $paths->getValue();
        ksort($value);
        self::assertSame([100 => '/media/tv/The Show/S01E01.mkv', 102 => '/media/tv/The Show/S01E03.mkv'], $value);
    }

    public function testALookupOfNoIdsIsEmpty(): void
    {
        $paths = $this->repository->fetchLivePathsByIds([]);

        self::assertTrue($paths->isSuccess());
        self::assertSame([], $paths->getValue());
    }

    /** A copy of select all covers the rows select all checked, under the same scope. */
    public function testMatchingPathsFollowTheTableScopeAndSkipDeletedRows(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/S01E02.mkv', '2026-09-01 00:00:00');
        $this->seedFile(102, 1, '/media/tv/The Show/S01E03.mkv');
        $this->seedTitle(2, 'The Film', '/media/movies/The Film');
        $this->seedFile(200, 2, '/media/movies/The Film/film.mkv');

        $state = $this->state();
        $state->path = '/media/tv';
        $payload = $this->successArray($this->repository->fetchMatchingPaths($state, 10));
        $ids = array_map(Cast::toInt(...), $this->nested($this->successArray($this->repository->fetchAllIds($state)), 'ids'));
        sort($ids);

        $paths = $this->nested($payload, 'paths');
        ksort($paths);
        self::assertSame([100 => '/media/tv/The Show/S01E01.mkv', 102 => '/media/tv/The Show/S01E03.mkv'], $paths);
        self::assertSame($ids, array_keys($paths), 'select all checked a different set of rows');
        self::assertFalse($payload['over_limit']);
    }

    /** More matches than the limit is reported, never answered with the first `limit` rows. */
    public function testMatchingPathsReportMoreMatchesThanTheLimit(): void
    {
        $this->seedTitle(1, 'The Show', '/media/tv/The Show');
        $this->seedFile(100, 1, '/media/tv/The Show/S01E01.mkv');
        $this->seedFile(101, 1, '/media/tv/The Show/S01E02.mkv');

        $payload = $this->successArray($this->repository->fetchMatchingPaths($this->state(), 1));

        self::assertTrue($payload['over_limit']);
        self::assertSame([], $payload['paths']);
        self::assertFalse($this->successArray($this->repository->fetchMatchingPaths($this->state(), 2))['over_limit']);
    }

    public function testFlatSortPagesMatchTheOriginalOrderAcrossEmptyAndNegativeValues(): void
    {
        $this->seedTitle(1, 'Zulu', '/Zulu', ['release_year' => -1]);
        $this->seedTitle(2, 'Alpha', '/Alpha', ['release_year' => 0]);
        $this->seedTitle(3, 'Beta', '/Beta', ['release_year' => 2020]);
        $this->seedFile(11, 1, '/Zulu/one.mkv');
        $this->seedFile(12, 1, '/Zulu/two.mkv');
        $this->seedFile(21, 2, '/Alpha/one.mkv');
        $this->seedFile(31, 3, '/Beta/one.mkv');
        $this->insert('media_titles', [
            'id' => 4, 'title' => null, 'title_path' => '/Untitled',
            'created_at' => '2026-08-31 00:00:00', 'updated_at' => '2026-08-31 00:00:00',
        ]);
        $this->insert('media_items', [
            'id' => 40, 'media_title_id' => 4,
            'created_at' => '2026-08-31 00:00:00', 'updated_at' => '2026-08-31 00:00:00',
        ]);
        $this->seedFile(42, 4, '/Untitled/one.mkv');
        foreach ([1 => '1960-01-01', 2 => '1970-01-01', 3 => '2020-01-01'] as $titleId => $releaseDate) {
            $this->insert('media_volumes', [
                'id' => $titleId, 'media_title_id' => $titleId, 'number' => 1,
                'created_at' => '2026-08-31 00:00:00', 'updated_at' => '2026-08-31 00:00:00',
            ]);
            $this->insert('media_entries', [
                'id' => $titleId, 'media_volume_id' => $titleId, 'media_title_id' => $titleId,
                'number' => 1, 'release_date' => $releaseDate,
                'created_at' => '2026-08-31 00:00:00', 'updated_at' => '2026-08-31 00:00:00',
            ]);
            $this->insert('media_entry_items', [
                'media_entry_id' => $titleId, 'media_item_id' => $titleId * 10,
                'media_title_id' => $titleId, 'position' => 1,
                'created_at' => '2026-08-31 00:00:00',
            ]);
        }
        $this->insert('media_files', [
            'id' => 41, 'media_item_id' => null, 'file_path' => '/loose.mkv',
            'filename' => 'loose.mkv', 'file_extension' => 'mkv',
            'file_size' => 1024, 'file_mtime' => 1, 'created_at' => '2026-08-31 00:00:00',
        ]);
        $this->seedFile(51, 3, '/Beta/deleted.mkv', '2026-09-01 00:00:00');

        $builder = new MediaTableQueryBuilder();
        foreach (['title', 'title.release_year', 'entry.release_date', 'calc_title.total_file_size'] as $sort) {
            foreach (['asc', 'desc'] as $direction) {
                $state = $this->state();
                $state->sort = $sort;
                $state->dir = $direction;
                $state->perPage = 2;
                $state->knownTotalRows = 6;

                $ordered = $builder->buildOrderedIdsQuery($state);
                $result = $this->db->query($ordered->sql);
                self::assertNotFalse($result);
                $expected = [];
                while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
                    $expected[] = RowCast::int($row['id'] ?? null);
                }
                $result->finalize();

                $actual = [];
                for ($page = 1; $page <= 3; $page++) {
                    $state->page = $page;
                    $payload = $this->successArray($this->repository->fetchRows($state));
                    $rows = $payload['rows'] ?? null;
                    self::assertIsArray($rows);
                    foreach ($rows as $row) {
                        self::assertInstanceOf(MediaTableRow::class, $row);
                        $actual[] = $row->id;
                    }
                }
                self::assertSame($expected, $actual, $sort . ' ' . $direction);
                self::assertNull($state->sortedPageIds);
                self::assertSame(0, (int) $this->db->querySingle(
                    "SELECT COUNT(*) FROM sqlite_temp_master WHERE name = 'tbr_flat_sort_keys'",
                ));
            }
        }
    }

    /**
     * A work folder's files are hidden from the unscoped table and are the whole table when
     * its id is asked for. A file outside every library stays visible. The pages are one row
     * each, in an order that puts the hidden file first.
     */
    public function testTheDefaultTableHidesAWorkFoldersFiles(): void
    {
        $this->rollupMaterializer->method('materializeForRequest')->willReturn(false);
        $this->seedWorkFolderFixture();

        foreach (['file.file_path' => 'asc', 'title' => 'desc'] as $sort => $direction) {
            $state = $this->state();
            $state->sort = $sort;
            $state->dir = $direction;
            $state->perPage = 1;
            $state->hiddenLibraryIds = [7];

            self::assertSame([101, 100], $this->pagedIds($state, 2), $sort);
            self::assertSame(2, $this->successArray($this->repository->fetchRows($state))['total_rows'] ?? null, $sort);
            self::assertSame([100, 101], $this->allIds($state), $sort);

            $state->hiddenLibraryIds = [];
            $state->workFolderId = 7;

            self::assertSame([200], $this->pagedIds($state, 1), $sort);
            self::assertSame([200], $this->allIds($state), $sort);
        }
    }

    /**
     * Satellite sorts preserve ties, missing values, and primary entries across page boundaries.
     * @param list<int> $expected
     */
    #[DataProvider('satellitePageProvider')]
    public function testSatelliteSortPagesReturnTheCompleteOrderedSet(string $sort, string $direction, array $expected): void
    {
        $this->seedSatellitePageFixture();
        $state = $this->state();
        $state->sort = $sort;
        $state->dir = $direction;
        $state->perPage = 2;

        $actual = [];
        for ($page = 1; $page <= 5; $page++) {
            $state->page = $page;
            $payload = $this->successArray($this->repository->fetchRows($state));
            self::assertSame(6, $payload['total_rows']);
            $rows = $payload['rows'];
            self::assertIsArray($rows);
            $ids = [];
            foreach ($rows as $row) {
                self::assertInstanceOf(MediaTableRow::class, $row);
                $ids[] = $row->id;
            }
            self::assertSame(array_slice($expected, ($page - 1) * 2, 2), $ids);
            $actual = array_merge($actual, $ids);
            self::assertNull($state->sortedPageIds);
        }
        self::assertSame($expected, $actual);
    }

    /** @return iterable<string, array{string, string, list<int>}> */
    public static function satellitePageProvider(): iterable
    {
        // A file with no value sorts after every value in both directions, and files that tie,
        // the empty ones among them, stand by id against the direction.
        foreach (['volume.number', 'general.overall_bit_rate'] as $sort) {
            yield $sort . ' asc' => [$sort, 'asc', [12, 11, 21, 31, 61, 41]];
            yield $sort . ' desc' => [$sort, 'desc', [31, 21, 11, 12, 41, 61]];
        }
        // Title Four's primary entry is numbered 0, a value, though its season has no number.
        yield 'entry.number asc' => ['entry.number', 'asc', [12, 11, 41, 21, 31, 61]];
        yield 'entry.number desc' => ['entry.number', 'desc', [31, 21, 41, 11, 12, 61]];
        foreach (['general.format', 'plex_title.title', 'mediamanager_title.title'] as $sort) {
            yield $sort . ' asc' => [$sort, 'asc', [21, 12, 11, 61, 41, 31]];
            yield $sort . ' desc' => [$sort, 'desc', [11, 12, 21, 31, 41, 61]];
        }
    }

    /** Seeds primary and secondary entries with different keys, plus absent and deleted files. */
    private function seedSatellitePageFixture(): void
    {
        $timestamps = ['created_at' => '2026-10-08 00:00:00', 'updated_at' => '2026-10-08 00:00:00'];
        foreach ([1 => 'One', 2 => 'Two', 3 => 'Three', 4 => 'Four'] as $id => $title) {
            $this->seedTitle($id, $title, '/title' . $id);
            $this->insert('media_volumes', $timestamps + ['id' => $id, 'media_title_id' => $id, 'number' => [1 => -2, 2 => 0, 3 => 10, 4 => null][$id]]);
            $this->insert('media_entries', $timestamps + [
                'id' => $id, 'media_title_id' => $id, 'media_volume_id' => $id,
                'number' => [1 => -2, 2 => 0, 3 => 10, 4 => 0][$id],
            ]);
            $this->insert('media_entry_items', ['created_at' => $timestamps['created_at']] + [
                'media_title_id' => $id, 'media_item_id' => $id * 10, 'media_entry_id' => $id, 'position' => 1,
            ]);
            $this->seedFile($id * 10 + 1, $id, '/title' . $id . '/one.mkv');
        }
        $this->seedFile(12, 1, '/title1/two.mkv');
        $this->insert('media_volumes', $timestamps + ['id' => 99, 'media_title_id' => 1, 'number' => 100]);
        $this->insert('media_entries', $timestamps + ['id' => 99, 'media_title_id' => 1, 'media_volume_id' => 99, 'number' => 100]);
        $this->insert('media_entry_items', ['created_at' => $timestamps['created_at']] + ['media_title_id' => 1, 'media_item_id' => 10, 'media_entry_id' => 99, 'position' => 2]);
        $this->insert('media_files', ['created_at' => $timestamps['created_at']] + [
            'id' => 61, 'file_path' => '/loose.mkv', 'filename' => 'loose.mkv',
            'file_extension' => 'mkv', 'file_size' => 1024, 'file_mtime' => 1,
        ]);
        $this->seedFile(91, 1, '/title1/deleted.mkv', '2026-10-08 00:00:00');
        $this->seedFile(92, 4, '/title4/deleted.mkv', '2026-10-08 00:00:00');
        foreach ([11 => ['Beta', -2], 12 => ['BETA', -2], 21 => ['alpha', 0], 31 => ['', 10], 91 => ['AAA', -100]] as $id => [$format, $bitrate]) {
            $this->insert('mediainfo_general_tracks', ['media_file_id' => $id, 'source_mtime' => 1, 'source_size' => 1024, 'format' => $format, 'overall_bit_rate' => $bitrate]);
        }
        foreach ([1 => 'plex', 2 => 'sonarr', 3 => 'plex', 4 => 'sonarr'] as $id => $service) {
            $this->insert('connections', ['id' => $id, 'config_key' => $service . $id, 'name' => $service . $id, 'type' => $service]);
        }
        foreach ([1 => 'Beta', 2 => 'alpha', 3 => ''] as $id => $title) {
            $this->insert('mediaserver_titles', [
                'media_title_id' => $id, 'connection_id' => 1, 'service' => 'plex',
                'remote_id' => (string) $id, 'title' => $title,
                'created_at' => '2026-10-08 00:00:00', 'updated_at' => '2026-10-08 00:00:00',
            ]);
            $this->insert('mediamanager_titles', $timestamps + [
                'media_title_id' => $id, 'connection_id' => 2, 'service' => 'sonarr', 'title' => $title,
            ]);
            $this->insert('mediaserver_titles', [
                'media_title_id' => $id, 'connection_id' => 3, 'service' => 'plex',
                'remote_id' => (string) $id, 'title' => 'Competing',
                'created_at' => '2026-10-08 00:00:00', 'updated_at' => '2026-10-08 00:00:00',
            ]);
            $this->insert('mediamanager_titles', $timestamps + [
                'media_title_id' => $id, 'connection_id' => 4, 'service' => 'sonarr', 'title' => 'Competing',
            ]);
        }
    }

    /**
     * A file under the TV library, a file outside every library and a file in work folder 7,
     * each on a title of its own so a title sort pages them through the flat sort plan.
     */
    private function seedWorkFolderFixture(): void
    {
        $this->insert('libraries', ['id' => 1, 'name' => 'TV', 'kind' => 'library']);
        $this->insert('libraries', ['id' => 7, 'name' => 'Downloads', 'kind' => 'work_folder']);
        $this->seedTitle(1, 'Alpha', '/media/tv/Alpha');
        $this->seedTitle(2, 'Beta', '/elsewhere/Beta');
        $this->seedTitle(3, 'Gamma', '/downloads/Gamma');
        $this->seedFile(100, 1, '/media/tv/Alpha/S01E01.mkv');
        $this->seedFile(101, 2, '/elsewhere/Beta/Beta.mkv');
        $this->seedFile(200, 3, '/downloads/Gamma/Gamma.srt');
        self::assertTrue($this->db->exec('UPDATE media_files SET library_id = 1 WHERE id = 100'));
        self::assertTrue($this->db->exec('UPDATE media_files SET library_id = 7 WHERE id = 200'));
    }

    /**
     * The ids on the first `$pages` pages, in the order the table shows them.
     *
     * @return list<int>
     */
    private function pagedIds(MediaQueryState $state, int $pages): array
    {
        $ids = [];
        for ($page = 1; $page <= $pages; $page++) {
            $state->page = $page;
            $rows = $this->successArray($this->repository->fetchRows($state))['rows'] ?? null;
            self::assertIsArray($rows);
            foreach ($rows as $row) {
                self::assertInstanceOf(MediaTableRow::class, $row);
                $ids[] = $row->id;
            }
        }
        $state->page = 1;

        return $ids;
    }

    /** @return list<int> */
    private function allIds(MediaQueryState $state): array
    {
        $ids = array_map(Cast::toInt(...), $this->nested($this->successArray($this->repository->fetchAllIds($state)), 'ids'));
        sort($ids);

        return $ids;
    }

    /**
     * A query builder whose `buildCountQuery()` is the only overridden method, so the data
     * query it builds is the real one and still runs against the real schema.
     *
     * @return MockObject&MediaTableQueryBuilder
     */
    private function countingBuilder(): MediaTableQueryBuilder
    {
        return $this->getMockBuilder(MediaTableQueryBuilder::class)
            ->onlyMethods(['buildCountQuery'])
            ->getMock();
    }

    /** The repository under test, rebuilt around one query builder. */
    private function repositoryUsing(MediaTableQueryBuilder $builder): MediaTableRepository
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');

        return new MediaTableRepository(
            new \App\Core\Utils\SystemMonotonicClock(),
            $mainDatabase,
            self::createStub(LoggerInterface::class),
            $builder,
            new SqliteRunnerFactory(),
            RowHydratorFactory::withoutDiskCheck(),
            $this->folderPaginator,
            $this->rollupMaterializer,
            self::createStub(FilterSetMaterializer::class),
            self::createStub(AdditionalFilesMaterializer::class),
            new MissingCountCache(),
            self::createStub(ResultHandler::class),
            new \App\Web\Query\TransientCountMemo(new \App\Core\Database\Changes\ConnectionChangeProbe($mainDatabase, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), new ResultHandler(self::createStub(LoggerInterface::class)))),
            self::createStub(\App\Web\Repositories\SearchFileEstimate::class),
        );
    }

    private function state(string $view = 'flat', string $mode = 'paged'): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'id';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 100;
        $state->view = $view;
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = $mode;

        return $state;
    }
}
