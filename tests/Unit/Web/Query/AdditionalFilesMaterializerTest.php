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
use App\Core\Utils\RowCast;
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
use App\Web\Repositories\FolderInterleavedPaginator;
use App\Web\Repositories\MediaTableRepository;
use App\Web\Repositories\TreeRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\MissingCountCache;
use Tests\Support\Web\RowHydratorFactory;
use Tests\Support\Web\SeedsMediaTableRows;

/**
 * Additional files against a seeded database: the rows each mode shows, and the agreement of
 * the count, the page, the folder structure, select all, the copied paths, the selection and
 * the marks.
 *
 * The library holds one title across two season folders, a Specials folder and an Extras
 * subfolder, a second title, and a folder of untitled files beside a titled one. The filter
 * matches one episode of Season 01 and one untitled file, which is where Whole folder, Whole
 * title and the untitled fallback disagree.
 */
final class AdditionalFilesMaterializerTest extends TestCase
{
    use SeedsMediaTableRows;

    /** Every file the filter matches. */
    private const array MATCHES = [101, 301];

    /** The rows each mode shows, in the table's file path order. */
    private const array SHOWN = [
        'matches' => [301, 101],
        'folder'  => [301, 302, 303, 101, 102],
        'title'   => [301, 302, 303, 106, 101, 102, 103, 104, 105],
    ];

    private SqliteConnection $db;
    private MediaTableRepository $repository;
    private AdditionalFilesMaterializer $materializer;
    private TreeRepository $tree;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($this->db);
        $database->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($database, new SchemaDdlOperations($database, $logger)))->create();

        $clock = new SystemMonotonicClock();
        $builder = new MediaTableQueryBuilder();
        $factory = new SqliteRunnerFactory();
        $cache = new MissingCountCache();
        $handler = self::createStub(ResultHandler::class);
        $hydrator = RowHydratorFactory::withoutDiskCheck();
        $this->materializer = new AdditionalFilesMaterializer($clock, $database, $factory, $logger, $handler, $builder, new ConnectionChangeProbe($database, $factory, $logger, $handler), \Tests\Support\Web\SharedQuerySetsFixture::store($database, $logger));
        $folderGroups = new FolderGroupQueryBuilder();
        $this->repository = new MediaTableRepository(
            $clock,
            $database,
            $logger,
            $builder,
            $factory,
            $hydrator,
            new FolderInterleavedPaginator($clock, $database, $logger, $builder, $folderGroups, $factory, $cache, $handler, $hydrator, new \App\Web\Query\TransientCountMemo(new \App\Core\Database\Changes\ConnectionChangeProbe($database, new SqliteRunnerFactory(), $logger, new ResultHandler($logger))), self::createStub(FolderSetMaterializer::class), self::createStub(\App\Web\Query\FolderStructureKeeper::class), new \App\Web\Query\FolderCountLock(sys_get_temp_dir()), self::createStub(\App\Web\Query\KeptFolderViews::class)),
            self::createStub(CalculatedRollupMaterializer::class),
            self::createStub(FilterSetMaterializer::class),
            $this->materializer,
            $cache,
            $handler,
            new \App\Web\Query\TransientCountMemo(new \App\Core\Database\Changes\ConnectionChangeProbe($database, new SqliteRunnerFactory(), $logger, new ResultHandler($logger))),
            self::createStub(\App\Web\Repositories\SearchFileEstimate::class),
        );
        $this->tree = new TreeRepository($clock, $database, $factory, $folderGroups, $logger);

        $this->seedTitle(1, 'Show', '/lib/Show');
        $this->seedFile(101, 1, '/lib/Show/Season 01/S01E01 MATCH.mkv');
        $this->seedFile(102, 1, '/lib/Show/Season 01/S01E02.mkv');
        $this->seedFile(103, 1, '/lib/Show/Season 02/S02E01.mkv');
        $this->seedFile(104, 1, '/lib/Show/Season 02/S02E02.mkv');
        $this->seedFile(105, 1, '/lib/Show/Specials/S00E01.mkv');
        $this->seedFile(106, 1, '/lib/Show/Season 01/Extras/Behind the scenes.mkv');
        $this->seedFile(107, 1, '/lib/Show/Season 02/S02E03 MATCH.mkv', '2026-09-01 00:00:00');
        $this->seedTitle(2, 'Other', '/lib/Other');
        $this->seedFile(201, 2, '/lib/Other/Other.mkv');
        $this->seedTitle(3, 'Titled', '/lib/Loose');
        $this->seedFile(303, 3, '/lib/Loose/Titled.mkv');
        $this->seedUntitledFile(301, '/lib/Loose/Loose MATCH.mkv');
        $this->seedUntitledFile(302, '/lib/Loose/Loose other.mkv');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{string}> */
    public static function modes(): iterable
    {
        foreach (array_keys(self::SHOWN) as $mode) {
            yield $mode => [$mode];
        }
    }

    #[DataProvider('modes')]
    public function testTheFlatPageShowsTheModesRowsAndCountsThem(string $mode): void
    {
        $payload = $this->fetch($this->state($mode));

        self::assertSame(self::SHOWN[$mode], $this->rowIds($payload['rows']));
        self::assertSame(count(self::SHOWN[$mode]), $payload['total_rows']);
    }

    #[DataProvider('modes')]
    public function testEachRowCarriesItsMatchMark(string $mode): void
    {
        $marks = [];
        foreach ($this->fetch($this->state($mode))['rows'] as $row) {
            $marks[$row->id] = $row->filterMatch;
        }

        $expected = [];
        foreach (self::SHOWN[$mode] as $id) {
            $expected[$id] = in_array($id, self::MATCHES, true);
        }
        self::assertSame($expected, $marks);
    }

    public function testAContextModeReportsTheMatchTotalAndMatchingFilesDoesNot(): void
    {
        self::assertSame(2, $this->fetch($this->state('title'))['total_matches']);
        self::assertSame(2, $this->fetch($this->state('folder'))['total_matches']);
        self::assertNull($this->fetch($this->state('matches'))['total_matches']);
    }

    public function testASmallPageStillCountsTheWholeMembership(): void
    {
        $state = $this->state('title');
        $state->perPage = 2;
        $state->page = 2;

        $payload = $this->fetch($state);

        self::assertSame([303, 106], $this->rowIds($payload['rows']));
        self::assertSame(9, $payload['total_rows']);
    }

    /** @return iterable<string, array{string, list<array{string, int, int}>}> */
    public static function folderPlans(): iterable
    {
        yield 'folder' => ['folder', [
            ['/lib/Loose', 3, 1],
            ['/lib/Show/Season 01', 2, 1],
        ]];
        yield 'title' => ['title', [
            ['/lib/Loose', 3, 1],
            ['/lib/Show/Season 01', 2, 1],
            ['/lib/Show/Season 01/Extras', 1, 0],
            ['/lib/Show/Season 02', 2, 0],
            ['/lib/Show/Specials', 1, 0],
        ]];
    }

    /** @param list<array{string, int, int}> $expected */
    #[DataProvider('folderPlans')]
    public function testTheFolderViewListsTheMembershipsFoldersWithTheirMatchCounts(string $mode, array $expected): void
    {
        $state = $this->state($mode);
        $state->view = 'folder';
        $state->mode = 'virtual';

        $payload = $this->fetch($state);

        $folders = [];
        foreach ($payload['folder_plan'] ?? [] as $entry) {
            if ($entry['kind'] === 'folder') {
                $folders[] = [$entry['group_label'] ?? '', $entry['file_count'] ?? 0, $entry['match_count'] ?? -1];
            }
        }
        self::assertSame($expected, $folders);
        self::assertSame(count(self::SHOWN[$mode]), $payload['total_files']);
        self::assertEqualsCanonicalizing(self::SHOWN[$mode], $this->rowIds($payload['rows']));
    }

    /** Two folders whose names differ only in capital letters each have their own matches and files. */
    public function testFoldersThatDifferOnlyInCapitalLettersKeepTheirOwnMatchCounts(): void
    {
        $this->seedFile(110, 1, '/lib/show/season 01/S01E03 MATCH.mkv');
        $this->seedFile(111, 1, '/lib/show/season 01/S01E04 MATCH.mkv');
        $this->seedFile(112, 1, '/lib/show/season 01/S01E05.mkv');
        $this->seedFile(113, 1, '/lib/LOOSE/S01E06.mkv');
        $state = $this->state('folder');
        $state->view = 'folder';
        $state->mode = 'virtual';

        $payload = $this->fetch($state);

        $folders = [];
        foreach ($payload['folder_plan'] ?? [] as $entry) {
            if ($entry['kind'] === 'folder') {
                $folders[$entry['group_label'] ?? ''] = [$entry['file_count'] ?? 0, $entry['match_count'] ?? -1];
            }
        }
        self::assertSame([
            '/lib/Loose' => [3, 1],
            '/lib/Show/Season 01' => [2, 1],
            '/lib/show/season 01' => [3, 2],
        ], $folders);
        self::assertEqualsCanonicalizing([101, 102, 110, 111, 112, 301, 302, 303], $this->rowIds($payload['rows']));
    }

    #[DataProvider('modes')]
    public function testSelectAllTheCopiedPathsAndTheSelectionAgreeWithThePage(string $mode): void
    {
        $state = $this->state($mode);
        $shown = self::SHOWN[$mode];

        $allIds = $this->successArray($this->repository->fetchAllIds($state))['ids'] ?? null;
        self::assertIsArray($allIds);
        self::assertEqualsCanonicalizing($shown, array_map(RowCast::int(...), $allIds));

        $paths = $this->successArray($this->repository->fetchMatchingPaths($state, 100));
        self::assertIsArray($paths['paths']);
        self::assertEqualsCanonicalizing($shown, array_keys($paths['paths']));

        self::assertSame(count($shown), $this->successValue($this->repository->fetchSelectionCount($state, [], ['/lib'])));
        self::assertEqualsCanonicalizing($shown, $this->successValue($this->repository->fetchSelectionIds($state, [], ['/lib'])));
        self::assertEqualsCanonicalizing(
            array_values(array_intersect($shown, [102, 201, 302])),
            $this->successValue($this->repository->fetchSelectionIds($state, [102, 201, 302], [])),
        );
    }

    /** A list holds the files shown around the matches too, in the table's order. */
    #[DataProvider('modes')]
    public function testAListHoldsWhatThePageShows(string $mode): void
    {
        foreach (['flat', 'folder'] as $view) {
            foreach (['filename', 'duration', 'file.file_size', 'title'] as $sort) {
                foreach (['asc', 'desc'] as $dir) {
                    $state = $this->state($mode);
                    [$state->view, $state->sort, $state->dir] = [$view, $sort, $dir];
                    $listed = $this->listedIds($state);
                    self::assertSame($this->rowIds($this->fetch($state)['rows']), $listed, $view . ' ' . $sort . ' ' . $dir);
                    self::assertEqualsCanonicalizing(self::SHOWN[$mode], $listed);
                }
            }
        }
    }

    public function testAShiftRangeWalksTheMembershipInTableOrder(): void
    {
        $range = $this->successArray($this->repository->fetchIdsInRange($this->state('title'), 102, 105));

        self::assertSame([102, 103, 104, 105], $range['ids']);
    }

    public function testTheSearchBoxFindsTheMatchesToo(): void
    {
        $state = $this->state('folder');
        $state->filterRules = [];
        $state->q = 'MATCH';

        self::assertSame(self::SHOWN['folder'], $this->rowIds($this->fetch($state)['rows']));
    }

    public function testAContextWithNothingNarrowingTheTableShowsEveryFileUnmarked(): void
    {
        $state = $this->state('title');
        $state->filterRules = [];

        $payload = $this->fetch($state);

        self::assertSame(10, $payload['total_rows']);
        foreach ($payload['rows'] as $row) {
            self::assertNull($row->filterMatch);
        }
    }

    public function testAPathScopeBoundsTheMatchesAsWellAsTheRows(): void
    {
        $state = $this->state('title');
        $state->path = '/lib/Show/Season 02/';

        self::assertSame([], $this->rowIds($this->fetch($state)['rows']));

        $state->path = '/lib/Show/';
        self::assertSame([106, 101, 102, 103, 104, 105], $this->rowIds($this->fetch($state)['rows']));
    }

    public function testATreeExpansionInWholeTitleCountsAMatchInASiblingFolder(): void
    {
        $state = $this->state('title');
        $state->path = '/lib/Show/Season 02';
        $state->directChildrenOnly = true;
        $state->pathIsTreeExpansion = true;

        self::assertSame([103, 104], $this->rowIds($this->fetch($state)['rows']));

        $state->additionalFiles = AdditionalFiles::WholeFolder;
        self::assertSame([], $this->rowIds($this->fetch($state)['rows']));
    }

    /** @return iterable<string, array{AdditionalFiles, list<string>}> */
    public static function treeFolders(): iterable
    {
        yield 'matching files' => [AdditionalFiles::MatchingFiles, ['Season 01']];
        yield 'whole folder' => [AdditionalFiles::WholeFolder, ['Season 01']];
        yield 'whole title' => [AdditionalFiles::WholeTitle, ['Season 01', 'Season 02', 'Specials']];
    }

    /** @param list<string> $expected */
    #[DataProvider('treeFolders')]
    public function testTheTreeListsTheSubfoldersHoldingAShownFile(AdditionalFiles $context, array $expected): void
    {
        $folders = $this->successValue($this->tree->fetchSubfolders('/lib/Show', null, 2, [$this->rule()], false, $context));
        self::assertIsArray($folders);

        self::assertSame($expected, array_map(static fn(array $folder): string => RowCast::string($folder['item_name'] ?? ''), $folders));
    }

    public function testTheInlineMembershipReturnsTheRowsTheTablesReturn(): void
    {
        foreach (['folder', 'title'] as $mode) {
            $inline = AdditionalFilesMaterializer::inlineState($this->state($mode));
            self::assertNull($inline->filterMembership?->groupsTable);
            self::assertSame(self::SHOWN[$mode], $this->rowIds($this->fetch($inline)['rows']), $mode);
        }
    }

    public function testASingleRowRefreshMarksItsMatchInEveryMode(): void
    {
        foreach (array_keys(self::SHOWN) as $mode) {
            self::assertTrue($this->repository->fetchFilterMatch($this->state($mode), 101), $mode);
            self::assertFalse($this->repository->fetchFilterMatch($this->state($mode), 102), $mode);
        }

        $unfiltered = $this->state('title');
        $unfiltered->filterRules = [];
        self::assertNull($this->repository->fetchFilterMatch($unfiltered, 101));
    }

    /**
     * A filter on a season or title field sends no mark, because one file's check compiles that
     * field over the whole library, and the browser keeps the row's mark. A file field still
     * marks the row.
     */
    public function testASingleRowRefreshSendsNoMarkForASeasonOrTitleField(): void
    {
        foreach (['calc_title' => 'file_count', 'calc_volume' => 'avg_duration'] as $source => $field) {
            $grouped = $this->state('title');
            $grouped->filterRules[] = ['source' => $source, 'field' => $field, 'operator' => 'gt', 'values' => ['0'], 'enabled' => true];
            self::assertNull($this->repository->fetchFilterMatch($grouped, 101), $source);
        }

        $comparedToTitle = $this->state('');
        $comparedToTitle->filterRules[] = [
            'source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => [], 'enabled' => true,
            'compare_to' => ['source' => 'calc_title', 'field' => 'avg_file_size'],
        ];
        self::assertNull($this->repository->fetchFilterMatch($comparedToTitle, 101));

        $fileField = $this->state('title');
        $fileField->filterRules[] = ['source' => 'calc_audio', 'field' => 'language_count', 'operator' => 'is_null', 'values' => [], 'enabled' => true];
        self::assertTrue($this->repository->fetchFilterMatch($fileField, 101));
        self::assertFalse($this->repository->fetchFilterMatch($fileField, 102));
    }

    /**
     * The rows each mode shows on a results view, with no filter and with the filter on top.
     * The run matched 101, recorded 103 as context, checked 102 and skipped 104.
     *
     * @return iterable<string, array{string, bool, list<int>, list<int>}>
     */
    public static function resultsViews(): iterable
    {
        yield 'matches' => ['matches', false, [101, 103], [101, 103]];
        yield 'folder' => ['folder', false, [101, 102, 103, 104], [101, 103]];
        yield 'title' => ['title', false, [106, 101, 102, 103, 104, 105], [101, 103]];
        yield 'matches under a filter' => ['matches', true, [101], [101]];
        yield 'folder under a filter' => ['folder', true, [101, 102], [101]];
        yield 'title under a filter' => ['title', true, [106, 101, 102, 103, 104, 105], [101]];
    }

    /**
     * @param list<int> $shown
     * @param list<int> $matches
     */
    #[DataProvider('resultsViews')]
    public function testAResultsViewWidensAroundTheRunsResults(string $mode, bool $filtered, array $shown, array $matches): void
    {
        $state = $this->resultsState($mode, $filtered);

        $payload = $this->fetch($state);

        self::assertSame($shown, $this->rowIds($payload['rows']));
        self::assertSame(count($shown), $payload['total_rows']);
        $marks = [];
        foreach ($payload['rows'] as $row) {
            $marks[$row->id] = $row->filterMatch;
        }
        $expected = [];
        foreach ($shown as $id) {
            $expected[$id] = in_array($id, $matches, true);
        }
        self::assertSame($expected, $marks);
        self::assertSame($mode === 'matches' ? null : count($matches), $payload['total_matches']);
        self::assertSame(9, $state->taskResultJobId, 'The caller keeps the job, which the Result cells read.');

        $allIds = $this->successArray($this->repository->fetchAllIds($state))['ids'] ?? null;
        self::assertIsArray($allIds);
        self::assertEqualsCanonicalizing($shown, array_map(RowCast::int(...), $allIds));
    }

    public function testAResultsViewsFolderHeadersCountTheRunsResults(): void
    {
        $state = $this->resultsState('folder', false);
        $state->view = 'folder';

        $payload = $this->fetch($state);

        $folders = [];
        foreach ($payload['folder_plan'] ?? [] as $entry) {
            if ($entry['kind'] === 'folder') {
                $folders[] = [$entry['group_label'] ?? '', $entry['file_count'] ?? 0, $entry['match_count'] ?? -1];
            }
        }
        self::assertSame([['/lib/Show/Season 01', 2, 1], ['/lib/Show/Season 02', 2, 1]], $folders);
        self::assertSame(2, $payload['total_matches']);
    }

    public function testASingleRowRefreshOnAResultsViewMarksTheRunsResults(): void
    {
        $state = $this->resultsState('folder', false);

        self::assertTrue($this->repository->fetchFilterMatch($state, 103));
        self::assertFalse($this->repository->fetchFilterMatch($state, 102));
        self::assertFalse($this->repository->fetchFilterMatch($state, 104));
    }

    /** A results view with its run's results and, when `$filtered`, the filter on top. */
    private function resultsState(string $mode, bool $filtered): MediaQueryState
    {
        // The shared sets' store attached a runtime.db already.
        if ($this->db->querySingle("SELECT COUNT(*) FROM pragma_database_list WHERE name = 'runtime'") === 0) {
            self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        }
        (new RuntimeSchema())->ensure($this->db);
        self::assertTrue($this->db->exec("INSERT INTO runtime.job_files (job_id, media_file_id, status, matched, data_json) VALUES
            (9, 101, 'evaluated', 1, NULL), (9, 102, 'evaluated', 0, NULL), (9, 103, 'evaluated', 0, '{\"size\":1}'),
            (9, 104, 'skipped', NULL, NULL), (8, 105, 'evaluated', 1, NULL)"));

        $state = $this->state($mode);
        $state->filterRules = $filtered ? [$this->rule()] : [];
        $state->taskResultJobId = 9;

        return $state;
    }

    private function state(string $mode): MediaQueryState
    {
        $state = MediaQueryState::forFilterRules([$this->rule()]);
        $state->perPage = 100;
        $state->mode = 'virtual';
        $state->additionalFiles = AdditionalFiles::fromRequestValue($mode);

        return $state;
    }

    /** @return array<string, mixed> */
    private function rule(): array
    {
        return ['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['MATCH'], 'enabled' => true];
    }

    /**
     * @return array{rows: list<MediaTableRow>, total_rows: int, total_files: int, total_matches: int|null, folder_plan?: list<array{kind: string, group_label?: string, file_count?: int, count?: int, match_count?: int}>}
     */
    private function fetch(MediaQueryState $state): array
    {
        $result = $this->repository->fetchRows($state);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /**
     * @param list<MediaTableRow> $rows
     * @return list<int>
     */
    private function rowIds(array $rows): array
    {
        return array_map(static fn(MediaTableRow $row): int => $row->id, $rows);
    }

    private function seedUntitledFile(int $id, string $path): void
    {
        $this->insert('media_files', [
            'id' => $id,
            'media_item_id' => null,
            'file_path' => $path,
            'filename' => basename($path),
            'file_extension' => 'mkv',
            'file_size' => 1024,
            'file_mtime' => 1,
            'created_at' => '2026-08-31 00:00:00',
        ]);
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
