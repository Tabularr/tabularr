<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\BuiltQuery;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\Changes\RunningWriters;
use App\Core\Database\MediaInfoTrackFigures;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaInfo\MediaInfoDerivation;
use App\Web\Models\MediaQueryState;
use App\Web\Query\AdditionalFilesMaterializer;
use App\Web\Query\CalculatedRollupMaterializer;
use App\Web\Query\FilterSetMaterializer;
use App\Web\Query\FolderCountLock;
use App\Web\Query\KeptFlatOrders;
use App\Web\Query\KeptFolderViews;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\TransientCountMemo;
use App\Web\Query\WaitingMediaInfo;
use App\Web\Repositories\FolderInterleavedPaginator;
use App\Web\Repositories\MediaTableRepository;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Web\MissingCountCache;
use Tests\Support\Web\RowHydratorFactory;
use Tests\Support\Web\SeedsMediaTableRows;

/**
 * Mirrors: src/Web/Query/KeptFlatOrders.php
 *
 * A kept Flat view order gives each block the files the view's own order gives it, whatever a scan
 * writes, a write that reaches no file of the view keeps the order as it is, and a block after the
 * first reads the files by position and no file of `media_files` but those it shows.
 */
final class KeptFlatOrdersTest extends LibraryMutationDatabaseTest
{
    use SeedsMediaTableRows;

    private const array SERIES = [['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['series'], 'enabled' => true]];

    private const array DUPLICATES = [['source' => 'calc_file', 'field' => 'duplicate_group_size', 'operator' => 'gt', 'values' => ['1'], 'enabled' => true]];

    private const array SRT = [['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['srt'], 'enabled' => true]];

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSucceeded((new CacheSchema($this->logger))->ensure($this->db));
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach ([...RuntimeSchema::keptFolderViewStatements(), ...RuntimeSchema::keptFolderViewReadStatements(), ...RuntimeSchema::keptFlatOrderStatements()] as $sql) {
            $this->exec($sql);
        }
        $this->seedTitle(1, 'Alpha', '/media/Alpha', ['kind' => 'series']);
        $this->seedTitle(2, 'Beta', '/media/Beta', ['kind' => 'movie']);
        foreach ([100 => 'e3.mkv', 101 => 'e1.srt', 102 => 'e5.mkv', 103 => 'e2.mkv', 104 => 'e4.srt', 105 => 'e0.mkv'] as $id => $name) {
            $this->seedFile($id, 1, '/media/Alpha/Season 01/' . $name);
        }
        $this->seedFile(200, 2, '/media/Beta/b.mkv');
        $this->seedFile(201, 2, '/media/Beta/a.srt');
        $this->exec('UPDATE media_files SET file_size = id * 7 % 13');
        $this->exec('DELETE FROM media_changes');
    }

    /** @param list<array<string, mixed>> $rules */
    #[\PHPUnit\Framework\Attributes\DataProvider('views')]
    public function testEachBlockHoldsTheViewsOwnFilesWhateverAScanWrites(array $rules, string $sort, string $dir): void
    {
        $state = $this->state($rules, $sort, $dir);
        $orders = $this->keptOrders();
        self::assertSame($this->fullOrder($state), $this->blocks($orders, $state), 'The first block builds the order.');

        $writes = [
            'a new file of the series' => "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (300, 10, '/media/Alpha/Season 01/e6.srt', 'e6.srt', 'srt', 3, 1, 'now')",
            'a file removed' => "UPDATE media_files SET deleted_at = 'now' WHERE id = 102",
            'a file renamed' => "UPDATE media_files SET filename = 'a0.mkv', file_path = '/media/Alpha/Season 01/a0.mkv' WHERE id = 100",
            'a new size' => 'UPDATE media_files SET file_size = 50 WHERE id = 105',
            'a new extension' => "UPDATE media_files SET file_extension = 'srt' WHERE id = 200",
            'a title of another kind' => "UPDATE media_titles SET kind = 'series' WHERE id = 2",
            'a file deleted outright' => 'DELETE FROM media_files WHERE id = 101',
        ];
        foreach ($writes as $write => $sql) {
            $this->exec($sql);
            self::assertSame($this->fullOrder($state), $this->blocks($orders, $state), 'After ' . $write);
        }
        self::assertSame($this->fullOrder($state), $this->blocks($this->keptOrders(), $state), 'Another worker reads the same order.');
    }

    /** @return iterable<string, array{list<array<string, mixed>>, string, string}> */
    public static function views(): iterable
    {
        yield 'series by name' => [self::SERIES, 'filename', 'asc'];
        yield 'series by size, largest first' => [self::SERIES, 'size', 'desc'];
        yield 'srt by path' => [self::SRT, 'file.file_path', 'asc'];
        yield 'every file by name' => [[], 'filename', 'desc'];
    }

    /**
     * A sort by a value the table works out under its column's name, such as a title's kind or
     * release year, keeps the order the table's own query gives, read from that query rather than
     * from the kept order's own. The kept order once named the column without making it, which
     * SQLite reads as one text for every file, so the order fell to the file ids and every block
     * after the first showed other files than the view's own.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('projectedSorts')]
    public function testASortByAWorkedOutValueKeepsTheTablesOwnOrder(string $sort, string $dir): void
    {
        $this->exec('UPDATE media_titles SET release_year = 1999 WHERE id = 1');
        $this->exec('UPDATE media_titles SET release_year = 2001 WHERE id = 2');
        $state = $this->state([], $sort, $dir);
        self::assertTrue(\App\Web\Query\MediaTableOrdering::sortsByProjectedValue($state), $sort . ' sorts by a worked-out value.');
        $own = array_map(
            static fn(array $row): int => RowCast::int($row['id'] ?? null),
            $this->rowsOf((new MediaTableQueryBuilder())->buildOrderedIdsQuery($state)),
        );

        self::assertSame($own, $this->fullOrder($state));
        self::assertSame($own, $this->blocks($this->keptOrders(), $state));
    }

    /**
     * A sort by a figure of all of a file's tracks, such as Container Overhead, which was sorted again
     * at every read because its order was refused, keeps its order, and a new read of a file, which
     * writes the file's stored figures beside its journaled rows, gives the file its new place.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('figureSorts')]
    public function testASortByAStoredFigureKeepsItsOrderUntilAFileOfTheViewIsReadAgain(string $sort): void
    {
        $read = function (int $id, int $tracks): void {
            $this->exec("INSERT OR REPLACE INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, video_count, derivation_version) VALUES ({$id}, 1, 1, 1, " . MediaInfoDerivation::VERSION . ')');
            $this->exec("DELETE FROM mediainfo_text_tracks WHERE media_file_id = {$id}");
            for ($track = 0; $track < $tracks; $track++) {
                $this->exec("INSERT INTO mediainfo_text_tracks (media_file_id, stream_kind_order, stream_size, title, \"forced\", language_normalized) VALUES ({$id}, {$track}, 9, 'SDH', 1, 'l{$track}')");
                $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_kind_order, title, \"forced\") VALUES ({$id}, {$track}, 'commentary', 1)");
            }
            $this->exec(MediaInfoTrackFigures::writeSql('g.media_file_id = ' . $id));
        };
        foreach ([100 => 2, 101 => 0, 102 => 3, 103 => 1, 104 => 5, 200 => 4] as $id => $tracks) {
            $read($id, $tracks);
        }
        $state = $this->state([], $sort, 'desc');
        $orders = $this->keptOrders();
        self::assertSame($this->fullOrder($state), $this->blocks($orders, $state));
        self::assertCount(1, $this->rows('SELECT id FROM runtime.cache_flat_orders'), 'The order is kept.');

        $read(103, 6);
        $after = $this->blocks($orders, $state);
        self::assertSame($this->fullOrder($state), $after);
        self::assertLessThan(array_search(104, $after, true), array_search($sort === 'calc_general.container_overhead_bytes' ? 200 : 103, $after, true));
    }

    /** @return iterable<string, array{string}> */
    public static function figureSorts(): iterable
    {
        foreach (['calc_general.container_overhead_bytes', 'calc_general.language_count_all', 'calc_audio.commentary_count', 'calc_audio.forced_count', 'calc_text.forced_count', 'calc_text.sdh_count'] as $sort) {
            yield $sort => [$sort];
        }
    }

    /**
     * 762 2 WAITING-VALUES: a sort by a value Tabularr works out puts a file whose value waits after
     * every other file, by a test that reads only that file's own general row, so the journal keeps
     * the order across the background runner's writes, and each block holds the view's own files
     * while files wait and after. The order was refused once, because the test reads the general
     * rows a second time, and every block sorted the whole library, 27 s for a block deep in it.
     */
    public function testASortByAValueSomeFileWaitsForKeepsItsOrderWhileFilesWaitAndAfter(): void
    {
        foreach ([100 => 900, 101 => 300, 102 => 700, 103 => 500, 104 => 100, 105 => 800, 200 => 600, 201 => 200] as $id => $rate) {
            $this->exec('INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, overall_bit_rate, derivation_version) VALUES ('
                . $id . ', 1, 1024, ' . $rate . ', ' . MediaInfoDerivation::VERSION . ')');
        }
        $this->exec('UPDATE mediainfo_general_tracks SET derivation_version = 0 WHERE media_file_id IN (100, 103)');
        $this->exec('DELETE FROM media_changes');
        $state = $this->state([], 'general.overall_bit_rate', 'desc');
        $state->waitingSortSql = WaitingMediaInfo::waitsSql('general', 'overall_bit_rate');
        $orders = $this->keptOrders();
        self::assertSame([105, 102, 200, 101, 201, 104, 100, 103], $this->fullOrder($state), 'the files that wait come last');
        self::assertSame($this->fullOrder($state), $this->blocks($orders, $state), 'The first block builds the order.');

        $writes = [
            'a waiting file worked out' => 'UPDATE mediainfo_general_tracks SET derivation_version = ' . MediaInfoDerivation::VERSION . ', overall_bit_rate = 650 WHERE media_file_id = 100',
            'a file that waits again' => 'UPDATE mediainfo_general_tracks SET derivation_version = 0 WHERE media_file_id = 105',
            'a file that waits for the read of its writer' => 'UPDATE mediainfo_general_tracks SET waits_for_read = 1 WHERE media_file_id = 102',
            'every file worked out' => 'UPDATE mediainfo_general_tracks SET derivation_version = ' . MediaInfoDerivation::VERSION . ', waits_for_read = 0',
        ];
        foreach ($writes as $write => $sql) {
            $this->exec($sql);
            self::assertSame($this->fullOrder($state), $this->blocks($orders, $state), 'After ' . $write);
        }
        self::assertCount(1, $this->rowsOf(new BuiltQuery('SELECT id FROM runtime.cache_flat_orders', [])), 'The order is kept.');
    }

    /** @return iterable<string, array{string, string}> */
    public static function projectedSorts(): iterable
    {
        yield 'kind, last first' => ['title.kind', 'desc'];
        yield 'kind' => ['title.kind', 'asc'];
        yield 'release year' => ['title.release_year', 'asc'];
        yield 'release year, newest first' => ['title.release_year', 'desc'];
    }

    /**
     * Every column the table sorts by: the kept order's statement makes each column it orders by, so
     * no name in it falls back to a text, which SQLite does for a double-quoted name it cannot find.
     */
    public function testTheKeptOrderMakesEveryColumnItOrdersBy(): void
    {
        $builder = new MediaTableQueryBuilder();
        $checked = 0;
        foreach (\App\MediaTable\Fields\MediaColumnReferenceCatalog::columns() as $key => $column) {
            $sortKey = $column['sort_key'] ?? '';
            if (!is_string($sortKey) || $sortKey === '') {
                continue;
            }
            foreach (['asc', 'desc'] as $dir) {
                $query = $builder->buildKeptOrderQuery($this->state([], $sortKey, $dir));
                if ($query === null) {
                    continue;
                }
                preg_match_all('/"(col_[A-Za-z0-9_]+)"/', $query->sql, $named);
                foreach (array_unique($named[1]) as $name) {
                    self::assertMatchesRegularExpression('/ AS "?' . $name . '"?(?:,| FROM)/', $query->sql, $key . ' ' . $dir . ' orders by ' . $name . ', which its statement never makes.');
                }
                $checked++;
            }
        }
        self::assertGreaterThan(100, $checked);
    }

    /** A write that reaches no file the view shows or showed moves the order's marks and nothing else. */
    public function testAWriteThatReachesNoFileOfTheViewKeepsTheOrder(): void
    {
        $state = $this->state(self::SRT, 'filename', 'asc');
        $orders = $this->keptOrders();
        $this->blocks($orders, $state);
        $this->exec('UPDATE runtime.cache_flat_orders SET total_files = 99');

        $this->exec('UPDATE media_files SET file_size = 77 WHERE id = 100');
        $this->blocks($orders, $state, 99);

        self::assertSame(99, RowCast::int($this->rows('SELECT total_files FROM runtime.cache_flat_orders')[0]['total_files'] ?? null), 'The order was not built again.');
        $this->exec("UPDATE media_files SET file_extension = 'srt' WHERE id = 100");
        self::assertSame($this->fullOrder($state), $this->blocks($orders, $state), 'A file that joined the view builds the order again.');
    }

    /**
     * FOLDER-VIEW-CATCH-UP-MEMORY 1: a row of a title stands for every file of the title, so an order
     * whose journal holds a title row that stands for more files than the cap is built again rather
     * than read past its files, even when none of them is a file the view shows.
     */
    public function testAnOrderWhoseTitleRowStandsForMoreFilesThanTheCapIsBuiltAgain(): void
    {
        $this->seedTitle(3, 'Gamma', '/media/Gamma', ['kind' => 'series']);
        $this->exec('WITH RECURSIVE n(i) AS (SELECT 0 UNION ALL SELECT i + 1 FROM n WHERE i < ' . SettingsRegistry::KEPT_FOLDER_VIEW_MAX_CHANGES . ")
            INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            SELECT 1000 + i, 30, '/media/Gamma/Disc ' || (i / 50) || '/t' || i || '.mkv', 't' || i || '.mkv', 'mkv', 1, 1, 'now' FROM n");
        $this->exec('DELETE FROM media_changes');
        $state = $this->state(self::SRT, 'filename', 'asc');
        $orders = $this->keptOrders();
        $this->blocks($orders, $state);
        $this->exec('UPDATE runtime.cache_flat_orders SET built_at = 0');

        $this->exec('UPDATE media_titles SET release_year = 2001 WHERE id = 3');

        self::assertSame($this->fullOrder($state), $this->blocks($orders, $state));
        self::assertNotSame(0, RowCast::int($this->rows('SELECT built_at FROM runtime.cache_flat_orders')[0]['built_at'] ?? null), 'The order was built again.');
    }

    /**
     * SPEED-HUNT 2: a Flat view with a filter sorted every file it shows for each block, 1.2 to 2.4 s
     * a block for the series of a library of more than 500,000 files, so the second block of the page reads
     * the files of the kept order by position and reads `media_files` only for the files it shows.
     */
    public function testASecondBlockOfTheMediaTableReadsTheKeptOrderAndOnlyTheFilesItShows(): void
    {
        $builder = new MediaTableQueryBuilder();
        $repository = $this->repository($builder);
        $first = $this->state(self::SERIES, 'size', 'asc');
        $first->perPage = 2;
        $page = $repository->fetchRows($first, ['file.filename']);
        self::assertTrue($page->isSuccess(), $page->getMessage());
        self::assertSame(6, $page->getValue()['total_files']);
        self::assertNotNull($first->afterAnswer);
        ($first->afterAnswer)();

        $second = $this->state(self::SERIES, 'size', 'asc');
        $second->perPage = 2;
        $second->page = 2;
        $second->knownTotalRows = 6;
        [$result, $statements] = $this->db->recordingStatements(static fn() => $repository->fetchRows($second, ['file.filename']));
        self::assertTrue($result->isSuccess(), $result->getMessage());

        self::assertSame(array_slice($this->fullOrder($second), 2, 2), array_map(static fn($row): int => $row->id, $result->getValue()['rows']));
        $reads = [];
        foreach ($statements as $sql) {
            if (preg_match('/^\s*(SELECT|WITH)\b/i', $sql) !== 1 || !str_contains($sql, 'media_files')) {
                continue;
            }
            $plan = $this->rows('EXPLAIN QUERY PLAN ' . $sql);
            foreach ($plan as $line) {
                $detail = RowCast::string($line['detail'] ?? null);
                if (preg_match('/^(SCAN|SEARCH) mf\b/', $detail) === 1 && !str_starts_with($detail, 'SEARCH mf USING INTEGER PRIMARY KEY')) {
                    $reads[] = $detail;
                }
            }
        }
        self::assertSame([], $reads, 'The second block read media_files beyond the files it shows.');
    }

    /**
     * TABLE-SPEED-4 2: building the order costs more than reading the first block, 0.71 s against
     * 0.55 s for the series of a library of more than 500,000 files, so the first block is read as before
     * and builds no order, and the order is built once its answer is sent, which the request leaves
     * in the state's after-answer work. The next block then reads the order the work built.
     */
    public function testTheFirstBlockBuildsNoOrderAndLeavesItsBuildForAfterTheAnswer(): void
    {
        $repository = $this->repository(new MediaTableQueryBuilder());
        $first = $this->state(self::SERIES, 'size', 'asc');
        $page = $repository->fetchRows($first, ['file.filename']);
        self::assertTrue($page->isSuccess(), $page->getMessage());

        self::assertSame(array_slice($this->fullOrder($first), 0, 2), array_map(static fn($row): int => $row->id, $page->getValue()['rows']));
        self::assertSame(6, $page->getValue()['total_files']);
        self::assertSame([], $this->rows('SELECT id FROM runtime.cache_flat_orders'), 'The first block built the order before it answered.');
        self::assertNotNull($first->afterAnswer, 'The first block left no build of the order for after its answer.');

        ($first->afterAnswer)();
        $built = $this->rows('SELECT id, built_at, total_files FROM runtime.cache_flat_orders');
        self::assertCount(1, $built, 'The work after the answer built the order.');

        $second = $this->state(self::SERIES, 'size', 'asc');
        $second->page = 2;
        $second->knownTotalRows = 6;
        $block = $repository->fetchRows($second, ['file.filename']);
        self::assertTrue($block->isSuccess(), $block->getMessage());
        self::assertSame(array_slice($this->fullOrder($second), 2, 2), array_map(static fn($row): int => $row->id, $block->getValue()['rows']));
        self::assertNull($second->afterAnswer, 'A later block leaves no work.');
        self::assertSame($built, $this->rows('SELECT id, built_at, total_files FROM runtime.cache_flat_orders'), 'The second block built the order again.');

        $again = $this->state(self::SERIES, 'size', 'asc');
        self::assertTrue($repository->fetchRows($again, ['file.filename'])->isSuccess());
        self::assertNull($again->afterAnswer, 'A first block that finds the order kept reads it and leaves no work.');
    }

    /** A later block that finds no order, such as one asked for before the first block's work ran, builds it before it answers. */
    public function testALaterBlockThatFindsNoOrderBuildsIt(): void
    {
        $second = $this->state(self::SERIES, 'size', 'asc');
        $second->page = 2;
        $second->knownTotalRows = 6;
        $block = $this->repository(new MediaTableQueryBuilder())->fetchRows($second, ['file.filename']);
        self::assertTrue($block->isSuccess(), $block->getMessage());

        self::assertSame(array_slice($this->fullOrder($second), 2, 2), array_map(static fn($row): int => $row->id, $block->getValue()['rows']));
        self::assertCount(1, $this->rows('SELECT id FROM runtime.cache_flat_orders'));
        self::assertNull($second->afterAnswer);
    }

    /**
     * A filter on a calculated field reads its rollup, which a request stores in runtime.db at the
     * change counts it read, so the Flat view's order reads the rollup and is kept on those counts,
     * where an order of the view's own query could not be kept at all. A write to a table the rollup
     * read moves a count, and the next block reads the view's new order.
     */
    public function testAnOrderThatReadsAStoredRollupIsKeptOnItsCounts(): void
    {
        $this->exec("UPDATE media_files SET edge_hash = x'aa', file_size = 50 WHERE id IN (100, 102)");
        $this->exec("UPDATE media_files SET edge_hash = x'bb', file_size = 60 WHERE id IN (103, 200)");
        $repository = $this->repository(new MediaTableQueryBuilder());
        $first = $this->state(self::DUPLICATES, 'size', 'asc');
        $page = $repository->fetchRows($first, ['file.filename']);
        self::assertTrue($page->isSuccess(), $page->getMessage());
        self::assertSame(4, $page->getValue()['total_files']);
        self::assertNotNull($first->afterAnswer, 'The first block left no build of the order for after its answer.');
        ($first->afterAnswer)();
        self::assertCount(1, $this->rows('SELECT id FROM runtime.cache_flat_orders'), 'The order that reads the rollup was not kept.');

        $second = $this->state(self::DUPLICATES, 'size', 'asc');
        $second->page = 2;
        $second->knownTotalRows = 4;
        $built = $this->rows('SELECT id, built_at FROM runtime.cache_flat_orders');
        self::assertSame([200, 103], $this->ids($repository, $second));
        self::assertSame($built, $this->rows('SELECT id, built_at FROM runtime.cache_flat_orders'), 'The second block built the order again.');
        // A file the view does not show takes the place of one in the kept order, so a block that
        // reads the order shows it, because a block reads its rows by id without the filter.
        $this->exec('UPDATE runtime.cache_flat_order_files SET file_id = 105 WHERE file_id = 200');
        self::assertSame([105, 103], $this->ids($repository, $second), 'The second block did not read the kept order.');

        $this->exec("UPDATE media_files SET edge_hash = x'aa', file_size = 50 WHERE id = 105");
        $third = $this->state(self::DUPLICATES, 'size', 'asc');
        $third->page = 2;
        $third->knownTotalRows = 5;
        self::assertSame([100, 200], $this->ids($repository, $third), 'The block read the order kept before the write.');
        $third->page = 3;
        self::assertSame([103], $this->ids($repository, $third));
    }

    /** @return list<int> */
    private function ids(MediaTableRepository $repository, MediaQueryState $state): array
    {
        $result = $repository->fetchRows($state, ['file.filename']);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return array_map(static fn($row): int => $row->id, $result->getValue()['rows']);
    }

    /** @param list<array<string, mixed>> $rules */
    private function state(array $rules, string $sort, string $dir): MediaQueryState
    {
        $state = MediaQueryState::folderViewDefault();
        $state->view = 'flat';
        $state->mode = 'virtual';
        $state->sort = $sort;
        $state->dir = $dir;
        $state->page = 1;
        $state->perPage = 2;
        $state->filterRules = $rules;

        return $state;
    }

    /** @return list<int> */
    private function fullOrder(MediaQueryState $state): array
    {
        $query = (new MediaTableQueryBuilder())->buildKeptOrderQuery($state);
        self::assertNotNull($query);

        return array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $this->rowsOf($query));
    }

    /**
     * Every file of the view, read from the kept order two at a time.
     *
     * @return list<int>
     */
    private function blocks(KeptFlatOrders $orders, MediaQueryState $state, ?int $total = null): array
    {
        $builder = new MediaTableQueryBuilder();
        $ids = [];
        for ($offset = 0; ; $offset += 2) {
            $block = $orders->block('view', static fn(bool $changedOnly): BuiltQuery => $builder->buildKeptOrderQuery($state, $changedOnly) ?? new BuiltQuery('', []), $offset, 2);
            self::assertNotNull($block);
            if ($total !== null) {
                self::assertSame($total, $block['total_files']);
            }
            if ($block['ids'] === []) {
                return $ids;
            }
            array_push($ids, ...$block['ids']);
        }
    }

    /** @return list<array<string, mixed>> */
    private function rowsOf(BuiltQuery $query): array
    {
        $statement = $this->db->prepare($query->sql);
        self::assertNotFalse($statement, $this->db->lastErrorMsg());
        foreach ($query->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    private function keptOrders(?ConnectionChangeProbe $probe = null): KeptFlatOrders
    {
        $results = new ResultHandler($this->logger);
        $probe ??= new ConnectionChangeProbe($this->main, $this->factory, $this->logger, $results);
        $writers = self::createStub(RunningWriters::class);
        $views = new KeptFolderViews($this->main, $this->factory, $this->logger, $results, $probe, $writers, new SystemMonotonicClock(), new FolderCountLock(sys_get_temp_dir()));

        return new KeptFlatOrders($this->main, $this->factory, $this->logger, $results, $probe, $views, new SystemMonotonicClock(), new FolderCountLock(sys_get_temp_dir()));
    }

    private function repository(MediaTableQueryBuilder $builder): MediaTableRepository
    {
        $results = new ResultHandler($this->logger);
        $probe = new ConnectionChangeProbe($this->main, $this->factory, $this->logger, $results);

        return new MediaTableRepository(
            new SystemMonotonicClock(),
            $this->main,
            $this->logger,
            $builder,
            $this->factory,
            RowHydratorFactory::withoutDiskCheck(),
            self::createStub(FolderInterleavedPaginator::class),
            new CalculatedRollupMaterializer(new SystemMonotonicClock(), $this->main, $this->factory, $this->logger, $results, $builder, $probe, \Tests\Support\Web\SharedQuerySetsFixture::store($this->main, $this->logger)),
            self::createStub(FilterSetMaterializer::class),
            self::createStub(AdditionalFilesMaterializer::class),
            new MissingCountCache(),
            $results,
            new TransientCountMemo($probe),
            self::createStub(\App\Web\Repositories\SearchFileEstimate::class),
            keptFlatOrders: $this->keptOrders($probe),
        );
    }
}
