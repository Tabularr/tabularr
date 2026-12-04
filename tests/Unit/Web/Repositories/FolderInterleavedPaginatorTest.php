<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\FolderGroupCountCacheRepository;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\FolderSetMaterializer;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Repositories\FolderInterleavedPaginator;
use PHPUnit\Framework\TestCase;
use Tests\Support\PrepareRecordingSqliteConnection;
use Tests\Support\Web\RowHydratorFactory;
use Tests\Support\Web\SeedsMediaTableRows;

/**
 * Behavior-lock tests for the pure interleaved-window math extracted from
 * MediaTableRepository::fetchFolderInterleavedRows(). These encode the exact
 * position semantics (a folder header at index $pos, its file i at $pos+1+i)
 * so page boundaries, group straddling, and empty folders stay byte-identical
 * across the extraction. The streaming SQL orchestration is exercised live in
 * the folder-view browser check, and on the real schema for the work folder scope.
 */
final class FolderInterleavedPaginatorTest extends TestCase
{
    use SeedsMediaTableRows;

    private SqliteConnection $db;

    /**
     * The folder view hides a work folder's files, and a work folder scope counts its files
     * and stores the count under its id, so a write in the work folder reaches the cached row.
     */
    public function testAWorkFolderIsHiddenAndItsOwnViewIsCachedUnderItsId(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        $this->insert('libraries', ['id' => 1, 'name' => 'TV', 'kind' => 'library']);
        $this->insert('libraries', ['id' => 7, 'name' => 'Downloads', 'kind' => 'work_folder']);
        $this->seedTitle(1, 'Alpha', '/media/tv/Alpha');
        $this->seedTitle(2, 'Gamma', '/downloads/Gamma');
        $this->seedFile(100, 1, '/media/tv/Alpha/S01E01.mkv');
        $this->seedFile(101, 1, '/media/tv/Alpha/S01E02.mkv');
        $this->seedFile(200, 2, '/downloads/Gamma/Gamma.srt');
        self::assertTrue($this->db->exec('UPDATE media_files SET library_id = 1 WHERE id IN (100, 101)'));
        self::assertTrue($this->db->exec('UPDATE media_files SET library_id = 7 WHERE id = 200'));

        /** @var list<array<int>> $storedScopes */
        $storedScopes = [];
        $cache = self::createStub(FolderGroupCountCacheRepository::class);
        $cache->method('stamp')->willReturnCallback(
            static function (array $libraryIds) use (&$storedScopes): Result {
                $storedScopes[] = $libraryIds;
                return Result::successWithInt(1);
            },
        );
        $cache->method('find')->willReturn(Result::success());
        $cache->method('store')->willReturn(Result::success());
        $paginator = new FolderInterleavedPaginator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $mainDatabase,
            $logger,
            new MediaTableQueryBuilder(),
            new FolderGroupQueryBuilder(),
            new SqliteRunnerFactory(),
            $cache,
            self::createStub(ResultHandler::class),
            RowHydratorFactory::withoutDiskCheck(),
            new \App\Web\Query\TransientCountMemo(new \App\Core\Database\Changes\ConnectionChangeProbe($mainDatabase, new SqliteRunnerFactory(), $logger, new ResultHandler($logger))),
            self::createStub(FolderSetMaterializer::class),
            self::createStub(\App\Web\Query\FolderStructureKeeper::class),
            new \App\Web\Query\FolderCountLock(sys_get_temp_dir()),
            self::createStub(\App\Web\Query\KeptFolderViews::class),
        );

        $hidden = $this->folderState();
        $hidden->hiddenLibraryIds = [7];
        $scoped = $this->folderState();
        $scoped->workFolderId = 7;

        self::assertSame(3, $this->successArray($paginator->fetch($hidden, []))['total_rows'] ?? null);
        self::assertSame(2, $this->successArray($paginator->fetch($scoped, []))['total_rows'] ?? null);
        self::assertSame([[], [7]], $storedScopes);
    }

    /**
     * The group count's file total reaches the structure query, so a materialized filter
     * set over more files than the seek limit walks the grouping index and a narrower one
     * leaves the planner its choice.
     */
    public function testTheFileTotalDecidesWhetherTheStructureWalksTheGroupingIndex(): void
    {
        $recording = new PrepareRecordingSqliteConnection(':memory:');
        $this->db = $recording;
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($recording);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        $recording->exec('CREATE TEMP TABLE tbr_filter_set_id_0 (id INTEGER PRIMARY KEY)');
        $rules = [['source' => 'general', 'field' => 'duration', 'operator' => 'lt', 'values' => ['300']]];
        $fingerprint = (new FilterConditionBuilder())->collectFilterSetSources($rules)[0]->fingerprint;

        $structureHints = [];
        foreach ([SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS + 1, SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS] as $files) {
            $cache = self::createStub(FolderGroupCountCacheRepository::class);
            $cache->method('find')->willReturn(Result::successWithArray(['total_files' => $files, 'total_dirs' => 1]));
            $memo = self::createStub(\App\Web\Query\TransientCountMemo::class);
            $memo->method('find')->willReturn(['total_files' => $files, 'total_dirs' => 1]);
            $paginator = new FolderInterleavedPaginator(
                new \App\Core\Utils\SystemMonotonicClock(),
                $mainDatabase,
                $logger,
                new MediaTableQueryBuilder(),
                new FolderGroupQueryBuilder(),
                new SqliteRunnerFactory(),
                $cache,
                self::createStub(ResultHandler::class),
                RowHydratorFactory::withoutDiskCheck(),
                $memo,
                self::createStub(FolderSetMaterializer::class),
                self::createStub(\App\Web\Query\FolderStructureKeeper::class),
                new \App\Web\Query\FolderCountLock(sys_get_temp_dir()),
                self::createStub(\App\Web\Query\KeptFolderViews::class),
            );
            $state = $this->folderState();
            $state->filterRules = $rules;
            $state->materializedFilterSets = [$fingerprint => 'tbr_filter_set_id_0'];

            $preparedBefore = count($recording->prepared);
            $this->successArray($paginator->fetch($state, []));
            $structure = array_values(array_filter(array_slice($recording->prepared, $preparedBefore), static fn(string $sql): bool => str_contains($sql, 'AS group_label, COUNT(1) AS cnt')));
            self::assertCount(1, $structure);
            $structureHints[] = str_contains($structure[0], 'INDEXED BY idx_media_files_group_dir_sorted');
        }

        self::assertSame([true, false], $structureHints);
    }

    /**
     * A count the memo no longer holds, because a write dropped it, reads the files the memo
     * last counted, so a broad filter walks the grouping index while a scan writes and a narrow
     * one leaves the planner its choice.
     */
    public function testTheFilesLastCountedDecideWhetherTheNextCountWalksTheGroupingIndex(): void
    {
        $recording = new PrepareRecordingSqliteConnection(':memory:');
        $this->db = $recording;
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($recording);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        $rules = [['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['series']]];

        $countHints = [];
        foreach ([SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS + 1, SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS, null] as $files) {
            $memo = self::createStub(\App\Web\Query\TransientCountMemo::class);
            $memo->method('find')->willReturn(null);
            $memo->method('lastFiles')->willReturn($files);
            $paginator = new FolderInterleavedPaginator(
                new \App\Core\Utils\SystemMonotonicClock(),
                $mainDatabase,
                $logger,
                new MediaTableQueryBuilder(),
                new FolderGroupQueryBuilder(),
                new SqliteRunnerFactory(),
                self::createStub(FolderGroupCountCacheRepository::class),
                self::createStub(ResultHandler::class),
                RowHydratorFactory::withoutDiskCheck(),
                $memo,
                self::createStub(FolderSetMaterializer::class),
                self::createStub(\App\Web\Query\FolderStructureKeeper::class),
                new \App\Web\Query\FolderCountLock(sys_get_temp_dir()),
                self::createStub(\App\Web\Query\KeptFolderViews::class),
            );
            $state = $this->folderState();
            $state->filterRules = $rules;

            $preparedBefore = count($recording->prepared);
            $this->successArray($paginator->fetch($state, []));
            $count = array_values(array_filter(array_slice($recording->prepared, $preparedBefore), static fn(string $sql): bool => str_contains($sql, 'AS total_files')));
            self::assertCount(1, $count);
            $countHints[] = str_contains($count[0], 'INDEXED BY idx_media_files_group_dir_sorted');
        }

        self::assertSame([true, false, false], $countHints);
    }

    public function testFilteredCountsFollowRealMediaInfoWritesAndNeverReachDisk(): void
    {
        $recording = new PrepareRecordingSqliteConnection(':memory:');
        $this->db = $recording;
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($recording);
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($database, new SchemaDdlOperations($database, $logger)))->create();
        self::assertTrue((new \App\Core\Database\Schema\CacheSchema($logger))->ensure($recording)->isSuccess());
        $this->seedTitle(1, 'Alpha', '/lib/Alpha');
        foreach ([100, 101, 200, 201] as $id) {
            $season = $id < 200 ? 'Season 1' : 'Season 2';
            $this->seedFile($id, 1, '/lib/Alpha/' . $season . '/' . $id . '.mkv');
        }
        $mediaInfo = new \App\MediaInfo\Database\MediaInfoRepository(
            $database,
            $logger,
            $handler,
            $factory,
            self::createStub(\App\Library\Exclusions\ScanExclusionPolicyFactory::class),
        );
        foreach ([100, 101] as $id) {
            self::assertTrue($mediaInfo->replaceRecord(new \App\MediaInfo\Models\MediaInfoRecord(
                general: new \App\MediaInfo\Models\MediaInfoGeneral(mediaFileId: $id, duration: 60.0),
            ))->isSuccess());
        }
        $cache = new FolderGroupCountCacheRepository($database, $logger, $factory);
        $paginator = new FolderInterleavedPaginator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $database,
            $logger,
            new MediaTableQueryBuilder(),
            new FolderGroupQueryBuilder(),
            $factory,
            $cache,
            $handler,
            RowHydratorFactory::withoutDiskCheck(),
            new \App\Web\Query\TransientCountMemo(new \App\Core\Database\Changes\ConnectionChangeProbe($database, new SqliteRunnerFactory(), $logger, new ResultHandler($logger))),
            self::createStub(FolderSetMaterializer::class),
            self::createStub(\App\Web\Query\FolderStructureKeeper::class),
            new \App\Web\Query\FolderCountLock(sys_get_temp_dir()),
            self::createStub(\App\Web\Query\KeptFolderViews::class),
        );
        $state = $this->folderState();
        $state->filterRules = [['source' => 'general', 'field' => 'duration', 'operator' => 'is_not_null', 'values' => []]];
        self::assertSame(2, $this->successArray($paginator->fetch($state, []))['total_files']);
        $countSql = (new FolderGroupQueryBuilder())->buildGroupCountQuery($state, [])->sql;
        $countsBefore = count(array_filter($recording->prepared, static fn(string $sql): bool => str_starts_with($sql, $countSql)));
        $factory->forgetCachedStatements();
        self::assertSame(2, $this->successArray($paginator->fetch($state, []))['total_files']);
        self::assertSame($countsBefore, count(array_filter($recording->prepared, static fn(string $sql): bool => str_starts_with($sql, $countSql))));
        foreach ([200, 201] as $id) {
            self::assertTrue($mediaInfo->replaceRecord(new \App\MediaInfo\Models\MediaInfoRecord(
                general: new \App\MediaInfo\Models\MediaInfoGeneral(mediaFileId: $id, duration: 60.0),
            ))->isSuccess());
        }
        $factory->forgetCachedStatements();
        $fresh = $this->successArray($paginator->fetch($state, []));
        self::assertSame(4, $fresh['total_files']);
        self::assertIsArray($fresh['rows']);
        self::assertCount(4, $fresh['rows']);
        self::assertSame($countsBefore + 1, count(array_filter($recording->prepared, static fn(string $sql): bool => str_starts_with($sql, $countSql))));
        self::assertNull($cache->find($state->cacheKey(), $cache->stamp([])->getValue())->getValue());
        $unfiltered = $this->folderState();
        self::assertSame(4, $this->successArray($paginator->fetch($unfiltered, []))['total_files']);
        self::assertSame(['total_files' => 4, 'total_dirs' => 2], $cache->find($unfiltered->cacheKey(), $cache->stamp([])->getValue())->getValue());
        $factory->forgetCachedStatements();
        $preparedBefore = count($recording->prepared);
        self::assertSame(4, $this->successArray($paginator->fetch($unfiltered, []))['total_files']);
        self::assertSame([], array_values(array_filter(array_slice($recording->prepared, $preparedBefore), static fn(string $sql): bool => str_contains($sql, 'COALESCE(SUM(cnt), 0) AS total_files'))));
        self::assertTrue($cache->store($state->cacheKey(), $cache->stamp([])->getValue(), 999, 999)->isSuccess());
        $factory->forgetCachedStatements();
        $preparedBefore = count($recording->prepared);
        self::assertSame(4, $this->successArray($paginator->fetch($state, []))['total_files']);
        self::assertSame([], array_values(array_filter(array_slice($recording->prepared, $preparedBefore), static fn(string $sql): bool => str_contains($sql, 'cache_folder_counts'))));
    }

    /**
     * A page that renders with no kept count lists the folders of its window alone and says it
     * was not counted, and the request after it counts the view and keeps the count, so the next
     * page that renders reads it.
     */
    public function testAPageThatRendersWithNoKeptCountListsItsFoldersBeforeTheCount(): void
    {
        [$paginator, $log] = $this->countingPaginator();
        $state = $this->folderState();
        $state->perPage = 2;
        $state->filterRules = [['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']]];
        $rendered = clone $state;
        $rendered->countsAfterPage = true;

        $countsBefore = $this->countsRun($log);
        $first = $this->successArray($paginator->fetch($rendered, []));

        self::assertFalse($first['counted'] ?? null);
        self::assertIsArray($first['rows']);
        self::assertCount(1, $first['rows'], 'A window of two rows holds a folder and one file.');
        self::assertGreaterThanOrEqual(2, $first['total_rows']);
        self::assertSame($countsBefore, $this->countsRun($log), 'The page that renders counted the view.');

        $counted = $this->successArray($paginator->fetch($state, []));
        self::assertSame($countsBefore + 1, $this->countsRun($log), 'The request after the page did not count the view.');
        self::assertTrue($counted['counted'] ?? null);
        self::assertSame(6, $counted['total_rows']);
        self::assertSame(4, $counted['total_files']);

        $countsBefore = $this->countsRun($log);
        $again = $this->successArray($paginator->fetch($rendered, []));
        self::assertTrue($again['counted'] ?? null);
        self::assertSame(6, $again['total_rows']);
        self::assertSame(4, $again['total_files']);
        self::assertSame($countsBefore, $this->countsRun($log));
    }

    /** A view whose first page holds every row it lists is counted by that page, which read it whole. */
    public function testAPageThatRendersEveryRowOfItsViewCountsItWithNoCountQuery(): void
    {
        [$paginator, $log] = $this->countingPaginator();
        $state = $this->folderState();
        $state->filterRules = [['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']]];
        $state->countsAfterPage = true;

        $countsBefore = $this->countsRun($log);
        $page = $this->successArray($paginator->fetch($state, []));

        self::assertTrue($page['counted'] ?? null);
        self::assertSame(6, $page['total_rows']);
        self::assertSame(4, $page['total_files']);
        self::assertSame($countsBefore, $this->countsRun($log));
    }

    /**
     * A paginator over a library of two folders with two mkv files each, with the real count
     * cache and a logger that keeps what it logs.
     *
     * @return array{FolderInterleavedPaginator, \Tests\Support\Logging\SpyLogger}
     */
    private function countingPaginator(): array
    {
        $this->db = new SqliteConnection(':memory:');
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $log = new \Tests\Support\Logging\SpyLogger();
        $handler = new ResultHandler($logger);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($database, new SchemaDdlOperations($database, $logger)))->create();
        self::assertTrue((new \App\Core\Database\Schema\CacheSchema($logger))->ensure($this->db)->isSuccess());
        $this->seedTitle(1, 'Alpha', '/lib/Alpha');
        foreach ([100, 101, 200, 201] as $id) {
            $this->seedFile($id, 1, '/lib/Alpha/' . ($id < 200 ? 'Season 1' : 'Season 2') . '/' . $id . '.mkv');
        }

        return [new FolderInterleavedPaginator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $database,
            $log,
            new MediaTableQueryBuilder(),
            new FolderGroupQueryBuilder(),
            $factory,
            new FolderGroupCountCacheRepository($database, $logger, $factory),
            $handler,
            RowHydratorFactory::withoutDiskCheck(),
            new \App\Web\Query\TransientCountMemo(new \App\Core\Database\Changes\ConnectionChangeProbe($database, new SqliteRunnerFactory(), $logger, new ResultHandler($logger))),
            self::createStub(FolderSetMaterializer::class),
            self::createStub(\App\Web\Query\FolderStructureKeeper::class),
            new \App\Web\Query\FolderCountLock(sys_get_temp_dir()),
            self::createStub(\App\Web\Query\KeptFolderViews::class),
        ), $log];
    }

    /** How many times the paginator counted a view, by the line it logs for each count. */
    private function countsRun(\Tests\Support\Logging\SpyLogger $log): int
    {
        return count(array_filter(
            $log->messagesAt(\App\Core\Models\LogLevel::Debug),
            static fn(string $message): bool => str_starts_with($message, 'Group count computed live'),
        ));
    }

    private function folderState(): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'filename';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 100;
        $state->view = 'folder';
        $state->path = '';
        $state->mode = 'virtual';

        return $state;
    }

    public function testFullGroupInsideWindowEmitsHeaderThenAllFiles(): void
    {
        $step = FolderInterleavedPaginator::planGroupWindow(0, '/lib/A', 3, 0, 10);

        self::assertSame([
            ['kind' => 'folder', 'group_label' => '/lib/A', 'file_count' => 3],
            ['kind' => 'files', 'count' => 3],
        ], $step['plan']);
        self::assertSame([['group_label' => '/lib/A', 'local_offset' => 0, 'count' => 3]], $step['slices']);
        self::assertSame(4, $step['nextPos']);
    }

    public function testEmptyFolderEmitsHeaderOnlyNoSlice(): void
    {
        $step = FolderInterleavedPaginator::planGroupWindow(5, '/lib/Empty', 0, 0, 10);

        self::assertSame([
            ['kind' => 'folder', 'group_label' => '/lib/Empty', 'file_count' => 0],
        ], $step['plan']);
        self::assertSame([], $step['slices']);
        self::assertSame(6, $step['nextPos']);
    }

    public function testGroupEntirelyBeforeWindowContributesNothing(): void
    {
        $step = FolderInterleavedPaginator::planGroupWindow(0, '/lib/A', 3, 10, 20);

        self::assertSame([], $step['plan']);
        self::assertSame([], $step['slices']);
        self::assertSame(4, $step['nextPos']);   // position still advances past the group
    }

    public function testGroupStraddlingWindowStartSkipsHeaderKeepsTailFiles(): void
    {
        // Header at 0 is before offset 5; files at interleaved 1..10, window [5,20)
        // keeps files with local offset 4..9 (6 files).
        $step = FolderInterleavedPaginator::planGroupWindow(0, '/lib/A', 10, 5, 20);

        self::assertSame([['kind' => 'files', 'count' => 6]], $step['plan']);
        self::assertSame([['group_label' => '/lib/A', 'local_offset' => 4, 'count' => 6]], $step['slices']);
        self::assertSame(11, $step['nextPos']);
    }

    public function testGroupStraddlingWindowEndTruncatesFiles(): void
    {
        // Header at 0 + files at 1..10, window [0,5) keeps header + files 0..3 (4 files).
        $step = FolderInterleavedPaginator::planGroupWindow(0, '/lib/A', 10, 0, 5);

        self::assertSame([
            ['kind' => 'folder', 'group_label' => '/lib/A', 'file_count' => 10],
            ['kind' => 'files', 'count' => 4],
        ], $step['plan']);
        self::assertSame([['group_label' => '/lib/A', 'local_offset' => 0, 'count' => 4]], $step['slices']);
        self::assertSame(11, $step['nextPos']);
    }

    public function testAGroupEndingAtTheWindowEndIsWhole(): void
    {
        // Window [0,4) exactly covers header(0)+files(1,2,3).
        $step = FolderInterleavedPaginator::planGroupWindow(0, '/lib/A', 3, 0, 4);

        self::assertSame(4, $step['nextPos']);
    }

    public function testStreamingSequenceInterleavesFoldersAndFilesForPageTwo(): void
    {
        // Three directories [3,2,4] files; perPage 5, page 2 => window [5,10) over the
        // interleaved sequence. Expected visible rows (indices 5..9):
        //   5,6 = dir B files (local 0,1); 7 = dir C header; 8,9 = dir C files (local 0,1).
        [$plan, $slices, $groupsRead] = $this->streamGroups(
            [['/lib/A', 3], ['/lib/B', 2], ['/lib/C', 4]],
            offset: 5,
            end: 10,
        );

        self::assertSame([
            ['kind' => 'files', 'count' => 2],
            ['kind' => 'folder', 'group_label' => '/lib/C', 'file_count' => 4],
            ['kind' => 'files', 'count' => 2],
        ], $plan);
        self::assertSame([
            ['group_label' => '/lib/B', 'local_offset' => 0, 'count' => 2],
            ['group_label' => '/lib/C', 'local_offset' => 0, 'count' => 2],
        ], $slices);
        // Streaming stops after dir C (its end 12 >= window end 10); dir A/B/C read = 3.
        self::assertSame(3, $groupsRead);
    }

    /**
     * Replays the streaming loop the paginator runs over the group-structure
     * cursor, stopping as soon as planGroupWindow signals the window is covered.
     *
     * @param list<array{0: string, 1: int}> $groups (group_label, file count) in order
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: int}
     */
    private function streamGroups(array $groups, int $offset, int $end): array
    {
        $plan = [];
        $slices = [];
        $pos = 0;
        $read = 0;
        foreach ($groups as [$label, $cnt]) {
            $read++;
            $step = FolderInterleavedPaginator::planGroupWindow($pos, $label, $cnt, $offset, $end);
            foreach ($step['plan'] as $entry) {
                $plan[] = $entry;
            }
            foreach ($step['slices'] as $slice) {
                $slices[] = $slice;
            }
            $pos = $step['nextPos'];
            if ($step['nextPos'] >= $end) {
                break;
            }
        }

        return [$plan, $slices, $read];
    }
}
