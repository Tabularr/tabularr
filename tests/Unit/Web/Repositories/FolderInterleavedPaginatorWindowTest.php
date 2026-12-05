<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\NaturalCollation;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\MissingCountCache;
use Tests\Support\Web\RowHydratorFactory;
use Tests\Support\Web\SeedsMediaTableRows;

/** Pins live file pagination against the real schema at folder and page boundaries. */
final class FolderInterleavedPaginatorWindowTest extends TestCase
{
    use SeedsMediaTableRows;

    private SqliteConnection $db;
    private FolderInterleavedPaginator $paginator;
    private MediaTableRepository $table;

    protected function setUp(): void
    {
        $this->db = new \Tests\Support\PrepareRecordingSqliteConnection(':memory:');
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($this->db);
        $database->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($database, new SchemaDdlOperations($database, $logger)))->create();
        $builder = new MediaTableQueryBuilder();
        $factory = new SqliteRunnerFactory();
        $cache = new MissingCountCache();
        $handler = self::createStub(ResultHandler::class);
        $hydrator = RowHydratorFactory::withoutDiskCheck();
        $this->paginator = new FolderInterleavedPaginator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $database,
            $logger,
            $builder,
            new FolderGroupQueryBuilder(),
            $factory,
            $cache,
            $handler,
            $hydrator,
            new \App\Web\Query\TransientCountMemo(new \App\Core\Database\Changes\ConnectionChangeProbe($database, new SqliteRunnerFactory(), $logger, new ResultHandler($logger))),
            self::createStub(FolderSetMaterializer::class),
            self::createStub(\App\Web\Query\FolderStructureKeeper::class),
            new \App\Web\Query\FolderCountLock(sys_get_temp_dir()),
            self::createStub(\App\Web\Query\KeptFolderViews::class),
        );
        $this->table = new MediaTableRepository(
            new \App\Core\Utils\SystemMonotonicClock(),
            $database,
            $logger,
            $builder,
            $factory,
            $hydrator,
            $this->paginator,
            self::createStub(CalculatedRollupMaterializer::class),
            self::createStub(FilterSetMaterializer::class),
            self::createStub(AdditionalFilesMaterializer::class),
            $cache,
            $handler,
            new \App\Web\Query\TransientCountMemo(new \App\Core\Database\Changes\ConnectionChangeProbe($database, new SqliteRunnerFactory(), $logger, new ResultHandler($logger))),
            self::createStub(\App\Web\Repositories\SearchFileEstimate::class),
            // Two of a list's files at a time, so the sort values of one take several statements.
            2,
        );
        $this->seedTitle(1, 'Alpha', '/lib/Alpha');
        $this->seedTitle(2, 'Beta', '/lib/Beta');
        $this->seedTitle(3, 'Empty', '/lib/Empty');
        $this->seedFile(100, 1, '/lib/Alpha/01.mkv');
        $this->seedFile(101, 1, '/lib/Alpha/02.mkv');
        $this->seedFile(102, 1, '/lib/Alpha/00-deleted.mkv', '2026-09-01 00:00:00');
        $this->seedFile(200, 2, '/lib/Beta/01.mkv');
        $this->seedFile(300, 3, '/lib/Empty/deleted.mkv', '2026-09-01 00:00:00');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{int, string, int, list<int>, list<array<string, int|string>>, int}> */
    public static function folderPages(): iterable
    {
        yield 'exact first boundary' => [1, '', 5, [100, 101], [
            ['kind' => 'folder', 'group_label' => '/lib/Alpha', 'file_count' => 2],
            ['kind' => 'files', 'count' => 2],
        ], 3];
        yield 'header at next boundary' => [2, '', 5, [200], [
            ['kind' => 'folder', 'group_label' => '/lib/Beta', 'file_count' => 1],
            ['kind' => 'files', 'count' => 1],
        ], 3];
        yield 'past last page' => [3, '', 5, [], [], 3];
        yield 'empty folder' => [1, '/lib/Empty', 0, [], [], 3];
        yield 'empty folder past last' => [2, '/lib/Empty', 0, [], [], 3];
        yield 'scoped folder exact page' => [1, '/lib/Alpha', 3, [100, 101], [
            ['kind' => 'folder', 'group_label' => '/lib/Alpha', 'file_count' => 2],
            ['kind' => 'files', 'count' => 2],
        ], 3];
        yield 'scoped folder next page' => [2, '/lib/Alpha', 3, [], [], 3];
        yield 'end inside group' => [1, '', 5, [100], [
            ['kind' => 'folder', 'group_label' => '/lib/Alpha', 'file_count' => 2],
            ['kind' => 'files', 'count' => 1],
        ], 2];
        yield 'start inside group' => [2, '', 5, [101], [
            ['kind' => 'files', 'count' => 1],
            ['kind' => 'folder', 'group_label' => '/lib/Beta', 'file_count' => 1],
        ], 2];
    }

    /**
     * A list of the folder view holds its files as the view's pages show them, folder by folder.
     * The natural collation reads `S 1` and `S1` as one name, and the view keeps them apart, as
     * it does two folders that differ only in capital letters.
     */
    public function testAListHoldsTheFilesInThePagesOrder(): void
    {
        self::assertTrue($this->db->createCollation(NaturalCollation::NAME, NaturalCollation::compare(...)));
        $this->seedFile(400, 2, '/lib/S1/02 b.mkv');
        $this->seedFile(401, 2, '/lib/S 1/10 a.mkv');
        $this->seedFile(402, 2, '/lib/S1/9 c.mkv');
        $this->seedFile(403, 2, '/lib/S 1/2 d.mkv');
        $this->seedFile(404, 2, '/lib/S10/1.mkv');
        $this->seedFile(405, 2, '/lib/S2/1.mkv');
        $this->seedFile(406, 2, '/lib/s2/0.mkv');
        $this->seedFile(407, 2, '/lib/s2/2.mkv');
        $this->seedFile(408, 2, '/LIB/S2/1.mkv');
        foreach (['filename', 'size', 'duration', 'file.file_path', 'title.title', 'video.format', 'file.file_extension'] as $sort) {
            foreach (['asc', 'desc'] as $direction) {
                foreach ([false, true] as $natural) {
                    $shown = [];
                    for ($page = 1; $page <= 10; $page++) {
                        $state = $this->state($page, '');
                        [$state->sort, $state->dir, $state->naturalSort, $state->perPage] = [$sort, $direction, $natural, 3];
                        foreach ($this->successValue($this->paginator->fetch($state, []))['rows'] as $row) {
                            $shown[] = $row->id;
                        }
                    }
                    self::assertCount(12, $shown);
                    $state = $this->state(2, '');
                    [$state->sort, $state->dir, $state->naturalSort, $state->perPage] = [$sort, $direction, $natural, 3];
                    self::assertSame(12, $this->successValue($this->table->openRowList($state)));
                    self::assertSame($shown, $this->successValue($this->table->rowListIds(0, 100)), $sort . ' ' . $direction . ($natural ? ' natural' : ''));
                    self::assertSame(array_slice($shown, 4, 2), $this->successValue($this->table->rowListIds(4, 2)));
                    $this->table->closeRowList();
                }
            }
        }
    }

    /** @param list<int> $ids
     * @param list<array<string, int|string>> $plan
     */
    #[DataProvider('folderPages')]
    public function testFolderWindowsExcludeDeletedRows(int $page, string $path, int $total, array $ids, array $plan, int $perPage): void
    {
        $state = $this->state($page, $path);
        $state->perPage = $perPage;
        $payload = $this->successValue($this->paginator->fetch($state, []));
        self::assertSame([$total, $ids, $plan], [
            $payload['total_rows'], $this->ids($payload['rows']), $payload['folder_plan'],
        ]);
    }

    /** @return iterable<string, array{int, bool}> */
    public static function pageSizes(): iterable
    {
        foreach ([1, 2, 3, 4, 5, 50] as $perPage) {
            yield $perPage . ' a page' => [$perPage, false];
            yield $perPage . ' a page in natural order' => [$perPage, true];
        }
    }

    /**
     * Folders whose names differ only in capital letters, in the last name and above it, are
     * each shown with their own files, whatever the page size.
     */
    #[DataProvider('pageSizes')]
    public function testFoldersThatDifferOnlyInCapitalLettersEachShowTheirFiles(int $perPage, bool $natural): void
    {
        $this->db->createCollation(NaturalCollation::NAME, NaturalCollation::compare(...));
        $this->seedTitle(4, 'alpha', '/lib/alpha');
        $this->seedTitle(5, 'ALPHA', '/LIB/Alpha');
        $this->seedFile(400, 4, '/lib/alpha/00.mkv');
        $this->seedFile(401, 4, '/lib/alpha/03.mkv');
        $this->seedFile(402, 4, '/lib/alpha/00-deleted.mkv', '2026-09-01 00:00:00');
        $this->seedFile(500, 5, '/LIB/Alpha/09.mkv');

        $ids = [];
        $plan = [];
        for ($page = 1; $page <= 20; $page++) {
            $state = $this->state($page, '');
            $state->perPage = $perPage;
            $state->naturalSort = $natural;
            $payload = $this->successValue($this->paginator->fetch($state, []));
            self::assertSame([10, 6], [$payload['total_rows'], $payload['total_files']]);
            array_push($ids, ...$this->ids($payload['rows']));
            array_push($plan, ...$payload['folder_plan']);
        }

        self::assertSame([500, 100, 101, 400, 401, 200], $ids, 'every file, under its own folder');
        self::assertSame(
            [['/LIB/Alpha', 1], ['/lib/Alpha', 2], ['/lib/alpha', 2], ['/lib/Beta', 1]],
            array_values(array_map(
                static fn(array $entry): array => [$entry['group_label'] ?? '', $entry['file_count'] ?? 0],
                array_filter($plan, static fn(array $entry): bool => $entry['kind'] === 'folder'),
            )),
        );
    }

    /** @return iterable<string, array{\Closure(MediaQueryState): mixed}> */
    public static function plans(): iterable
    {
        yield 'the global grouping index' => [static fn(MediaQueryState $state): mixed => null];
        yield 'one library' => [static fn(MediaQueryState $state): mixed => $state->activeLibraryIds = [1]];
        yield 'two libraries' => [static fn(MediaQueryState $state): mixed => $state->activeLibraryIds = [1, 2]];
        yield 'a filter join' => [static fn(MediaQueryState $state): mixed => $state->filterRules = [
            ['source' => 'general', 'field' => 'duration', 'operator' => 'is_null', 'values' => [], 'enabled' => true],
        ]];
        yield 'a search' => [static fn(MediaQueryState $state): mixed => $state->q = 'mkv'];
        yield 'a path scope' => [static fn(MediaQueryState $state): mixed => $state->path = '/lib'];
        yield 'a natural order' => [static fn(MediaQueryState $state): mixed => $state->naturalSort = true];
        yield 'one library in a natural order' => [static function (MediaQueryState $state): void {
            $state->activeLibraryIds = [1];
            $state->naturalSort = true;
        }];
    }

    /**
     * Each statement names the index its plan needs, and every plan counts the folders byte for
     * byte.
     *
     * @param \Closure(MediaQueryState): mixed $scope
     */
    #[DataProvider('plans')]
    public function testEveryPlanCountsTheFoldersByTheirExactNames(\Closure $scope): void
    {
        $this->db->createCollation(NaturalCollation::NAME, NaturalCollation::compare(...));
        $this->insert('libraries', ['id' => 1, 'name' => 'One', 'kind' => 'library']);
        $this->insert('libraries', ['id' => 2, 'name' => 'Two', 'kind' => 'library']);
        $this->seedTitle(4, 'alpha', '/lib/alpha');
        $this->seedFile(400, 4, '/lib/alpha/00.mkv');
        $this->seedFile(401, 4, '/lib/ALPHA/03.mkv');
        self::assertTrue($this->db->exec('UPDATE media_files SET library_id = 1 + id % 2'));
        $state = $this->state(1, '');
        $state->perPage = 50;
        $scope($state);
        $libraries = $state->activeLibraryIds === [1] ? 'library_id = 1 AND ' : '';
        $expected = [];
        $rows = $this->db->query("SELECT directory, COUNT(*) AS files FROM media_files WHERE {$libraries}deleted_at IS NULL GROUP BY directory");
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $expected[is_string($row['directory']) ? $row['directory'] : ''] = $row['files'];
        }

        $payload = $this->successValue($this->paginator->fetch($state, []));

        $folders = [];
        foreach ($payload['folder_plan'] as $entry) {
            if ($entry['kind'] === 'folder') {
                $folders[$entry['group_label'] ?? ''] = $entry['file_count'] ?? 0;
            }
        }
        self::assertEqualsCanonicalizing(array_map(null, array_keys($expected), $expected), array_map(null, array_keys($folders), $folders));
        self::assertSame(count($expected) + array_sum($expected), $payload['total_rows']);
        self::assertCount((int) array_sum($expected), $payload['rows']);
    }

    /** The folders of a group hold the view's scope, as its file counts do. */
    public function testAScopeKeepsToItsOwnFolder(): void
    {
        $this->seedTitle(4, 'alpha', '/lib/alpha');
        $this->seedFile(400, 4, '/lib/alpha/00.mkv');
        $this->seedFile(401, 4, '/lib/alpha/Extras/00.mkv');
        $this->seedFile(103, 1, '/lib/Alpha/extras/00.mkv');

        $state = $this->state(1, '/lib/alpha');
        $state->perPage = 50;
        $payload = $this->successValue($this->paginator->fetch($state, []));
        self::assertSame([4, [400, 401]], [$payload['total_rows'], $this->ids($payload['rows'])]);
        self::assertSame(
            ['/lib/alpha', '/lib/alpha/Extras'],
            array_values(array_filter(array_column($payload['folder_plan'], 'group_label'))),
        );
    }

    /** @return iterable<string, array{int, string, int, list<int>}> */
    public static function flatPages(): iterable
    {
        yield 'exact first boundary' => [1, '', 3, [100, 101]];
        yield 'last page' => [2, '', 3, [200]];
        yield 'past last page' => [3, '', 3, []];
        yield 'empty folder' => [1, '/lib/Empty', 0, []];
        yield 'scoped exact page' => [1, '/lib/Alpha', 2, [100, 101]];
        yield 'scoped past last' => [2, '/lib/Alpha', 2, []];
    }

    /** @param list<int> $ids */
    #[DataProvider('flatPages')]
    public function testFlatWindowsExcludeDeletedRows(int $page, string $path, int $total, array $ids): void
    {
        $state = $this->state($page, $path);
        $state->view = 'flat';
        $state->mode = 'paged';
        $state->perPage = 2;
        $payload = $this->successValue($this->table->fetchRows($state));
        self::assertSame([$total, $ids], [$payload['total_rows'], $this->ids($payload['rows'])]);
    }

    /** @param list<MediaTableRow> $rows
     * @return list<int>
     */
    private function ids(array $rows): array
    {
        return array_map(static fn(MediaTableRow $row): int => $row->id, $rows);
    }

    private function state(int $page, string $path): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'id';
        $state->dir = 'asc';
        $state->page = $page;
        $state->perPage = 3;
        $state->view = 'folder';
        $state->mode = 'virtual';
        $state->path = $path;
        return $state;
    }

    /** Path hints distinguish a live file, a directory and an unresolved shared prefix. */
    public function testPathScopeShapesReachTheRequestState(): void
    {
        foreach (['/lib/Alpha/01.mkv' => true, '/lib/Alpha' => false, '/lib/Missing' => false, '/lib/Alpha/' => null] as $path => $expected) {
            $state = $this->state(1, $path);
            $result = $this->paginator->fetch($state, []);
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame($expected, $state->pathScopeIsFile, $path);
        }
        $this->seedFile(400, 1, '/lib/Alpha/01.mkv/child.mkv');
        $state = $this->state(1, '/lib/Alpha/01.mkv');
        $state->perPage = 10;
        $result = $this->paginator->fetch($state, []);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($state->pathScopeIsFile);
        self::assertSame([100, 400], $this->ids($result->getValue()['rows']));
    }

    /** A one-row folder window contains its header and no files. */
    public function testNullAndZeroPageSizesKeepOneHeader(): void
    {
        foreach ([null, 0, 1] as $perPage) {
            $state = $this->state(1, '');
            $state->perPage = $perPage;
            $result = $this->paginator->fetch($state, []);
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame([], $result->getValue()['rows']);
            self::assertSame([['kind' => 'folder', 'group_label' => '/lib/Alpha', 'file_count' => 2]], $result->getValue()['folder_plan']);
        }
    }


    /** A warm count cache answers totals without an aggregate query. */
    public function testCachedTotalsSkipTheAggregateQuery(): void
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $cache = self::createStub(\App\Library\Libraries\FolderGroupCountCacheRepository::class);
        $cache->method('stamp')->willReturn(\App\Core\Models\Result::successWithInt(1));
        $cache->method('find')->willReturn(\App\Core\Models\Result::successWithArray(['total_files' => 3, 'total_dirs' => 2]));
        self::assertInstanceOf(\Tests\Support\PrepareRecordingSqliteConnection::class, $this->db);
        $this->db->prepared = [];
        $paginator = new FolderInterleavedPaginator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $main,
            self::createStub(LoggerInterface::class),
            new MediaTableQueryBuilder(),
            new FolderGroupQueryBuilder(),
            new SqliteRunnerFactory(),
            $cache,
            self::createStub(ResultHandler::class),
            RowHydratorFactory::withoutDiskCheck(),
            new \App\Web\Query\TransientCountMemo(new \App\Core\Database\Changes\ConnectionChangeProbe($main, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), new ResultHandler(self::createStub(LoggerInterface::class)))),
            self::createStub(FolderSetMaterializer::class),
            self::createStub(\App\Web\Query\FolderStructureKeeper::class),
            new \App\Web\Query\FolderCountLock(sys_get_temp_dir()),
            self::createStub(\App\Web\Query\KeptFolderViews::class),
        );
        $result = $paginator->fetch($this->state(1, ''), []);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([5, 3, [100, 101]], [
            $result->getValue()['total_rows'], $result->getValue()['total_files'], $this->ids($result->getValue()['rows']),
        ]);
        self::assertSame([], array_values(array_filter($this->db->prepared, static fn(string $sql): bool => str_contains($sql, 'AS total_files'))));
    }

    /** An unknown stamp recomputes totals without reading or storing a count. */
    public function testCacheFailuresStillReturnLiveRows(): void
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $cache = $this->createMock(\App\Library\Libraries\FolderGroupCountCacheRepository::class);
        $cache->method('stamp')->willReturn(\App\Core\Models\Result::databaseFailure('Unknown stamp'));
        $cache->expects(self::never())->method('find');
        $cache->expects(self::never())->method('store');
        $paginator = new FolderInterleavedPaginator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $main,
            self::createStub(LoggerInterface::class),
            new MediaTableQueryBuilder(),
            new FolderGroupQueryBuilder(),
            new SqliteRunnerFactory(),
            $cache,
            self::createStub(ResultHandler::class),
            RowHydratorFactory::withoutDiskCheck(),
            new \App\Web\Query\TransientCountMemo(new \App\Core\Database\Changes\ConnectionChangeProbe($main, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), new ResultHandler(self::createStub(LoggerInterface::class)))),
            self::createStub(FolderSetMaterializer::class),
            self::createStub(\App\Web\Query\FolderStructureKeeper::class),
            new \App\Web\Query\FolderCountLock(sys_get_temp_dir()),
            self::createStub(\App\Web\Query\KeptFolderViews::class),
        );
        $result = $paginator->fetch($this->state(1, ''), []);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([5, 3, [100, 101]], [
            $result->getValue()['total_rows'], $result->getValue()['total_files'], $this->ids($result->getValue()['rows']),
        ]);
    }

}
