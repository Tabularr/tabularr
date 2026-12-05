<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database;

use App\Core\Database\BuiltQuery;
use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\Library\Identity\MediaTitleMovePairRepository;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Nfo\Source\NfoSource;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\SharedTitleSets;
use App\Web\Repositories\CompareProvidersRepository;
use App\Web\Repositories\CompareSites;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\LiveLibraryStatistics;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;

/**
 * Each speedup that chose an index for a query a person waits on still gets that index, on the
 * schema a fresh install builds and with the planner statistics of a large library, so SQLite
 * plans as it does on a production server. The query is the real one: a test builds it with the
 * builder the page uses, or runs the repository the page reads and plans every statement it ran.
 *
 * A plan does not move with the machine's load, which is why the gate can hold it. A plan test
 * whose table holds a few rows and statistics of its own says less: SQLite seeks almost anything
 * in a small table, and a hand-copied index passes while the schema lacks it. The statistics come
 * from {@see LiveLibraryStatistics}, and docs/CODING_STANDARDS.md "Speed checks" lists the speedup
 * each test holds.
 */
final class HotQueryPlansOnLiveStatisticsTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    protected function setUp(): void
    {
        $this->bootTheApp('hot-plans');
        LiveLibraryStatistics::installOn($this->appDb());
    }

    protected function tearDown(): void
    {
        $this->shutDownTheApp();
        parent::tearDown();
    }

    /**
     * TABLE-LOAD-PERFORMANCE 1: a Folder view whose one rule names a library counts that
     * library's files through the library's own folder index, where walking every library's
     * folders tested each file of the library: 110 ms against 1,736 ms on a large library.
     */
    public function testAFolderViewCountOfALibraryRuleSeeksTheLibrarysFolderIndex(): void
    {
        $state = $this->folderState();
        $state->filterRules = [['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['3'], 'connector' => 'and']];

        $plan = $this->planOf((new FolderGroupQueryBuilder())->buildGroupCountQuery($state));

        self::assertStringContainsString('USING INDEX idx_media_files_group_dir_by_library (library_id=?)', $plan);
    }

    /**
     * TABLE-LOAD-PERFORMANCE 1: a File Extension rule that keeps few files counts them through
     * the extension's index, where the walk of every folder tested each file: 8 ms against
     * 1,626 ms for srt on a large library.
     */
    public function testAFolderViewCountOfANarrowExtensionRuleSeeksTheExtensionIndex(): void
    {
        $state = $this->folderState();
        $state->filterRules = [['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['srt'], 'connector' => 'and']];

        $plan = $this->planOf((new FolderGroupQueryBuilder())->buildGroupCountQuery($state, [], 1));

        self::assertStringContainsString('USING INDEX idx_media_files_sort_file_extension', $plan);
        self::assertStringNotContainsString('SCAN mf', $plan);
    }

    /**
     * METADATA-MATCHES-COLD-SPEED: the episodes each media server shows are summed from the
     * index of a server's series and their episode counts alone, where every title row of each
     * server was read: 7 ms against 209 ms on a large library.
     */
    public function testTheEpisodesEachServerShowsAreSummedFromTheirIndexAlone(): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => $this->service(ShownEpisodeRepository::class)->servers([ShownEpisodeKind::Another, ShownEpisodeKind::Unmatched])->isSuccess());

        self::assertStringContainsString('USING COVERING INDEX idx_mediaserver_titles_series_leaves', $this->naming($plans, 'mediaserver_titles'));
    }

    /**
     * METADATA-MATCHES-COLD-SPEED: Compare Providers' Different Seasons reads each title's
     * seasons from the index of the provider's seasons and their episode counts: 38 to 50 ms
     * against 67 ms on a large library.
     */
    public function testDifferentSeasonsReadsTheProvidersSeasonsIndex(): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => $this->service(CompareProvidersRepository::class)->seasonsCounts(new CompareSites('tvdb', 1, 'tmdb', 2))->isSuccess());

        self::assertStringContainsString('idx_metadataprovider_volumes_seasons', $this->naming($plans, 'metadataprovider_volumes'));
    }

    /**
     * IDLE-SLOWNESS-FIX: the count of moved titles in the top bar reads the open pairs through
     * their own index, one entry for each open pair. A library with no pair has no statistics for
     * the table, and without the index named SQLite read every title and looked for its pairs.
     */
    public function testTheMovedTitleCountReadsTheOpenPairsIndex(): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => $this->service(MediaTitleMovePairRepository::class)->countOpen()->isSuccess());

        // The index is partial, holding only the open pairs, so reading it whole is one entry
        // for each open pair. Reading every title and looking for its pairs is what it replaced.
        $plan = $this->naming($plans, 'media_title_move_pairs');
        self::assertStringContainsString('p USING INDEX idx_media_title_move_pairs_open', $plan);
        self::assertStringNotContainsString('SCAN o', $plan);
    }

    /**
     * POSTERS-FIRST-CLICK: the Posters view's set is stored once for every worker, and a worker
     * that did not build it finds the newest set of its key through the key's index and reads a
     * block of its titles by the set and position, so finding and reading a stored set reads
     * only that set's rows, however many sets runtime.db keeps.
     */
    public function testAStoredPostersSetIsFoundAndReadThroughItsKeys(): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => $this->service(SharedTitleSets::class)->find('posters') === null);
        self::assertStringContainsString('SEARCH runtime.cache_title_sets USING INDEX idx_cache_title_sets_key (set_key=?)', $this->naming($plans, 'cache_title_sets'));

        $block = $this->explain($this->appDb(), 'SELECT id, matches FROM ' . SharedTitleSets::table(7) . ' ORDER BY position LIMIT 200 OFFSET 200');
        self::assertStringContainsString('USING PRIMARY KEY (set_id=?)', $block);
        self::assertStringNotContainsString('TEMP B-TREE', $block);
    }

    /**
     * SPEED-HUNT 1: the check of whether any NFO file was filled reads the partial index of the
     * filled files, which holds none on most libraries, where it read all 383,871 rows of
     * `nfo_files`: 0.01 ms against 110 ms warm and 2.3 s cold on a large library, two or three
     * times for every click on a row and every title page.
     */
    public function testTheCheckOfWhetherAnyNfoFileWasFilledReadsOnlyTheFilledFilesIndex(): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => !$this->service(NfoSource::class)->isFilled());

        $plan = $this->naming($plans, 'nfo_files');
        self::assertStringContainsString('USING INDEX idx_nfo_files_filled', $plan);
        self::assertDoesNotMatchRegularExpression('/SCAN nfo_files(?! USING)/', $plan);
    }

    /**
     * SPEED-HUNT 1: the check of whether Tabularr wrote or filled any NFO file reads the partial
     * index of the written files and that of the filled files, each for its half, where one
     * condition joined by OR read every row of `nfo_files`.
     */
    public function testTheCheckOfWhetherAnyNfoFileWasWrittenOrFilledReadsOnlyTheTwoPartialIndexes(): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => !$this->service(NfoSource::class)->isWritten());

        $plan = $this->naming($plans, 'nfo_files');
        self::assertStringContainsString('USING COVERING INDEX idx_nfo_files_written', $plan);
        self::assertStringContainsString('USING INDEX idx_nfo_files_filled', $plan);
        self::assertDoesNotMatchRegularExpression('/SCAN nfo_files(?! USING)/', $plan);
    }

    /**
     * SPEED-HUNT 3: a Folder view slice seeks its folder whatever the sort, so sorted by Path, or
     * by a key the catalog does not know, it no longer reads the whole path index for every
     * folder on the page: 4.0 to 4.2 ms against 1,043 to 6,144 ms a folder on a large library.
     * Every sort key of the column catalog is planned, and a key no column has.
     */
    public function testAFolderViewSliceSeeksItsFolderForEverySortKey(): void
    {
        $keys = ['an-unknown-key'];
        foreach (MediaTableMetadata::columns() as $column) {
            $key = RowCast::string($column['sort_key'] ?? null);
            if ($key !== '') {
                $keys[] = $key;
            }
        }
        $keys = array_values(array_unique($keys));
        self::assertGreaterThan(100, count($keys), 'The catalog lost its sort keys.');

        $builder = new MediaTableQueryBuilder();
        $scans = [];
        foreach ($keys as $key) {
            foreach (['asc', 'desc'] as $direction) {
                $state = $this->folderState();
                $state->sort = MediaTableMetadata::normalizeSortKey($key);
                $state->dir = $direction;
                $slice = $builder->buildFolderSliceQuery($state, ['file.filename', 'file.file_size'])->forDirectory('/media/Series/Show/Season 01', 0, 100);
                $plan = $this->planOf($slice);
                if (preg_match('/SEARCH mf USING (COVERING )?INDEX \w+ \(directory=\?/', $plan) !== 1) {
                    $scans[] = $key . ' ' . $direction . ': ' . $plan;
                }
            }
        }

        self::assertSame([], $scans, 'These Folder view slices do not seek their folder.');
    }

    private function folderState(): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'filename';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 200;
        $state->view = 'folder';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'virtual';
        $state->filterRules = [];
        $state->directChildrenOnly = false;

        return $state;
    }

    private function planOf(BuiltQuery $query): string
    {
        return $this->explain($this->appDb(), $query->sql);
    }

    /**
     * Runs `$read` and plans every statement it ran on the app's connection, by its text.
     *
     * @param callable(): bool $read
     * @return array<string, string>
     */
    private function plansOfWhatRuns(callable $read): array
    {
        $db = $this->appDb();
        [$ran, $texts] = $db->recordingStatements($read);
        self::assertTrue($ran, 'The read failed: ' . $db->lastErrorMsg());
        $plans = [];
        foreach ($texts as $sql) {
            if (preg_match('/^\s*(SELECT|WITH)\b/i', $sql) === 1) {
                $plans[$sql] = $this->explain($db, $sql);
            }
        }

        return $plans;
    }

    /**
     * The plans of the statements that read `$table`, one after the other.
     *
     * @param array<string, string> $plans
     */
    private function naming(array $plans, string $table): string
    {
        $found = array_filter($plans, static fn(string $sql): bool => preg_match('/\b' . preg_quote($table, '/') . '\b/', $sql) === 1, ARRAY_FILTER_USE_KEY);
        self::assertNotSame([], $found, 'No statement read ' . $table . '. It ran: ' . implode("\n", array_keys($plans)));

        return implode("\n", $found);
    }

    private function explain(SqliteConnection $db, string $sql): string
    {
        $rows = $db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($rows, $db->lastErrorMsg() . ' in ' . $sql);
        $plan = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $plan[] = RowCast::string($row['detail'] ?? null);
        }

        return implode(' | ', $plan);
    }
}
