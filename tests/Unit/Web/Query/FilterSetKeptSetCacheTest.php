<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\LogLevel;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaTable\Presets\AdditionalFiles;
use App\Web\Models\MediaQueryState;
use App\Web\Models\MediaTableRow;
use App\Web\Query\AdditionalFilesMaterializer;
use App\Web\Query\CalculatedRollupMaterializer;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\FilterSetMaterializer;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\FolderSetMaterializer;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\SharedQuerySets;
use App\Web\Repositories\FolderInterleavedPaginator;
use App\Web\Repositories\MediaTableRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\MissingCountCache;
use Tests\Support\Web\RowHydratorFactory;
use Tests\Support\Web\SeedsMediaTableRows;

/**
 * The filter key sets a worker's connection keeps between requests, against a seeded database
 * file that a second connection writes as another process would.
 *
 * Files 101 and 102 run under thirty seconds, in two season folders of one title. Files 103 and
 * 201 run longer, so the rule `general.duration lt 30` reads two file keys.
 */
final class FilterSetKeptSetCacheTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use SeedsMediaTableRows;

    private SqliteConnection $db;
    private SqliteConnection $otherProcess;
    private MainDatabase $database;
    private SpyLogger $logger;
    private MediaTableRepository $repository;
    private FilterSetMaterializer $materializer;
    /** The Unix time and the monotonic time of the worker's shared sets. */
    private float $now = 1000.0;
    private string $lockFolder;

    protected function setUp(): void
    {
        $path = $this->createTemporaryFile('fskeptset', 'library.db');
        $this->db = new SqliteConnection($path);
        $this->db->exec('PRAGMA journal_mode = WAL');
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($this->db);
        $database->method('getDatabasePath')->willReturn($path);
        $this->database = $database;
        $this->logger = new SpyLogger();
        (new CurrentSchema($database, new SchemaDdlOperations($database, $this->logger)))->create();
        $this->lockFolder = $this->createTemporaryDirectory('fskeptset-locks');
        \Tests\Support\Web\SharedQuerySetsFixture::attach($this->db);
        $this->build(SettingsRegistry::FILTER_SET_MAX_KEYS);

        $this->seedTitle(1, 'Show', '/lib/Show');
        $this->seedFile(101, 1, '/lib/Show/Season 01/S01E01.mkv');
        $this->seedGeneral(101, 'Matroska', 10.0);
        $this->seedFile(102, 1, '/lib/Show/Season 02/S02E01.mkv');
        $this->seedGeneral(102, 'Matroska', 20.0);
        $this->seedFile(103, 1, '/lib/Show/Season 02/S02E02.mkv');
        $this->seedGeneral(103, 'Matroska', 600.0);
        $this->seedTitle(2, 'Other', '/lib/Other');
        $this->seedFile(201, 2, '/lib/Other/Other.mkv');
        $this->seedGeneral(201, 'Matroska', 900.0);

        $this->otherProcess = new SqliteConnection($path);
    }

    protected function tearDown(): void
    {
        $this->otherProcess->close();
        $this->db->close();
    }

    public function testASecondRequestReusesTheKeptSetWithoutReadingAgain(): void
    {
        $first = $this->fetch($this->state());
        $second = $this->fetch($this->state());

        self::assertSame([101, 102], $this->rowIds($first['rows']));
        self::assertSame([101, 102], $this->rowIds($second['rows']));
        self::assertSame(2, $second['total_rows']);
        self::assertSame(['filled', 'reused'], $this->setEvents());
        self::assertSame(['tbr_filter_set_id_s1'], $this->keptSets());
        self::assertSame(1, $this->storedCount(), 'The set is stored once, in runtime.db, for every worker.');
    }

    public function testAFileChangedOnThisConnectionLeavesAndJoinsTheMatchesOnTheNextRequest(): void
    {
        self::assertSame([101, 102], $this->rowIds($this->fetch($this->state())['rows']));

        $this->setDuration($this->db, 201, 5.0);
        self::assertSame([201, 101, 102], $this->rowIds($this->fetch($this->state())['rows']));

        $this->setDuration($this->db, 101, 60.0);
        self::assertSame([201, 102], $this->rowIds($this->fetch($this->state())['rows']));
        self::assertSame(['filled', 'dropped', 'filled', 'dropped', 'filled'], $this->setEvents());
    }

    public function testACommitFromAnotherConnectionDropsTheKeptSet(): void
    {
        self::assertSame([101, 102], $this->rowIds($this->fetch($this->state())['rows']));

        $this->setDuration($this->otherProcess, 103, 25.0);
        self::assertSame([101, 102, 103], $this->rowIds($this->fetch($this->state())['rows']));
        self::assertSame(['filled', 'dropped', 'filled'], $this->setEvents());
    }

    /**
     * A set filled after another connection committed holds that commit, because the set reads
     * the change counts before it is filled, so the next request reuses it with the file the commit
     * changed. The MediaInfo tables a duration rule reads are counted since V280.
     */
    public function testASetFilledAfterAnotherConnectionCommittedHoldsThatCommit(): void
    {
        $this->materializer->openRequest();
        $this->setDuration($this->otherProcess, 103, 25.0);
        $this->materializer->materializeForRequest($this->state());
        $this->materializer->closeRequest();

        self::assertSame([101, 102, 103], $this->rowIds($this->fetch($this->state())['rows']));
        self::assertSame(['filled', 'reused'], $this->setEvents());
    }

    public function testAConnectionOpenedAgainReadsTheStoredSetThroughANewView(): void
    {
        $this->fetch($this->state());
        // A reopened connection has lost every TEMP view, and the set stays in runtime.db.
        self::assertTrue($this->db->exec('DROP VIEW temp.tbr_filter_set_id_s1'));

        self::assertSame([101, 102], $this->rowIds($this->fetch($this->state())['rows']));
        self::assertSame(['filled', 'reused'], $this->setEvents());
        self::assertSame(['tbr_filter_set_id_s1'], $this->keptSets());
    }

    public function testARuleOverItsCapIsNotReadAgainUntilTheDatabaseChanges(): void
    {
        $this->build(1);

        self::assertSame([101, 102], $this->rowIds($this->fetch($this->state())['rows']));
        self::assertSame([101, 102], $this->rowIds($this->fetch($this->state())['rows']));
        self::assertSame(['over', 'known'], $this->setEvents());
        self::assertSame([], $this->keptSets());

        // One match left is within the cap, so the next request reads the rule again and keeps it.
        $this->setDuration($this->otherProcess, 102, 60.0);
        self::assertSame([101], $this->rowIds($this->fetch($this->state())['rows']));
        self::assertSame(['over', 'known', 'dropped', 'filled'], $this->setEvents());
    }

    /**
     * A rule that reads only the files and their tracks loses at most one match for each row a
     * write changes, so it reads up to twice its cap, and its verdict over the cap is kept while
     * the rows written since stay under the matches it read past the cap. With a cap of one and
     * four matches, the fill reads three, two past the cap, so one write keeps the verdict, as
     * Read Detailed MediaInfo writes one file at a time, and a second has the rule read again.
     */
    public function testARuleOfFilesStaysOverItsCapWhileFewerRowsChangedThanItReadPastIt(): void
    {
        $this->build(1);
        $state = fn(): MediaQueryState => $this->state('flat', '', 1000);

        self::assertCount(4, $this->fetch($state())['rows']);
        $this->setDuration($this->otherProcess, 201, 901.0);
        self::assertCount(4, $this->fetch($state())['rows']);
        self::assertSame(['over', 'known'], $this->setEvents(), 'One row written, two keys past the cap: the verdict holds.');

        $this->setDuration($this->otherProcess, 201, 902.0);
        self::assertCount(4, $this->fetch($state())['rows']);
        self::assertSame(['over', 'known', 'dropped', 'over'], $this->setEvents(), 'Two rows written: the rule was read again.');
    }

    /**
     * A rule whose own form lists every file it matches in each statement, as a count of a file's
     * audio languages does, keeps its set past the cap, because without it the count and the page
     * would each build that whole list again. On a large library the list of files with
     * two languages or more takes about 420 ms, and a Folder view page built it twice.
     */
    public function testARuleThatListsEveryMatchInEachStatementKeepsItsSetPastTheCap(): void
    {
        $this->build(1);
        foreach ([[101, 'en'], [101, 'ja'], [102, 'en'], [102, 'de'], [103, 'en']] as [$file, $language]) {
            self::assertTrue($this->db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, language_normalized) VALUES ({$file}, '{$language}')"));
        }
        $state = MediaQueryState::forFilterRules([['source' => 'calc_audio', 'field' => 'language_count', 'operator' => 'gt', 'values' => ['1'], 'enabled' => true]]);
        $state->perPage = 100;
        $state->mode = 'virtual';
        $state->view = 'flat';

        $page = $this->fetch($state);

        self::assertSame([101, 102], $this->rowIds($page['rows']));
        self::assertSame(2, $page['total_rows']);
        self::assertSame(['filled'], $this->setEvents());
        self::assertSame(['tbr_filter_set_id_s1'], $this->keptSets());
    }

    /**
     * A rule whose statement reads only what `app_table_changes` counts keeps its set across a
     * commit to any other table, as a scan's or a task's commits are, and a write to a column it
     * reads drops the set, so the next request fills it again with the file that joined.
     */
    public function testASetThatReadsOnlyCountedTablesIsKeptAcrossACommitElsewhere(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type, enabled, created_at, updated_at) VALUES (7, 'tmdb', 'TMDB', 'themoviedb', 1, 'now', 'now')"));
        foreach ([1 => 'Ended', 2 => 'Returning Series'] as $titleId => $status) {
            self::assertTrue($this->db->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, status, created_at, updated_at) VALUES ($titleId, 7, 'themoviedb', '$titleId', 'search', '$status', 'now', 'now')"));
        }
        $state = function (): MediaQueryState {
            $state = MediaQueryState::forFilterRules([['source' => 'themoviedb_title', 'field' => 'status', 'operator' => 'eq', 'values' => ['Ended'], 'enabled' => true]]);
            $state->perPage = 100;
            $state->mode = 'virtual';
            $state->view = 'flat';

            return $state;
        };
        self::assertSame([101, 102, 103], $this->rowIds($this->fetch($state())['rows']));

        $this->setDuration($this->otherProcess, 103, 25.0);
        self::assertSame([101, 102, 103], $this->rowIds($this->fetch($state())['rows']));
        self::assertSame(['filled', 'reused'], $this->setEvents(), 'The commit to the MediaInfo tables kept the set.');

        self::assertTrue($this->otherProcess->exec("UPDATE metadataprovider_titles SET status = 'Ended' WHERE media_title_id = 2"));
        self::assertSame([201, 101, 102, 103], $this->rowIds($this->fetch($state())['rows']));
        self::assertSame(['filled', 'reused', 'dropped', 'filled'], $this->setEvents());
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function viewProvider(): iterable
    {
        yield 'flat, matching files' => ['flat', ''];
        yield 'folder, matching files' => ['folder', ''];
        yield 'flat, whole folder' => ['flat', 'folder'];
        yield 'folder, whole title' => ['folder', 'title'];
    }

    #[DataProvider('viewProvider')]
    public function testAPageReadThroughAKeptSetReturnsTheRowsOfTheCorrelatedForm(string $view, string $context): void
    {
        $correlated = $this->pageSignature($this->correlatedFetch($this->state($view, $context)));
        $first = $this->pageSignature($this->fetch($this->state($view, $context)));
        $second = $this->pageSignature($this->fetch($this->state($view, $context)));

        self::assertSame(['filled', 'reused'], $this->setEvents());
        self::assertNotSame([], $correlated['rows']);
        self::assertSame($correlated, $first);
        self::assertSame($correlated, $second);
    }

    /**
     * Past the cap, the set read longest ago makes room, but only once nobody read it for the
     * grace, so a request of another worker that read it reads its rows to the end.
     */
    public function testTheSetReadLongestAgoMakesRoomOnceNobodyReadItForTheGrace(): void
    {
        $cap = SettingsRegistry::FILTER_SET_KEPT_SETS;
        for ($i = 0; $i < $cap; $i++) {
            $this->fetch($this->state(seconds: 30 + $i));
        }
        $this->fetch($this->state(seconds: 100));
        self::assertSame($cap + 1, $this->storedCount(), 'A set read within the grace stays past the cap.');

        $this->now += SharedQuerySets::GRACE_SECONDS + 1;
        $this->logger->entries = [];
        $this->fetch($this->state(seconds: 30));
        $this->fetch($this->state(seconds: 200));
        self::assertSame($cap, $this->storedCount());
        // Seconds 31 was read longest ago, so it made room, and 30, read just now, stayed.
        $this->fetch($this->state(seconds: 30));
        $this->fetch($this->state(seconds: 31));
        self::assertSame(['reused', 'filled', 'reused', 'filled'], $this->setEvents());
    }

    /** A negated rule's keys are the files it leaves out, which only a count reads. */
    public function testANegatedRuleFillsItsOwnSetForARequestThatCounts(): void
    {
        $not = static fn(?int $known): MediaQueryState => self::negatedState($known);

        self::assertSame([201, 102, 103], $this->rowIds($this->fetch($not(3))['rows']));
        self::assertSame([], $this->keptSets());
        $counted = $this->fetch($not(null));
        self::assertSame([201, 102, 103], $this->rowIds($counted['rows']));
        self::assertSame(3, $counted['total_rows']);
        self::assertSame(['tbr_filter_set_id_s1'], $this->keptSets());
        self::assertSame('101', $this->db->querySingle('SELECT GROUP_CONCAT(id) FROM tbr_filter_set_id_s1'));
        // A page that knows its total reads the kept set.
        self::assertSame([201, 102, 103], $this->rowIds($this->fetch($not(3))['rows']));
        self::assertMatchesRegularExpression('/^Filter sets: 1 reused, 0 filled/', $this->lastDecision());

        $positive = self::negatedState(null);
        $positive->filterRules = [['operator' => 'eq'] + $positive->filterRules[0]];
        self::assertSame([101], $this->rowIds($this->fetch($positive)['rows']));
        self::assertSame(['tbr_filter_set_id_s1', 'tbr_filter_set_id_s2'], $this->keptSets());
    }

    public function testANegatedRuleHasItsOwnCap(): void
    {
        $this->build(1, 2);
        $state = self::negatedState(null, ['10', '20']);
        self::assertSame([201, 103], $this->rowIds($this->fetch($state)['rows']));
        self::assertSame(['tbr_filter_set_id_s1'], $this->keptSets());

        $this->build(1, 1);
        // The caps are constants in production, so a set stored under the other cap goes first.
        self::assertTrue($this->db->exec('DELETE FROM runtime.cache_query_sets'));
        self::assertTrue($this->db->exec('DROP VIEW temp.tbr_filter_set_id_s1'));
        self::assertSame([201, 103], $this->rowIds($this->fetch(self::negatedState(null, ['10', '20']))['rows']));
        self::assertSame([], $this->keptSets());
    }

    /** @param list<string> $seconds */
    private static function negatedState(?int $knownTotalRows, array $seconds = ['10']): MediaQueryState
    {
        $state = MediaQueryState::forFilterRules([['source' => 'general', 'field' => 'duration', 'operator' => 'neq', 'values' => $seconds, 'enabled' => true]]);
        $state->perPage = 100;
        $state->mode = 'virtual';
        $state->view = 'flat';
        $state->knownTotalRows = $knownTotalRows;

        return $state;
    }

    private function build(int $maxKeys, int $maxNegatedKeys = SettingsRegistry::NEGATED_FILTER_SET_MAX_KEYS): void
    {
        $clock = new SystemMonotonicClock();
        $builder = new MediaTableQueryBuilder();
        $factory = new SqliteRunnerFactory();
        $cache = new MissingCountCache();
        $handler = self::createStub(ResultHandler::class);
        $hydrator = RowHydratorFactory::withoutDiskCheck();
        // One probe, as the container gives every class one, so the count memo knows the counts a kept set was filled at.
        $probe = new ConnectionChangeProbe($this->database, $factory, $this->logger, $handler);
        $now = $this->createStub(\App\Core\Utils\MonotonicClock::class);
        $now->method('now')->willReturnCallback(fn(): float => $this->now);
        $shared = \Tests\Support\Web\SharedQuerySetsFixture::store($this->database, $this->logger, $this->lockFolder, $now, fn(): int => (int) $this->now);
        $this->materializer = new FilterSetMaterializer($clock, $this->database, $factory, $this->logger, $handler, new FilterConditionBuilder(), $probe, $shared, $maxKeys, maxNegatedKeys: $maxNegatedKeys);
        $this->repository = new MediaTableRepository(
            $clock,
            $this->database,
            $this->logger,
            $builder,
            $factory,
            $hydrator,
            new FolderInterleavedPaginator($clock, $this->database, $this->logger, $builder, new FolderGroupQueryBuilder(), $factory, $cache, $handler, $hydrator, new \App\Web\Query\TransientCountMemo($probe), self::createStub(FolderSetMaterializer::class), self::createStub(\App\Web\Query\FolderStructureKeeper::class), new \App\Web\Query\FolderCountLock(sys_get_temp_dir()), self::createStub(\App\Web\Query\KeptFolderViews::class)),
            new CalculatedRollupMaterializer($clock, $this->database, $factory, $this->logger, $handler, $builder, $probe, $shared),
            $this->materializer,
            new AdditionalFilesMaterializer($clock, $this->database, $factory, $this->logger, $handler, $builder, $probe, $shared),
            $cache,
            $handler,
            new \App\Web\Query\TransientCountMemo($probe),
            self::createStub(\App\Web\Repositories\SearchFileEstimate::class),
        );
    }

    /**
     * A rule on Duplicate Group Size reads a rollup of every file's edge hash and size, and a set
     * of the files that rollup matches. Both are kept across the next fetches and across another
     * connection's commit to a table neither read, as the background runner's commits are, so a
     * return to the filter reads neither again. A file whose signature joins a group drops both,
     * and the next fetch reads them again with that file.
     */
    public function testADuplicateRuleKeepsItsRollupAndItsSetAcrossACommitElsewhere(): void
    {
        self::assertTrue($this->db->exec("UPDATE media_files SET edge_hash = x'aa', file_size = 7 WHERE id IN (101, 102)"));
        self::assertTrue($this->db->exec("UPDATE media_files SET edge_hash = x'bb', file_size = 7 WHERE id IN (103, 201)"));
        self::assertTrue($this->db->exec("UPDATE media_files SET edge_hash = x'cc' WHERE id = 201"));
        $state = static function (): MediaQueryState {
            $state = MediaQueryState::forFilterRules([['source' => 'calc_file', 'field' => 'duplicate_group_size', 'operator' => 'gt', 'values' => ['1'], 'enabled' => true]]);
            $state->perPage = 100;
            $state->mode = 'virtual';
            $state->view = 'folder';

            return $state;
        };
        self::assertSame([101, 102], $this->rowIds($this->fetch($state())['rows']));
        self::assertSame([101, 102], $this->rowIds($this->fetch($state())['rows']));
        self::assertTrue($this->otherProcess->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('elsewhere', '1')"));
        self::assertSame([101, 102], $this->rowIds($this->fetch($state())['rows']));
        self::assertSame(['filled', 'reused', 'reused'], $this->setEvents(), 'The set was kept across the fetches and the commit.');
        self::assertSame([0, 1, 1], $this->rollupsKept(), 'The rollup was read once.');

        self::assertTrue($this->otherProcess->exec("UPDATE media_files SET edge_hash = x'bb' WHERE id = 201"));
        self::assertSame([201, 101, 102, 103], $this->rowIds($this->fetch($state())['rows']));
        self::assertSame([0, 1, 1, 0], $this->rollupsKept(), 'A file that joined a group had the rollup read again.');
    }

    /**
     * How many rollups each fetch found kept from an earlier one.
     *
     * @return list<int>
     */
    private function rollupsKept(): array
    {
        $kept = [];
        foreach ($this->logger->messagesAt(LogLevel::Debug) as $message) {
            if (preg_match('/^Materialized \d+ rollup\(s\) \([^)]*\), (\d+) of them found stored/', $message, $match) === 1) {
                $kept[] = (int) $match[1];
            }
        }

        return $kept;
    }

    /**
     * The total of a filtered view, counted through a kept set, is kept across another
     * connection's commit to a table neither read, and counted again after a write to a file
     * the set read.
     */
    public function testATotalCountedThroughAKeptSetIsKeptAcrossACommitElsewhere(): void
    {
        self::assertSame(2, $this->fetch($this->state())['total_rows']);
        self::assertTrue($this->otherProcess->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('elsewhere', '1')"));

        $kept = $this->repository->countRows($this->state());
        self::assertTrue($kept->isSuccess(), $kept->getMessage());
        self::assertSame('Count memo hit.', $kept->getMessage());
        self::assertSame(2, $kept->getValue());

        $this->setDuration($this->otherProcess, 201, 5.0);
        $counted = $this->repository->countRows($this->state());
        self::assertTrue($counted->isSuccess(), $counted->getMessage());
        self::assertNotSame('Count memo hit.', $counted->getMessage());
        self::assertSame(3, $counted->getValue());
    }

    /** A list reads a kept filter set as a page does, and leaves it for the next page. */
    public function testAListReadsAKeptSet(): void
    {
        foreach (['flat', 'folder'] as $view) {
            foreach (['filename', 'duration'] as $sort) {
                $state = $this->state($view);
                $state->sort = $sort;
                $shown = array_map(static fn(MediaTableRow $row): int => $row->id, $this->fetch($state)['rows']);
                self::assertNotSame([], $shown);
                self::assertSame($shown, $this->listedIds($state), $view . ' ' . $sort);
                self::assertSame($shown, array_map(static fn(MediaTableRow $row): int => $row->id, $this->fetch($state)['rows']));
            }
        }
    }

    /** @return array<string, mixed> */
    private static function rule(string $seconds): array
    {
        return ['source' => 'general', 'field' => 'duration', 'operator' => 'lt', 'values' => [$seconds], 'enabled' => true];
    }

    private function state(string $view = 'flat', string $context = '', int $seconds = 30): MediaQueryState
    {
        $state = MediaQueryState::forFilterRules([self::rule((string) $seconds)]);
        $state->perPage = 100;
        $state->mode = 'virtual';
        $state->view = $view;
        $state->additionalFiles = AdditionalFiles::fromRequestValue($context);

        return $state;
    }

    /**
     * @return array{rows: list<MediaTableRow>, total_rows: int, total_files: int, total_matches: int|null, folder_plan?: list<array<string, mixed>>}
     * @phpstan-impure
     */
    private function fetch(MediaQueryState $state): array
    {
        $result = $this->repository->fetchRows($state);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /**
     * The page a repository without filter sets returns, which runs every rule in its
     * correlated form. Its Additional files sets are dropped, because they share the slot
     * tables of the repository under test.
     *
     * @return array{rows: list<MediaTableRow>, total_rows: int, total_files: int, total_matches: int|null, folder_plan?: list<array<string, mixed>>}
     */
    private function correlatedFetch(MediaQueryState $state): array
    {
        $clock = new SystemMonotonicClock();
        $builder = new MediaTableQueryBuilder();
        $factory = new SqliteRunnerFactory();
        $cache = new MissingCountCache();
        $handler = self::createStub(ResultHandler::class);
        $hydrator = RowHydratorFactory::withoutDiskCheck();
        $logger = new SpyLogger();
        $context = new AdditionalFilesMaterializer($clock, $this->database, $factory, $logger, $handler, $builder, new ConnectionChangeProbe($this->database, $factory, $logger, $handler), \Tests\Support\Web\SharedQuerySetsFixture::store($this->database, $logger));
        $repository = new MediaTableRepository(
            $clock,
            $this->database,
            $logger,
            $builder,
            $factory,
            $hydrator,
            new FolderInterleavedPaginator($clock, $this->database, $logger, $builder, new FolderGroupQueryBuilder(), $factory, $cache, $handler, $hydrator, new \App\Web\Query\TransientCountMemo(new \App\Core\Database\Changes\ConnectionChangeProbe($this->database, new SqliteRunnerFactory(), $logger, new ResultHandler($logger))), self::createStub(FolderSetMaterializer::class), self::createStub(\App\Web\Query\FolderStructureKeeper::class), new \App\Web\Query\FolderCountLock(sys_get_temp_dir()), self::createStub(\App\Web\Query\KeptFolderViews::class)),
            self::createStub(CalculatedRollupMaterializer::class),
            self::createStub(FilterSetMaterializer::class),
            $context,
            $cache,
            $handler,
            new \App\Web\Query\TransientCountMemo(new \App\Core\Database\Changes\ConnectionChangeProbe($this->database, new SqliteRunnerFactory(), $logger, new ResultHandler($logger))),
            self::createStub(\App\Web\Repositories\SearchFileEstimate::class),
        );

        $result = $repository->fetchRows($state);
        $context->dropKeptSets();
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /**
     * What a page shows: each row with its match mark, the totals and the folder plan.
     *
     * @param array{rows: list<MediaTableRow>, total_rows: int, total_files: int, total_matches: int|null, folder_plan?: list<array<string, mixed>>} $page
     * @return array<string, mixed>
     */
    private function pageSignature(array $page): array
    {
        return [
            'rows'    => array_map(static fn(MediaTableRow $row): array => [$row->id, $row->filterMatch], $page['rows']),
            'total'   => $page['total_rows'],
            'files'   => $page['total_files'],
            'matches' => $page['total_matches'],
            'plan'    => $page['folder_plan'] ?? null,
        ];
    }

    private function setDuration(SqliteConnection $connection, int $fileId, float $seconds): void
    {
        self::assertTrue($connection->exec('UPDATE mediainfo_general_tracks SET duration = ' . $seconds . ' WHERE media_file_id = ' . $fileId));
    }

    /**
     * What each request did with its filter sets, one word per nonzero count: filled, reused,
     * over for a read that came back over the cap, known for a rule remembered as over it, and
     * dropped when the database changed.
     *
     * @return list<string>
     */
    private function setEvents(): array
    {
        $events = [];
        foreach ($this->logger->messagesAt(LogLevel::Debug) as $message) {
            if (str_starts_with($message, 'Filter sets dropped')) {
                $events[] = 'dropped';
                continue;
            }
            if (preg_match('/^Filter sets: (\d+) reused, (\d+) filled, (\d+) over their key cap, (\d+) known/', $message, $match) !== 1) {
                continue;
            }
            foreach (['reused' => 1, 'filled' => 2, 'over' => 3, 'known' => 4] as $event => $group) {
                if ((int) $match[$group] > 0) {
                    $events[] = $event;
                }
            }
        }

        return $events;
    }

    private function lastDecision(): string
    {
        $decisions = array_values(array_filter(
            $this->logger->messagesAt(LogLevel::Debug),
            static fn(string $message): bool => str_starts_with($message, 'Filter sets: '),
        ));

        return (string) end($decisions);
    }

    /**
     * The filter sets this connection holds, the views of stored sets and the TEMP tables of a
     * request's own.
     *
     * @return list<string>
     */
    private function keptSets(): array
    {
        $tables = [];
        $result = $this->db->query("SELECT name FROM sqlite_temp_master WHERE type IN ('table', 'view') AND name LIKE 'tbr_filter_set_%' ORDER BY name");
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $tables[] = RowCast::string($row['name'] ?? '');
        }

        return $tables;
    }

    /** How many filter sets runtime.db holds for every worker. */
    private function storedCount(): int
    {
        return RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM runtime.cache_query_sets WHERE kind = 'filter'"));
    }

    /**
     * @param list<MediaTableRow> $rows
     * @return list<int>
     */
    private function rowIds(array $rows): array
    {
        return array_map(static fn(MediaTableRow $row): int => $row->id, $rows);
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
