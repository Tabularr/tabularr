<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Query;

use App\Core\Database\SqliteResultSet;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\MediaServer\MediaServerService;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\TitleDetailFields;
use App\MetadataProvider\Details\LinkSite;
use App\MetadataProvider\EpisodeMap\EpisodeMapTitles;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\MetadataProviderDetailFields;
use App\Web\Models\MediaQueryState;
use App\Web\Query\AdditionalFilesMaterializer;
use App\Web\Query\CalculatedRollupMaterializer;
use App\Web\Query\FilterSetMaterializer;
use App\Web\Query\FlatSortPlanBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Repositories\FolderInterleavedPaginator;
use App\Web\Repositories\MediaTableRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;
use Tests\Support\Web\MissingCountCache;
use Tests\Support\Web\RowHydratorFactory;
use Tests\Unit\Web\Query\FlatSortPlanBuilderTest;

/** Compares source grain pagination with the ordinary sort over migrated library rows. */
final class FlatSortPlanOrderingTest extends TestCase
{
    use CreatesMigratedJobDatabase;

    protected function setUp(): void
    {
        $this->createJobDatabase();
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /** Every accepted key orders real rows in both directions and across page boundaries. */
    #[DataProvider('orderingProvider')]
    public function testSourcePlanOrdersRows(string $sort, string $direction, bool $materialized, bool $emptyText = false): void
    {
        $this->seedLibrary();
        $this->seedSortValues($sort, $emptyText);
        $state = FlatSortPlanBuilderTest::state($sort, $direction);
        $builder = new MediaTableQueryBuilder();
        $rollups = $this->rollups($builder);
        if ($materialized) {
            $rollups->materializeForRequest($state, []);
        }
        $repository = $this->repository($builder, $rollups);
        try {
            $ordered = $builder->buildOrderedIdsQuery($state);
            $expected = match ($emptyText ? '' : $sort . ' ' . $direction) {
                'title asc' => [61, 41, 51, 21, 31, 12, 11],
                'title desc' => [11, 12, 31, 21, 51, 41, 61],
                'title.release_year asc' => [21, 51, 31, 12, 11, 61, 41],
                'title.release_year desc' => [11, 12, 31, 51, 21, 41, 61],
                // An entry's release date sorts as the day's text, so a 1960 day sorts first
                // rather than below the others as a negative epoch, and the empty rows follow.
                'entry.release_date asc' => [21, 31, 12, 11, 61, 51, 41],
                'entry.release_date desc' => [11, 12, 31, 21, 41, 51, 61],
                'general.overall_bit_rate asc' => [12, 41, 51, 21, 11, 61, 31],
                'general.overall_bit_rate desc' => [11, 21, 51, 41, 12, 31, 61],
                'calc_title.total_file_size asc' => [61, 41, 21, 51, 31, 12, 11],
                'calc_title.total_file_size desc' => [11, 12, 31, 51, 21, 41, 61],
                'entry.volume_plus_entry asc' => [61, 41, 51, 21, 12, 11, 31],
                'entry.volume_plus_entry desc' => [31, 11, 12, 21, 51, 41, 61],
                default => $this->ids($ordered->sql, $ordered->bindings),
            };
            self::assertCount(7, $expected);
            $actual = [];
            $select = new ReflectionMethod($repository, 'selectFlatSortedPageIds');
            for ($page = 1; $page <= 5; $page++) {
                $state->page = $page;
                $ids = $select->invoke($repository, $state);
                if (!is_array($ids)) {
                    self::fail('The source plan fails to execute for ' . $sort . ': ' . json_encode($this->logger->entries));
                }
                self::assertSame(array_slice($expected, $state->offset(), $state->perPage), $ids, $sort . ' ' . $direction . ' page ' . $page);
                $actual = array_merge($actual, $ids);
            }
            self::assertSame($expected, $actual, $sort . ' ' . $direction);
            self::assertCount(7, array_unique($actual));
            self::assertSame($expected, $this->listed($repository, $state), $sort . ' ' . $direction . ' listed');
        } finally {
            $rollups->cleanup();
            $this->db->exec('DROP TABLE IF EXISTS temp.tbr_flat_sort_keys');
        }
    }

    /** Episode 1001 follows episode 1000 of its season, and the next season follows both. */
    public function testAnEpisodePast999SortsInsideItsSeason(): void
    {
        $this->seedLibrary();
        foreach ([1 => [1, 1001], 2 => [1, 1000], 3 => [2, 1], 4 => [1, 999], 5 => [1, 2]] as $id => [$season, $episode]) {
            $this->db->exec("UPDATE media_volumes SET number = {$season} WHERE id = {$id}");
            $this->db->exec("UPDATE media_entries SET number = {$episode} WHERE id = {$id}");
        }
        $builder = new MediaTableQueryBuilder();
        $repository = $this->repository($builder);
        $state = FlatSortPlanBuilderTest::state('entry.volume_plus_entry', 'asc');

        // Files 11 and 12 share an item, and file 61 has none.
        self::assertSame([61, 51, 41, 21, 12, 11, 31], $this->listed($repository, $state));
        $ordered = $builder->buildOrderedIdsQuery($state);
        self::assertSame([61, 51, 41, 21, 12, 11, 31], $this->ids($ordered->sql, $ordered->bindings));
    }

    /**
     * A title with no year sorts after every title with one in both directions, and a year of 0
     * is a value that sorts between -2 and 10, where it used to tie with the empty ones.
     */
    public function testAnEmptyNumberSortsLastInBothDirectionsAndZeroIsAValue(): void
    {
        $this->seedLibrary();
        $this->seedSortValues('title.release_year', false);

        // Titles 1 and 3 hold 10, title 2 holds -2, title 5 holds 0, and title 4 and file 61 hold none.
        $this->assertOrders('title.release_year', 'asc', [21, 51, 31, 12, 11, 61, 41]);
        $this->assertOrders('title.release_year', 'desc', [11, 12, 31, 51, 21, 41, 61]);
    }

    /**
     * File 71 holds an episode of its own and the one files 11 and 12 hold, so it counts three files, and
     * it sorts by that count and not by the one file of its first episode.
     */
    public function testAFileOfTwoEpisodesSortsByTheFilesOfBoth(): void
    {
        $this->seedLibrary();
        $this->insert('media_entry_items', ['media_item_id' => 11, 'media_title_id' => 1, 'media_entry_id' => 11]);
        $this->insert('media_entry_items', ['media_item_id' => 11, 'media_title_id' => 1, 'media_entry_id' => 1, 'position' => 2]);
        $this->seedFile(71, 11, 10);

        $this->assertOrders('calc_entry.media_file_count', 'asc', [61, 51, 41, 31, 21, 71, 12, 11]);
        $this->assertOrders('calc_entry.media_file_count', 'desc', [11, 12, 71, 21, 31, 41, 51, 61]);
    }

    /**
     * A coded column sorts by the name a person reads in its cells, so Series Type puts
     * Documentary before Miniseries before Scripted, which their codes 2, 4, and 1 do not.
     */
    public function testACodedColumnSortsByTheNamesAPersonReads(): void
    {
        $this->seedLibrary();
        foreach ([1 => 1, 2 => 2, 3 => 5, 4 => null, 5 => 4] as $title => $code) {
            $this->seedProviderValue('themoviedb', 'title', 'metadataprovider_titles', 'series_kind', $title, $code, true);
        }

        // Scripted (1) is title 1, Documentary (2) title 2, Talk Show (5) title 3, and Miniseries (4) title 5.
        $this->assertOrders('themoviedb_title.series_kind', 'asc', [21, 51, 12, 11, 31, 61, 41]);
        $this->assertOrders('themoviedb_title.series_kind', 'desc', [31, 11, 12, 51, 21, 41, 61]);
    }

    /**
     * The ordinary sort, the source plan's pages, and the whole table's list all read `$expected`.
     *
     * @param list<int> $expected
     */
    private function assertOrders(string $sort, string $direction, array $expected): void
    {
        $state = FlatSortPlanBuilderTest::state($sort, $direction);
        $builder = new MediaTableQueryBuilder();
        $repository = $this->repository($builder);
        $ordered = $builder->buildOrderedIdsQuery($state);
        self::assertSame($expected, $this->ids($ordered->sql, $ordered->bindings), $sort . ' ' . $direction . ' ordinary');
        $paged = [];
        $select = new ReflectionMethod($repository, 'selectFlatSortedPageIds');
        for ($page = 1; $page <= 5; $page++) {
            $state->page = $page;
            $ids = $select->invoke($repository, $state);
            self::assertIsArray($ids, $sort . ' has a source plan');
            $paged = array_merge($paged, $ids);
        }
        self::assertSame($expected, $paged, $sort . ' ' . $direction . ' paged');
        $state->page = 1;
        self::assertSame($expected, $this->listed($repository, $state), $sort . ' ' . $direction . ' listed');
    }

    /**
     * A sort by a file's own number on the whole table sorts the keys before it reads their files,
     * so a page reads the files of its own rows and of the deleted files' room, where it read a
     * file for every key, which on a large library took as long as the sort. The page holds the
     * rows of the ordinary sort, and a key whose file is gone without a deleted row, which leaves
     * the room short, reads every file again.
     */
    public function testASortByAFilesOwnNumberReadsTheFilesOfThePageAlone(): void
    {
        $this->seedLibrary();
        for ($id = 1000; $id < 1300; $id++) {
            $this->seedFile($id, null, $id, $id >= 1295 ? '2026-10-01 00:00:00' : null);
        }
        // Every file the statements read passes through the view, which counts it.
        $read = 0;
        $this->db->createFunction('file_read', static function () use (&$read): int {
            $read++;
            return 1;
        }, 1);
        $builder = new MediaTableQueryBuilder();
        $repository = $this->repository($builder);
        $select = new ReflectionMethod($repository, 'selectFlatSortedPageIds');
        $this->db->exec('CREATE TEMP VIEW media_files AS SELECT * FROM main.media_files WHERE file_read(id)');
        try {
            foreach (['asc', 'desc'] as $direction) {
                $state = FlatSortPlanBuilderTest::state('general.overall_bit_rate', $direction);
                $state->perPage = 2;
                $this->db->exec('DROP VIEW temp.media_files');
                $ordered = $builder->buildOrderedIdsQuery($state);
                $expected = array_slice($this->ids($ordered->sql, $ordered->bindings), 0, 2);
                $this->db->exec('CREATE TEMP VIEW media_files AS SELECT * FROM main.media_files WHERE file_read(id)');
                $read = 0;

                self::assertSame($expected, $select->invoke($repository, $state), $direction);
                // The two rows of the page, the room of the six deleted files, and the deleted files the count reads.
                self::assertLessThanOrEqual(2 + 6 + 6, $read, $direction . ' reads the files of its page alone');
            }

            // A key whose file is gone takes the room of a file, so the page reads every file again.
            $this->db->exec('PRAGMA foreign_keys = OFF');
            $this->insert('mediainfo_general_tracks', ['media_file_id' => 5000, 'overall_bit_rate' => 999999999]);
            $this->db->exec('PRAGMA foreign_keys = ON');
            $state = FlatSortPlanBuilderTest::state('general.overall_bit_rate', 'desc');
            $state->perPage = 2;
            self::assertSame([1294, 1293], $select->invoke($repository, $state));
        } finally {
            $this->db->exec('DROP VIEW IF EXISTS temp.media_files');
        }
    }

    /**
     * The first rows of a sort ask for the key a file with no source row sorts by, and that reads no
     * row of any table, whatever the sort. The plan does not show it, because SQLite names a table it never
     * opens, so every row read passes through a view that counts it.
     */
    public function testTheKeyOfAFileWithNoSourceRowReadsNoRow(): void
    {
        $this->seedLibrary();
        $read = 0;
        $this->db->createFunction('row_read', static function () use (&$read): int {
            $read++;
            return 1;
        }, 0);
        $tables = ['media_titles', 'media_title_people', 'media_volumes', 'media_entries', 'media_entry_items', 'media_items', 'media_files', 'mediaserver_titles', 'mediaserver_volumes', 'mediaserver_entries'];
        $plans = [];
        foreach (['plex_entry.title', 'jellyfin_volume.title', 'title.release_date', 'calc_title.people_count', 'calc_title.file_count', 'calc_entry.file_count'] as $sort) {
            $plan = FlatSortPlanBuilder::buildFlatSortPlan(FlatSortPlanBuilderTest::state($sort, 'asc'));
            self::assertNotNull($plan, $sort);
            $plans[$sort] = $plan->noSourceSql;
        }
        $keys = [];
        try {
            foreach ($tables as $table) {
                self::assertTrue($this->db->exec("CREATE TEMP VIEW $table AS SELECT * FROM main.$table WHERE row_read()"), $this->db->lastErrorMsg());
            }
            self::assertGreaterThan(0, Cast::toInt($this->db->querySingle('SELECT COUNT(*) FROM media_titles')));
            self::assertGreaterThan(0, $read, 'A read of a table is counted.');
            foreach ($plans as $sort => $sql) {
                $read = 0;
                $keys[$sort] = $this->db->querySingle($sql);
                self::assertSame(0, $read, $sort . ' reads no row');
            }
        } finally {
            foreach ($tables as $table) {
                $this->db->exec("DROP VIEW IF EXISTS temp.$table");
            }
        }
        self::assertSame(['plex_entry.title' => null, 'jellyfin_volume.title' => null, 'title.release_date' => null, 'calc_title.people_count' => 0, 'calc_title.file_count' => 0, 'calc_entry.file_count' => 0], $keys);
    }

    /** A list of the whole table holds the order of the ordinary sort, for the keys no source plan serves. */
    public function testAListOrdersRowsByEveryOtherKey(): void
    {
        $this->seedLibrary();
        foreach ([11 => [480, 2, 90], 12 => [2160, 6, 0], 21 => [1080, 2, 12], 31 => [480, 8, 45], 51 => [720, 1, 90]] as $id => [$height, $channels, $seconds]) {
            $this->insert('mediainfo_video_tracks', ['media_file_id' => $id, 'stream_order' => 0, 'height' => $height, 'width' => $height * 2, 'bit_depth' => $channels]);
            $this->insert('mediainfo_audio_tracks', ['media_file_id' => $id, 'stream_order' => 1, 'channels' => $channels]);
            $this->db->exec('UPDATE mediainfo_general_tracks SET duration = ' . $seconds . ' WHERE media_file_id = ' . $id);
        }
        $builder = new MediaTableQueryBuilder();
        $repository = $this->repository($builder);
        $orders = [];
        $keys = ['size', 'filename', 'duration', 'created_at', 'no.such_key'];
        foreach (MediaColumnReferenceCatalog::columns() as $column) {
            $keys[] = Cast::toString($column['sort_key'] ?? '');
        }
        $compared = 0;
        foreach (array_unique($keys) as $sort) {
            $state = FlatSortPlanBuilderTest::state($sort, 'asc');
            if (FlatSortPlanBuilder::buildFlatSortPlan($state) !== null) {
                continue;
            }
            $state->dir = $compared % 2 === 0 ? 'asc' : 'desc';
            $state->naturalSort = $compared % 3 === 0;
            $ordered = $builder->buildOrderedIdsQuery($state);
            $listed = $this->listed($repository, $state);
            self::assertSame($this->ids($ordered->sql, $ordered->bindings), $listed, $sort . ' ' . $state->dir);
            $orders[implode(' ', $listed)] = true;
            $compared++;
        }
        self::assertGreaterThan(50, $compared);
        self::assertGreaterThan(8, count($orders), 'the rows tell the keys apart');
    }

    /**
     * The list's file ids, in its order, read a few at a time.
     *
     * @return list<int>
     */
    private function listed(MediaTableRepository $repository, MediaQueryState $state): array
    {
        $opened = $repository->openRowList($state);
        self::assertTrue($opened->isSuccess(), $opened->getMessage());
        $ids = [];
        do {
            $block = $repository->rowListIds(count($ids), 3);
            self::assertTrue($block->isSuccess(), $block->getMessage());
            array_push($ids, ...$block->getValue());
        } while ($block->getValue() !== []);
        $repository->closeRowList();
        self::assertSame($opened->getValue(), count($ids));

        return $ids;
    }

    private function rollups(MediaTableQueryBuilder $builder): CalculatedRollupMaterializer
    {
        return new CalculatedRollupMaterializer(new \App\Core\Utils\SystemMonotonicClock(), $this->library, new SqliteRunnerFactory(), $this->logger, self::createStub(ResultHandler::class), $builder, new \App\Core\Database\Changes\ConnectionChangeProbe($this->library, new SqliteRunnerFactory(), $this->logger, new ResultHandler($this->logger)), \Tests\Support\Web\SharedQuerySetsFixture::store($this->library, $this->logger));
    }

    private function repository(MediaTableQueryBuilder $builder, ?CalculatedRollupMaterializer $rollups = null): MediaTableRepository
    {
        return new MediaTableRepository(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->library,
            $this->logger,
            $builder,
            new SqliteRunnerFactory(),
            RowHydratorFactory::withoutDiskCheck(),
            self::createStub(FolderInterleavedPaginator::class),
            $rollups ?? $this->rollups($builder),
            self::createStub(FilterSetMaterializer::class),
            self::createStub(AdditionalFilesMaterializer::class),
            new MissingCountCache(),
            self::createStub(ResultHandler::class),
            new \App\Web\Query\TransientCountMemo(new \App\Core\Database\Changes\ConnectionChangeProbe($this->library, new SqliteRunnerFactory(), $this->logger, new ResultHandler($this->logger))),
            self::createStub(\App\Web\Repositories\SearchFileEstimate::class),
            3,
        );
    }

    /** @return iterable<string, array{string, string, bool, bool}> */
    public static function orderingProvider(): iterable
    {
        foreach (FlatSortPlanBuilderTest::sortProvider() as $name => [$sort, $direction, $contract]) {
            if ($contract === null) {
                continue;
            }
            yield $name => [$sort, $direction, false, false];
            $type = Cast::toString(((array) (\App\Web\Query\MediaTableOrdering::resolveSortColumnMeta($sort)['display'] ?? []))['type'] ?? 'text');
            if (!FlatSortPlanBuilderTest::sortsAsNumber($type)) {
                yield $name . ' blanks' => [$sort, $direction, false, true];
            }
            if (str_starts_with($sort, 'calc_')) {
                yield $name . ' materialized' => [$sort, $direction, true, false];
            }
        }
    }

    /** Seeds ties, absent metadata, a loose file, a deleted file and unequal rollup populations. */
    private function seedLibrary(): void
    {
        foreach ([1 => 'Beta', 2 => 'alpha', 3 => 'BETA', 4 => null, 5 => ''] as $id => $title) {
            $this->insert('media_titles', ['id' => $id, 'title' => $title, 'title_path' => '/Title' . $id]);
            $this->insert('media_title_details', ['media_title_id' => $id, 'genres_json' => $id === 4 ? null : json_encode(array_fill(0, $id % 3, 'Drama'))]);
            $this->insert('media_volumes', ['id' => $id, 'media_title_id' => $id, 'number' => [1 => 10, 2 => 2, 3 => 10, 4 => null, 5 => 0][$id]]);
            $this->insert('media_entries', ['id' => $id, 'media_title_id' => $id, 'media_volume_id' => $id, 'number' => $id]);
            $this->insert('media_items', ['id' => $id * 10, 'media_title_id' => $id]);
            $this->insert('media_entry_items', ['media_item_id' => $id * 10, 'media_title_id' => $id, 'media_entry_id' => $id]);
            $this->seedFile($id * 10 + 1, $id * 10, $id === 2 ? 2 : ($id === 4 ? 0 : 10));
            if ($id < 4) {
                $this->insert('media_entries', ['id' => $id + 10, 'media_title_id' => $id, 'media_volume_id' => $id, 'number' => $id + 10]);
                $this->insert('media_volumes', ['id' => $id + 10, 'media_title_id' => $id, 'number' => $id + 10]);
                $this->insert('media_items', ['id' => $id * 10 + 1, 'media_title_id' => $id]);
            }
        }
        $this->seedFile(12, 10, 10);
        $this->seedFile(61, null, 0);
        $this->seedFile(99, 10, 99999, '2026-10-01 00:00:00');
    }

    private function seedFile(int $id, ?int $itemId, int $size, ?string $deleted = null): void
    {
        $this->insert('media_files', [
            'id' => $id, 'media_item_id' => $itemId, 'file_path' => '/Title' . ($itemId ?? 0) . '/' . $id . '.mkv',
            'filename' => $id . '.mkv', 'file_extension' => $id === 21 ? 'mp4' : 'mkv',
            'file_size' => $size, 'file_mtime' => 1, 'deleted_at' => $deleted,
        ]);
        if ($id !== 41 && $id !== 61) {
            $this->insert('mediainfo_general_tracks', ['media_file_id' => $id, 'duration' => $size / 2, 'overall_bit_rate' => $size * 100]);
            $this->insert('mediainfo_audio_tracks', ['media_file_id' => $id, 'language' => $id === 21 ? 'ja' : 'en']);
            $this->insert('mediainfo_video_tracks', ['media_file_id' => $id, 'width' => $id === 21 ? 1280 : 1920, 'height' => $id === 21 ? 720 : 1080]);
        }
    }

    /** Writes varied values to the physical owner of the requested field. */
    private function seedSortValues(string $sort, bool $emptyText): void
    {
        $meta = \App\Web\Query\MediaTableOrdering::resolveSortColumnMeta($sort);
        if ($meta === null) {
            self::fail('The fixture requires catalog metadata for ' . $sort);
        }
        $key = Cast::toString($meta['key'] ?? '');
        [$group, $field] = explode('.', $key, 2);
        if ($sort === 'title' || str_starts_with($group, 'calc_')) {
            return;
        }
        $table = TitleDetailFields::tableFor($group, $field) ?? (MediaColumnReferenceCatalog::groupTables()[$group] ?? '');
        $column = MediaColumnReferenceCatalog::physicalColumn($group, $field);
        $type = Cast::toString(((array) ($meta['display'] ?? []))['type'] ?? 'text');
        $grain = FlatSortPlanBuilderTest::contract($sort, $group, $type)[0] ?? '';
        $numeric = $sort !== 'title' && FlatSortPlanBuilderTest::sortsAsNumber($type);
        $service = str_contains($group, '_') ? explode('_', $group, 2)[0] : '';
        $server = MediaServerService::tryFrom($service) !== null;
        $ids = $grain === 'file' ? [11, 12, 21, 31, 41, 51] : [1, 2, 3, 4, 5];
        foreach ($ids as $index => $id) {
            $value = $numeric ? [10, -2, 10, null, 0, 10][$index] : ['Beta', 'alpha', 'BETA', 'Gamma', 'delta', 'Beta'][$index];
            if ($emptyText) {
                $value = ['Beta', 'alpha', 'BETA', null, '', 'Beta'][$index];
            }
            // Title paths are unique and required, so the loose file supplies the absent path.
            if ($emptyText && $sort === 'title.title_path' && $id === 5) {
                continue;
            }
            if (in_array($field, ['actors', 'directors', 'writers', 'producers'], true)) {
                if ($value === null) {
                    continue;
                }
                $this->insert('people', ['id' => $id, 'name' => $value]);
                $this->insert('media_title_people', ['media_title_id' => $id, 'person_id' => $id, 'role_kind' => substr($field, 0, -1)]);
                continue;
            }
            // A names column reads media_title_names rows of the winning connection, and the
            // competing connection holds names that would sort differently.
            $nameKind = $group === 'mediamanager_title' ? (MediaColumnReferenceCatalog::TITLE_NAME_FIELD_KINDS[$field] ?? null) : null;
            if ($nameKind !== null) {
                foreach ([4 => $value, 14 => ['alpha', 'Zeta', 'delta', 'Gamma', 'Beta', 'Other'][$index]] as $connection => $name) {
                    $this->insert('connections', ['id' => $connection, 'config_key' => 'fixture' . $connection], true);
                    $this->insert('mediamanager_titles', ['media_title_id' => $id, 'connection_id' => $connection, 'service' => 'sonarr'], true);
                    if ($name !== null && $name !== '') {
                        $this->insert('media_title_names', ['media_title_id' => $id, 'connection_id' => $connection, 'kind' => $nameKind, 'name' => $name, 'name_normalized' => strtolower(Cast::toString($name))]);
                    }
                }
                continue;
            }
            if ($sort === 'entry.release_date') {
                $value = ['2020-01-01', '1960-01-01', '2020-01-01', null, null, null][$index];
            }
            if ($sort === 'title.next_episode_fit') {
                // The column holds one of its three values or none.
                $value = ['same', 'missing', 'same', null, 'other', null][$index];
            }
            $provider = MetadataProviderColumnGroups::parse($group);
            if ($provider !== null && MetadataProviderDetailFields::isListField($group, $field)) {
                $this->seedProviderDetailValue($provider['type'], $field, $id, $value);
                continue;
            }
            if ($provider !== null) {
                $this->seedProviderValue($provider['type'], $provider['grain'], $table, $column, $id, $value, $numeric);
                continue;
            }
            if ($table === 'nfo_volumes') {
                $this->seedNfoSeason($column, $id, $value);
                continue;
            }
            $row = [];
            $identity = match ($grain) {
                'file' => ['media_file_id' => $id],
                'title' => ['media_title_id' => $id],
                'volume' => ['media_volume_id' => $id],
                default => ['media_entry_id' => $id],
            };
            if ($server || str_starts_with($group, 'mediamanager_')) {
                // A media server type beyond the three takes an id no other row uses.
                $connection = $server ? ['plex' => 1, 'jellyfin' => 2, 'emby' => 3][$service] ?? 20 : 4;
                $this->insert('connections', ['id' => $connection, 'config_key' => 'fixture' . $connection], true);
                $row = $identity + ['connection_id' => $connection, 'service' => $server ? $service : 'sonarr'];
                if ($group === 'mediamanager_file') {
                    $row['remote_file_id'] = (string) $id;
                }
                if ($server) {
                    $row['remote_id'] = (string) $id;
                    $row['remote_library_id'] = (string) $id;
                    $this->insert('mediaserver_libraries', ['connection_id' => $connection, 'service' => $service, 'remote_library_id' => (string) $id, 'title' => $value]);
                }
            } elseif (in_array($table, ['nfo_titles', 'nfo_entries'], true)) {
                $this->insert('nfo_files', ['id' => $id, 'file_path' => '/Title' . $id . '/' . $id . '.nfo', 'role_kind' => $grain === 'title' ? 'movie' : 'episode']);
                $row = $identity + ['nfo_file_id' => $id, 'is_winner' => 1];
                if ($column === 'id_conflict') {
                    // The NFO file's ID conflict is a row of its own, whose connection is 0.
                    $this->upsert($table, $row, $identity);
                    if ($value !== null && Cast::toInt($value) > 0) {
                        $this->insert('media_title_id_conflicts', ['media_title_id' => $id, 'connection_id' => 0], true);
                    }
                    continue;
                }
            } elseif (!in_array($table, ['media_titles', 'media_entries', 'media_volumes'], true)) {
                $row = $identity;
            }
            if (!in_array($field, ['actors', 'directors', 'writers', 'producers', 'volume_plus_entry', 'library_title'], true)) {
                if ($server && $field === 'remote_id' && !$emptyText) {
                    $value = (string) ($id === 2 ? 2 : $id * 10);
                }
                if (str_ends_with($column, '_json') && $value !== null) {
                    $value = json_encode($value === '' ? [] : [$value]);
                }
                $info = $this->query('PRAGMA table_info("' . $table . '")');
                while (($definition = $info->fetchArray(SQLITE3_ASSOC)) !== false) {
                    if ($definition['name'] === $column && $definition['notnull'] && $value === null) {
                        $value = $numeric ? 0 : '';
                    }
                }
                $info->finalize();
                $row[$column] = $value;
            }
            if ($row !== []) {
                $this->upsert($table, $row, $identity);
                if (in_array($group, ['mediamanager_title', 'mediamanager_volume', 'mediamanager_entry'], true)) {
                    $this->insert('connections', ['id' => 14, 'config_key' => 'competing'], true);
                    $row['connection_id'] = 14;
                    $row[$column] = $numeric ? [20, 30, 10, 40, 50, 60][$index] : ['alpha', 'Zeta', 'delta', 'Gamma', 'Beta', 'Other'][$index];
                    if (str_ends_with($column, '_json')) {
                        $row[$column] = json_encode([$row[$column]]);
                    }
                    $this->insert($table, $row);
                }
            }
        }
    }

    /**
     * Writes a metadata provider row holding `$value` for title, volume or entry `$id`. A
     * provider's season joins by its number and its episode through the episode map, and a sorted
     * season number moves the library's own number with it.
     */
    /**
     * Writes a Details column's value as the start of its one item, so the items sort as the
     * values do: a release's date, a trailer's or an award's name, a work's kind, a name, a
     * person, or a link. An empty value writes no item, which the column shows as empty.
     */
    private function seedProviderDetailValue(string $type, string $field, int $id, string|int|null $value): void
    {
        $this->insert('connections', ['id' => 30, 'config_key' => 'fixture30'], true);
        $this->insert('metadataprovider_titles', ['media_title_id' => $id, 'connection_id' => 30, 'service' => $type, 'provider_id' => (string) $id, 'match_kind' => 'source_id'], true);
        $text = Cast::toString($value);
        if ($value === null || $text === '') {
            return;
        }
        $row = $this->ids('SELECT id FROM metadataprovider_titles WHERE media_title_id = :fixture_id AND connection_id = 30', [':fixture_id' => [$id, SQLITE3_INTEGER]])[0] ?? 0;
        $linked = [
            'keywords'  => ['metadataprovider_keywords', ['service' => $type, 'provider_keyword_id' => (string) $id, 'name' => $text], 'metadataprovider_title_keywords', 'keyword_id'],
            'companies' => ['metadataprovider_companies', ['service' => $type, 'provider_company_id' => (string) $id, 'name' => $text], 'metadataprovider_title_companies', 'company_id'],
            'ratings'   => ['metadataprovider_ratings', ['country' => 'US', 'rating' => $text, 'description' => (string) $id, 'label' => $text], 'metadataprovider_title_ratings', 'rating_id'],
            'lists'     => ['metadataprovider_lists', ['service' => $type, 'provider_list_id' => (string) $id, 'name' => $text], 'metadataprovider_title_lists', 'list_id'],
        ][$field] ?? null;
        if ($linked !== null) {
            [$lookup, $values, $link, $key] = $linked;
            $this->insert($lookup, ['id' => $id] + $values);
            $this->insert($link, ['media_title_id' => $id, 'connection_id' => 30, $key => $id] + ($field === 'ratings' ? [] : ['position' => 0]) + ($field === 'companies' ? ['role' => 'production'] : []));

            return;
        }
        if (LinkSite::tryFrom($field) !== null) {
            $this->insert('metadataprovider_links', ['provider_title_id' => $row, $field => $text]);

            return;
        }
        $role = ['creators' => 'creator', 'showrunners' => 'showrunner', 'executive_producers' => 'executive_producer', 'hosts' => 'host'][$field] ?? null;
        if ($role !== null) {
            $this->insert('people', ['id' => $id, 'name' => $text], true);
            $this->insert('media_title_people', ['media_title_id' => $id, 'person_id' => $id, 'role_kind' => $role, 'provider_connection_id' => 30]);

            return;
        }
        match ($field) {
            'releases' => $this->insert('metadataprovider_releases', ['provider_title_id' => $row, 'position' => 0, 'country' => '', 'release_date' => $text]),
            'trailers' => $this->insert('metadataprovider_trailers', ['provider_title_id' => $row, 'position' => 0, 'name' => $text, 'url' => 'https://example.com/t']),
            'awards' => $this->insert('metadataprovider_awards', ['provider_title_id' => $row, 'position' => 0, 'name' => $text, 'won' => 1]),
            'based_on' => $this->insert('metadataprovider_inspirations', ['provider_title_id' => $row, 'position' => 0, 'kind' => $text]),
            default => $this->insert('media_title_names', ['media_title_id' => $id, 'connection_id' => 30, 'kind' => 'alternate', 'name' => $text, 'name_normalized' => strtolower($text)]),
        };
    }

    private function seedProviderValue(string $type, string $grain, string $table, string $column, int $id, string|int|null $value, bool $numeric): void
    {
        // A field of the episode map's row lives in its own table, keyed by the provider row.
        $mapped = $grain === 'title' && EpisodeMapTitles::holds($column);
        if ($mapped) {
            $table = EpisodeMapTitles::TABLE;
        }
        $this->insert('connections', ['id' => 30, 'config_key' => 'fixture30'], true);
        if ($column === 'match_kind') {
            $value = ['Beta' => 'search', 'BETA' => 'search', 'alpha' => 'converted_id', 'Gamma' => 'user', 'delta' => 'folder_id'][Cast::toString($value)] ?? 'source_id';
        }
        if (str_ends_with($column, '_json') && $value !== null) {
            $value = json_encode($value === '' ? [] : [$value]);
        }
        if ($value !== null && $this->holdsAFlag($table, $column)) {
            $value = Cast::toInt($value) > 0 ? 1 : 0;
        }
        $info = $this->query('PRAGMA table_info("' . $table . '")');
        while (($definition = $info->fetchArray(SQLITE3_ASSOC)) !== false) {
            if ($definition['name'] === $column && $definition['notnull'] && $value === null) {
                $value = $numeric ? 0 : '';
            }
        }
        $info->finalize();
        $title = ['media_title_id' => $id, 'connection_id' => 30, 'service' => $type, 'provider_id' => (string) $id, 'match_kind' => 'source_id',
            'episode_order' => 'aired', 'episodes_fetched_at' => '2026-10-01 00:00:00'];
        if ($grain === 'title' && $column === 'id_conflict') {
            // The provider row's ID conflict is a row of its own, keyed by the title and the connection.
            $this->insert('metadataprovider_titles', $title, true);
            if ($value !== null && Cast::toInt($value) > 0) {
                $this->insert('media_title_id_conflicts', ['media_title_id' => $id, 'connection_id' => 30], true);
            }
            return;
        }
        if ($mapped) {
            $this->insert('metadataprovider_titles', $title, true);
            $row = $this->ids('SELECT id FROM metadataprovider_titles WHERE media_title_id = :fixture_id AND connection_id = 30', [':fixture_id' => [$id, SQLITE3_INTEGER]])[0] ?? 0;
            $this->insert($table, [$column => $value, 'provider_title_id' => $row]);
            return;
        }
        if ($grain === 'title') {
            $this->insert($table, [$column => $value] + $title);
            return;
        }
        $this->insert('metadataprovider_titles', $title, true);
        if ($grain === 'match') {
            if ($column === 'state') {
                $value = ['Beta' => 'review', 'BETA' => 'review', 'alpha' => 'none', 'Gamma' => 'sure', 'delta' => 'person'][Cast::toString($value)] ?? 'none';
            }
            $this->insert($table, [$column => $value] + ['media_entry_id' => $id, 'service' => $type, 'state' => 'sure']);
            return;
        }
        $volumeNumber = [1 => 10, 2 => 2, 3 => 10, 4 => null, 5 => 0][$id];
        $library = match ($column) {
            'season_number' => ['media_volumes', 'number', $id],
            default => null,
        };
        if ($library !== null && ($value !== null || $column === 'season_number')) {
            $statement = $this->prepare('UPDATE "' . $library[0] . '" SET "' . $library[1] . '" = :value WHERE id = :id');
            $statement->bindValue(':value', $value, $value === null ? SQLITE3_NULL : SQLITE3_INTEGER);
            $statement->bindValue(':id', $library[2], SQLITE3_INTEGER);
            $this->execute($statement)->finalize();
            $statement->close();
            if ($column === 'season_number') {
                $volumeNumber = $value === null ? null : Cast::toInt($value);
            }
        }
        if ($volumeNumber === null) {
            return;
        }
        $row = ['media_title_id' => $id, 'connection_id' => 30, 'service' => $type, 'season_number' => $volumeNumber];
        if ($grain === 'entry') {
            $row += ['episode_number' => $id, 'provider_id' => 'e' . $id];
            $this->insert('metadataprovider_entry_matches', ['media_entry_id' => $id, 'service' => $type, 'state' => 'sure', 'provider_id' => Cast::toString($column === 'provider_id' ? $value : 'e' . $id), 'joined' => 1], true);
        } else {
            $row += ['joined' => 1];
        }
        if ($value === null && $numeric && in_array($column, ['season_number', 'episode_number'], true)) {
            return;
        }
        $this->insert($table, [$column => $value] + $row);
    }

    /** Writes the NFO row of season `$id`, which joins by its number. A sorted number moves the library's own with it. */
    private function seedNfoSeason(string $column, int $id, string|int|null $value): void
    {
        $number = [1 => 10, 2 => 2, 3 => 10, 4 => null, 5 => 0][$id];
        if ($column === 'volume_number') {
            $number = $value === null ? null : Cast::toInt($value);
            $statement = $this->prepare('UPDATE media_volumes SET number = :value WHERE id = :id');
            $statement->bindValue(':value', $number, $number === null ? SQLITE3_NULL : SQLITE3_INTEGER);
            $statement->bindValue(':id', $id, SQLITE3_INTEGER);
            $this->execute($statement)->finalize();
            $statement->close();
        }
        if ($number === null) {
            return;
        }
        $this->insert('nfo_files', ['id' => $id, 'file_path' => '/Title' . $id . '/tvshow.nfo', 'role_kind' => 'series']);
        $this->insert('nfo_volumes', [$column => $value] + ['nfo_file_id' => $id, 'media_title_id' => $id, 'role_kind' => 'series', 'volume_number' => $number, 'is_winner' => 1, 'speaks' => 1]);
    }

    /**
     * Required fixture columns use schema defaults or fixed timestamps.
     * @param array<string, scalar|null> $row
     */
    private function insert(string $table, array $row, bool $ignore = false): void
    {
        $columns = $this->query('PRAGMA table_xinfo("' . $table . '")');
        while (($column = $columns->fetchArray(SQLITE3_ASSOC)) !== false) {
            $name = RowCast::string($column['name']);
            if (RowCast::int($column['hidden']) !== 0 || RowCast::int($column['notnull']) === 0 || $column['dflt_value'] !== null || array_key_exists($name, $row)) {
                continue;
            }
            $row[$name] = str_contains(RowCast::string($column['type']), 'INT') ? 1 : '2026-10-01 00:00:00';
        }
        $columns->finalize();
        $names = array_keys($row);
        $statement = $this->prepare('INSERT ' . ($ignore ? 'OR IGNORE ' : '') . 'INTO "' . $table . '" ("' . implode('", "', $names) . '") VALUES (' . implode(', ', array_map(static fn(string $name): string => ':' . $name, $names)) . ')');
        foreach ($row as $name => $value) {
            $statement->bindValue(':' . $name, $value, match (true) {
                $value === null => SQLITE3_NULL, is_int($value) => SQLITE3_INTEGER, is_float($value) => SQLITE3_FLOAT, default => SQLITE3_TEXT,
            });
        }
        $this->execute($statement)->finalize();
        $statement->close();
    }

    /**
     * @param array<string, scalar|null> $row
     * @param array<string, int> $identity
     */
    private function upsert(string $table, array $row, array $identity): void
    {
        if (in_array($table, ['media_titles', 'media_volumes', 'media_entries', 'media_title_details', 'mediainfo_general_tracks'], true)) {
            $id = array_values($identity)[0];
            $idColumn = match ($table) {
                'media_title_details' => 'media_title_id', 'mediainfo_general_tracks' => 'media_file_id', default => 'id',
            };
            $exists = $this->ids('SELECT COUNT(*) AS id FROM "' . $table . '" WHERE "' . $idColumn . '" = :fixture_id', [':fixture_id' => [$id, SQLITE3_INTEGER]])[0] ?? 0;
            if ($exists) {
                $statement = $this->prepare('UPDATE "' . $table . '" SET ' . implode(', ', array_map(static fn(string $name): string => '"' . $name . '" = :' . $name, array_keys($row))) . ' WHERE "' . $idColumn . '" = :fixture_id');
                foreach ($row as $name => $value) {
                    $statement->bindValue(':' . $name, $value, match (true) {
                        $value === null => SQLITE3_NULL, is_int($value) => SQLITE3_INTEGER, is_float($value) => SQLITE3_FLOAT, default => SQLITE3_TEXT,
                    });
                }
                $statement->bindValue(':fixture_id', $id, SQLITE3_INTEGER);
                $this->execute($statement)->finalize();
                $statement->close();
                return;
            }
        }
        $this->insert($table, $row);
    }

    /** Whether the schema checks `$column` of `$table` to hold 0 or 1, so a fixture value becomes a flag. */
    private function holdsAFlag(string $table, string $column): bool
    {
        $sql = $this->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = '" . str_replace("'", "''", $table) . "'");
        $row = $sql->fetchArray(SQLITE3_ASSOC);
        $sql->finalize();

        return is_array($row) && preg_match('/\b' . preg_quote($column, '/') . ' IN \(0, 1\)/', RowCast::string($row['sql'] ?? '')) === 1;
    }

    private function prepare(string $sql): SqliteStatement
    {
        $statement = $this->db->prepare($sql);
        if ($statement === false) {
            $this->logger->error($this->db->lastErrorMsg());
            self::fail($this->db->lastErrorMsg());
        }
        return $statement;
    }

    private function query(string $sql): SqliteResultSet
    {
        $result = $this->db->query($sql);
        if ($result === false) {
            self::fail($this->db->lastErrorMsg());
        }
        return $result;
    }

    private function execute(SqliteStatement $statement): SqliteResultSet
    {
        $result = $statement->execute();
        if ($result === false) {
            self::fail($this->db->lastErrorMsg());
        }
        return $result;
    }

    /**
     * @param array<string, array{mixed, int}> $bindings
     * @return list<int>
     */
    private function ids(string $sql, array $bindings): array
    {
        $statement = $this->prepare($sql);
        foreach ($bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $this->execute($statement);
        $ids = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $ids[] = RowCast::int($row['id']);
        }
        $result->finalize();
        $statement->close();
        return $ids;
    }
}
