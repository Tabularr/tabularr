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
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaInfo\MediaInfoDerivation;
use App\Web\Models\MediaQueryState;
use App\Web\Query\CalculatedRollupMaterializer;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\FilterSetMaterializer;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The key set {@see FilterSetMaterializer} substitutes for a filter must select the same
 * files as the correlated form it replaces, on the real schema, for every family that has
 * one.
 *
 * A set is read from the satellite side, so it names the files of a positive rule. A
 * negating rule reads that set and matches the files outside it. `is_null` must also match
 * files the satellite has no row for at all, and produces no set. This asserts both halves.
 * The families that MUST agree, and the rules that must never produce a set.
 *
 * The fixture puts rows on both sides of every join, and file 4 exists for the
 * winner-takes-field rule alone: its title carries two `mediaserver_titles` rows and only
 * the losing one satisfies the filter, so a set built without the winning-row condition
 * returns it and the correlated form does not.
 *
 * | file | item | title | notes |
 * |------|------|-------|------------------------------------------------------------|
 * | 1 | 11 | 1 | every satellite present and matching |
 * | 2 | 21 | 2 | no satellite rows at all |
 * | 3 | 22 | 2 | satellite rows present but not matching; duplicate of file 1|
 * | 4 | 31 | 3 | only the LOSING media-server title row matches |
 * | 5 |. |. | no media_item: the NULL side of every identity join |
 * | 6 | 12 | 1 | deleted, and never returned |
 */
final class FilterSetEquivalenceExecutionTest extends TestCase
{
    private SqliteConnection $db;
    private SqliteStatementRunner $runner;
    private MediaTableQueryBuilder $builder;
    private FolderGroupQueryBuilder $folderBuilder;
    private FilterSetMaterializer $materializer;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = new class ($this->db) extends MainDatabase {
            public function __construct(private SqliteConnection $handle) {}

            public function getDb(): SqliteConnection
            {
                return $this->handle;
            }
        };
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        $this->runner = new SqliteStatementRunner($this->db, $logger);
        $this->builder = new MediaTableQueryBuilder();
        $this->folderBuilder = new FolderGroupQueryBuilder();
        $this->materializer = $this->materializer();

        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * Every family that has a set form, each with a rule that some files match and others
     * do not.
     *
     * @return array<string, array{0: array<int, array<string, mixed>>, 1: list<int>}>
     */
    public static function setBackedRuleProvider(): array
    {
        return [
            'media-server entry grain'  => [[self::rule('emby_entry', 'has_intro_marker')], [1]],
            'media-server volume grain' => [[self::rule('jellyfin_volume', 'guid')], [1]],
            'media-server title grain'  => [[self::rule('emby_title', 'rating_imdb')], [1]],
            'media-server file grain'   => [[self::rule('emby_file', 'edition_title')], [1]],
            'entry grain'               => [[self::rule('entry', 'name')], [1]],
            'servarr entry grain'       => [[self::rule('mediamanager_entry', 'summary')], [1]],
            'shared string text'        => [[self::rule('mediamanager_entry', 'summary', 'contains', ['episode'])], [1]],
            'shared string of a server' => [[self::rule('emby_entry', 'summary', 'eq', ['ep'])], [1]],
            'servarr title grain'       => [[self::rule('mediamanager_title', 'rating_metacritic')], [1]],
            'single-row mediainfo'      => [[self::rule('general', 'encoded_library_name')], [1]],
            'single-row music'          => [[self::rule('music', 'album')], [1, 3]],
            'multi-track video'         => [[self::rule('video', 'compression_mode')], [1]],
            'multi-track audio'         => [[self::rule('audio', 'bit_rate_nominal')], [1]],
            'title grain'               => [[self::rule('title', 'imdb_id')], [1]],
            'title JSON name array'     => [[self::rule('title', 'genres', 'eq', ['Drama'])], [1]],
            'title metadata source'     => [[self::rule('title', 'metadata_sources', 'eq', ['themoviedb'])], [1]],
            'neq on a metadata source'  => [[self::rule('title', 'metadata_sources', 'neq', ['themoviedb'])], [2, 3, 4, 5]],
            'a manager upstream source' => [[self::rule('title', 'metadata_sources', 'eq', ['thetvdb'])], [1]],
            'neq on a manager upstream' => [[self::rule('title', 'metadata_sources', 'neq', ['thetvdb'])], [2, 3, 4, 5]],
            'media-server JSON array'   => [[self::rule('emby_title', 'collections', 'is_not_null')], [1]],
            'media-server list value'   => [[self::rule('emby_title', 'collections', 'eq', ['Noir'])], [1]],
            'media-server list substring' => [[self::rule('emby_title', 'collections', 'contains', ['oi'])], [1]],
            'list value on a losing row' => [[self::rule('emby_title', 'collections', 'eq', ['Scifi'])], []],
            'custom format name'        => [[self::rule('mediamanager_file', 'custom_formats', 'eq', ['x265'])], [1]],
            'custom format of another connection' => [[self::rule('mediamanager_file', 'custom_formats', 'eq', ['DV'])], []],
            'any custom format'         => [[self::rule('mediamanager_file', 'custom_formats', 'is_not_null')], [1, 3]],
            'raw JSON blob'             => [[self::rule('general', 'extra')], [1]],
            'calculated rollup'         => [[self::rule('calc_file', 'duplicate_group_size', 'gt', ['1'])], [1, 3]],
            'merged summary of a title' => [[self::rule('title', 'summary', 'contains', ['episode'])], [1]],
            'merged summary of a volume' => [[self::rule('volume', 'summary', 'eq', ['ep'])], [1]],
            'merged summary of an entry' => [[self::rule('entry', 'summary', 'eq', ['ep'])], [1]],
            'neq on a merged summary'   => [[self::rule('entry', 'summary', 'neq', ['ep'])], [2, 3, 4, 5]],
            'merged country'            => [[self::rule('title', 'countries', 'eq', ['FR'])], [1]],
            'merged collection'         => [[self::rule('title', 'collection', 'eq', ['Noir'])], [1]],
            'merged tagline'            => [[self::rule('title', 'tagline', 'contains', ['man'])], [1]],
            'merged original title'     => [[self::rule('title', 'original_title', 'is_not_null')], [1]],
            'neq on a media-server title' => [[self::rule('emby_title', 'title', 'neq', ['Blade Runner'])], [2, 3, 4, 5]],
            'not_contains on a title'   => [[self::rule('title', 'title', 'not_contains', ['Blade'])], [2, 3, 4, 5]],
            'neq on a title list'       => [[self::rule('title', 'genres', 'neq', ['Drama'])], [2, 3, 4, 5]],
            'neq on a custom format'    => [[self::rule('mediamanager_file', 'custom_formats', 'neq', ['x265'])], [2, 3, 4, 5]],
            'neq on a joined row'       => [[self::rule('music', 'album', 'neq', ['Other'])], [1, 2, 4, 5]],
            'neq on an entry'           => [[self::rule('entry', 'name', 'neq', ['Pilot'])], [2, 3, 4, 5]],
            'neq on a server entry'     => [[self::rule('emby_entry', 'summary', 'neq', ['ep'])], [2, 3, 4, 5]],
            'neq on a server file'      => [[self::rule('emby_file', 'edition_title', 'neq', ['Director'])], [2, 3, 4, 5]],
            'neq and a positive rule'   => [[
                self::rule('emby_title', 'title', 'neq', ['Solaris']),
                self::rule('general', 'encoded_library_name'),
            ], [1]],
            'two rules, two sets'       => [[
                self::rule('emby_entry', 'has_intro_marker'),
                self::rule('general', 'encoded_library_name'),
            ], [1]],
            'two same-track rules'      => [[
                ['track' => 'same'] + self::rule('video', 'compression_mode'),
                ['track' => 'same'] + self::rule('video', 'scan_type'),
            ], [1]],
            'rule on track 1'           => [[['track' => 1] + self::rule('audio', 'language_normalized', 'eq', ['en'])], [1]],
            'rule on track 2'           => [[['track' => 2] + self::rule('audio', 'language_normalized', 'eq', ['en'])], [3]],
            'rule on the last track'    => [[['track' => 'last'] + self::rule('audio', 'language_normalized', 'eq', ['en'])], [1, 3]],
            'two rules on any track'    => [[
                self::rule('audio', 'language_normalized', 'eq', ['en']),
                self::rule('audio', 'language_normalized', 'eq', ['ja']),
            ], [3]],
            'two Same rules'            => [[
                ['track' => 'same'] + self::rule('audio', 'language_normalized', 'eq', ['en']),
                ['track' => 'same'] + self::rule('audio', 'bit_rate_nominal'),
            ], [1]],
            'a negated rule in a Same group' => [[
                ['track' => 'same'] + self::rule('audio', 'language_normalized', 'eq', ['en']),
                ['track' => 'same'] + self::rule('audio', 'stream_kind_order', 'neq', ['0']),
            ], [3]],
            'a lone No track rule'      => [[['track' => 'none'] + self::rule('audio', 'language_normalized', 'eq', ['en'])], [4]],
            'a No track group'          => [[
                ['track' => 'none'] + self::rule('audio', 'language_normalized', 'eq', ['en']),
                ['track' => 'none'] + self::rule('audio', 'stream_kind_order', 'neq', ['0']),
            ], [1, 4]],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rules
     * @param list<int> $expected
     */
    #[DataProvider('setBackedRuleProvider')]
    public function testTheKeySetSelectsTheSameFilesAsTheCorrelatedForm(array $rules, array $expected): void
    {
        $correlated = $this->idsFor($rules, false);
        $viaSet = $this->idsFor($rules, true);

        self::assertNotSame([], $this->lastSets, 'no key set was materialized, so nothing was compared');
        // The expected list is here so the two forms cannot agree on the wrong answer.
        self::assertSame($expected, $correlated, 'the correlated form no longer answers this rule');
        self::assertSame($expected, $viaSet);
    }

    /**
     * A rule the set form cannot express keeps the correlated one.
     *
     * `is_null` is true for a file the satellite has no row for, and a set of keys read from
     * the satellite can only ever name files it does have a row for. Offering a set there
     * would silently drop them.
     *
     * @return array<string, array{0: array<int, array<string, mixed>>, 1: list<int>}>
     */
    public static function correlatedOnlyRuleProvider(): array
    {
        return [
            'is_null on a satellite' => [
                [self::rule('emby_entry', 'has_intro_marker', 'is_null')],
                [2, 3, 4, 5],
            ],
            'is_null on a joined row' => [
                [self::rule('general', 'encoded_library_name', 'is_null')],
                [2, 3, 4, 5],
            ],
            'neq on a rollup' => [
                [self::rule('calc_file', 'duplicate_group_size', 'neq', ['2'])],
                [2, 4, 5],
            ],
            'neq on any track' => [
                [self::rule('audio', 'language_normalized', 'neq', ['ja'])],
                [1, 4],
            ],
            'is_null on a media-server winner' => [
                [self::rule('emby_title', 'rating_imdb', 'is_null')],
                [2, 3, 4, 5],
            ],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rules
     * @param list<int> $expected
     */
    #[DataProvider('correlatedOnlyRuleProvider')]
    public function testAnOperatorWithNoSetFormIsLeftAlone(array $rules, array $expected): void
    {
        $correlated = $this->idsFor($rules, false);
        $attempted = $this->idsFor($rules, true);

        self::assertSame([], $this->lastSets, 'a set was offered for a rule that cannot have one');
        self::assertSame($expected, $correlated);
        self::assertSame($correlated, $attempted);
    }

    /**
     * A set larger than the cap is dropped, and the rule keeps the correlated form.
     *
     * This is the whole decision: reading the set IS the probe, so the materializer learns
     * the rule is broad by reading one capped scan and throwing it away, and everything
     * downstream must be exactly as if it had never tried.
     */
    public function testASetOverTheCapIsDroppedAndTheRuleKeepsItsCorrelatedForm(): void
    {
        // Two files carry a music album, so a cap of one is over it by exactly one key.
        $rules = [self::rule('music', 'album')];
        $correlated = $this->idsFor($rules, false);

        $state = $this->stateFor($rules);
        $materializer = $this->materializer(maxKeys: 1);

        self::assertFalse($materializer->materializeForRequest($state));
        self::assertSame([], $state->materializedFilterSets);
        self::assertSame($correlated, $this->runIdsQuery($state));
    }

    /** A title-key set uses the title cap rather than the lower file-key cap. */
    public function testATitleSetOverTheFileCapIsRetained(): void
    {
        // Two winning title rows match, while the ordinary cap permits only one key.
        $rules = [self::rule('emby_title', 'title')];
        $state = $this->stateFor($rules);
        $materializer = $this->materializer(maxKeys: 1, maxTitleKeys: 2);

        self::assertTrue($materializer->materializeForRequest($state));
        self::assertSame(['g0:rule:0' => 'tbr_filter_set_media_title_id_s1'], $state->materializedFilterSets);
        self::assertSame([1, 4], $this->runIdsQuery($state));

        $materializer->dropKeptSets();
    }

    /**
     * A title set within the file cap is handed over as the media item ids of its titles,
     * and the title table is gone before the request's queries run.
     */
    public function testANarrowTitleSetBecomesAnItemSet(): void
    {
        $state = $this->stateFor([self::rule('emby_title', 'title')]);

        self::assertTrue($this->materializer->materializeForRequest($state));
        self::assertSame(['g0:rule:0' => 'tbr_filter_set_media_item_id_s1'], $state->materializedFilterSets);
        self::assertSame('11,12,31', $this->db->querySingle('SELECT GROUP_CONCAT(id) FROM (SELECT id FROM tbr_filter_set_media_item_id_s1 ORDER BY id)'));
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_temp_master WHERE name LIKE 'tbr_filter_set_media_title_id_%'"));
        self::assertSame([1, 4], $this->runIdsQuery($state));

        $this->materializer->dropKeptSets();
        self::assertNull($this->db->querySingle("SELECT 1 FROM sqlite_temp_master WHERE name = 'tbr_filter_set_media_item_id_s1'"));
    }

    /** Dropping the kept sets leaves no filter set table on the connection. */
    public function testDroppingTheKeptSetsDropsEveryTemporaryTable(): void
    {
        $state = $this->stateFor([self::rule('emby_entry', 'has_intro_marker')]);
        self::assertTrue($this->materializer->materializeForRequest($state));
        $table = array_values($state->materializedFilterSets)[0];
        self::assertNotFalse($this->db->querySingle('SELECT 1 FROM sqlite_temp_master WHERE name = ' . $this->quote($table)));

        $this->materializer->dropKeptSets();

        self::assertNull($this->db->querySingle('SELECT 1 FROM sqlite_temp_master WHERE name = ' . $this->quote($table)));
    }

    public function testNoRulesCreateNoTemporaryTables(): void
    {
        $state = $this->stateFor([]);
        self::assertFalse($this->materializer->materializeForRequest($state));
        self::assertSame([], $state->materializedFilterSets);
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_temp_master WHERE name LIKE 'tbr_filter_set_%'"));
    }

    /** A set exactly at its cap is kept and read through its index in runtime.db. */
    public function testSetsAtTheirCapKeepAnIndexAndExpandTitleKeys(): void
    {
        $materializer = $this->materializer(maxKeys: 2, maxTitleKeys: 2);
        $state = $this->stateFor([self::rule('music', 'album')]);
        self::assertTrue($materializer->materializeForRequest($state));
        self::assertSame([1, 3], $this->runIdsQuery($state));
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM tbr_filter_set_id_s1'));
        $plan = $this->db->query('EXPLAIN QUERY PLAN SELECT id FROM tbr_filter_set_id_s1');
        self::assertNotFalse($plan);
        $details = '';
        while (($step = $plan->fetchArray(SQLITE3_ASSOC)) !== false) {
            $details .= ' ' . (is_string($step['detail'] ?? null) ? $step['detail'] : '');
        }
        self::assertStringContainsString('idx_cache_query_set_keys', $details);
        $materializer->dropKeptSets();

        $state = $this->stateFor([self::rule('emby_title', 'title')]);
        self::assertTrue($materializer->materializeForRequest($state));
        self::assertSame(['g0:rule:0' => 'tbr_filter_set_media_item_id_s2'], $state->materializedFilterSets);
        self::assertSame([1, 4], $this->runIdsQuery($state));
        $materializer->dropKeptSets();
    }

    /** Another rule on a reused connection stores a set of its own, and dropping leaves no set on the connection. */
    public function testAnotherRuleFillsTheNextSlotAndDroppingRemovesEverySet(): void
    {
        $first = $this->stateFor([self::rule('music', 'album', 'eq', ['Solaris OST'])]);
        self::assertTrue($this->materializer->materializeForRequest($first));
        self::assertSame([1], $this->runIdsQuery($first));
        $this->materializer->closeRequest();

        $next = $this->stateFor([
            self::rule('music', 'album', 'eq', ['Other']),
            self::rule('general', 'encoded_library_name'),
        ]);
        self::assertTrue($this->materializer->materializeForRequest($next));
        self::assertSame(['g0:rule:0' => 'tbr_filter_set_id_s2', 'g0:rule:1' => 'tbr_filter_set_id_s3'], $next->materializedFilterSets);
        self::assertSame([], $this->runIdsQuery($next));
        self::assertSame('3', $this->db->querySingle('SELECT GROUP_CONCAT(id) FROM tbr_filter_set_id_s2'));
        self::assertSame('1', $this->db->querySingle('SELECT GROUP_CONCAT(id) FROM tbr_filter_set_id_s1'));
        $this->materializer->dropKeptSets();
        $this->materializer->dropKeptSets();
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_temp_master WHERE name LIKE 'tbr_filter_set_%'"));
    }

    /**
     * The folder view's own queries answer the same way through a key set.
     *
     * They are a separate path from the flat page: `buildGroupCountQuery` and
     * `buildGroupStructureQuery` compose their own WHERE and pick their own index hint,
     * and `FolderInterleavedPaginator` runs them inside the same `fetchRows()` the sets
     * are materialized for. A membership test that reached only the flat page would leave
     * the folder view on the correlated form, or worse, answer it differently.
     *
     * @param array<int, array<string, mixed>> $rules
     * @param list<int> $expected
     */
    #[DataProvider('setBackedRuleProvider')]
    public function testTheFolderViewCountsTheSameGroupsThroughAKeySet(array $rules, array $expected): void
    {
        $correlated = $this->folderGroupsFor($rules, false);
        $viaSet = $this->folderGroupsFor($rules, true);

        self::assertNotSame([], $this->lastSets, 'no key set was materialized, so nothing was compared');
        self::assertSame($correlated, $viaSet);
        self::assertSame(count($expected), $correlated['files'], 'the folder count no longer totals the matching files');
    }

    /** The key column travels in the table name, and that is the only place it lives. */
    public function testTheKeyColumnIsReadBackOutOfTheTableName(): void
    {
        self::assertSame('id', FilterSetMaterializer::keyColumnOf('tbr_filter_set_id_0'));
        self::assertSame('media_item_id', FilterSetMaterializer::keyColumnOf('tbr_filter_set_media_item_id_12'));
        self::assertSame('media_title_id', FilterSetMaterializer::keyColumnOf('tbr_filter_set_media_title_id_3'));
    }

    // -------------------------------------------------------------------------

    /** @var array<string, string> */
    private array $lastSets = [];

    /**
     * @param array<int, array<string, mixed>> $rules
     * @return list<int>
     */
    private function idsFor(array $rules, bool $withSets): array
    {
        $state = $this->stateFor($rules);
        $this->lastSets = [];
        if ($withSets) {
            $rollups = $this->rollupMaterializer();
            $rollups->materializeForRequest($state, []);
            $this->materializer->materializeForRequest($state);
            $this->lastSets = $state->materializedFilterSets;
        }

        $ids = $this->runIdsQuery($state);

        if ($withSets) {
            $this->materializer->dropKeptSets();
        }

        return $ids;
    }

    /**
     * The folder view's aggregate: total matching files and the number of directories
     * they fall in.
     *
     * @param array<int, array<string, mixed>> $rules
     * @return array{files: int, dirs: int}
     */
    private function folderGroupsFor(array $rules, bool $withSets): array
    {
        $state = $this->stateFor($rules);
        $state->view = 'folder';
        $this->lastSets = [];
        if ($withSets) {
            $this->rollupMaterializer()->materializeForRequest($state, []);
            $this->materializer->materializeForRequest($state);
            $this->lastSets = $state->materializedFilterSets;
        }

        $query = $this->folderBuilder->buildGroupCountQuery($state, []);
        $result = $this->runner->fetchAll($query->sql, $query->bindings, 'folder group count', 'Test');
        self::assertTrue($result->isSuccess(), 'the folder group count failed: ' . $result->getMessage());

        $row = $result->getValue()[0] ?? [];
        $groups = [
            'files' => Cast::toInt($row['total_files'] ?? 0),
            'dirs'  => Cast::toInt($row['total_dirs'] ?? 0),
        ];

        if ($withSets) {
            $this->materializer->dropKeptSets();
        }

        return $groups;
    }

    /** @return list<int> */
    private function runIdsQuery(MediaQueryState $state): array
    {
        $query = $this->builder->buildAllIdsQuery($state);
        $result = $this->runner->fetchAll($query->sql, $query->bindings, 'filter set equivalence', 'Test');
        self::assertTrue($result->isSuccess(), 'the query failed: ' . $result->getMessage());

        $ids = array_map(static fn(array $row): int => Cast::toInt($row['id'] ?? 0), $result->getValue());
        sort($ids);

        return $ids;
    }

    /** @param array<int, array<string, mixed>> $rules */
    private function stateFor(array $rules): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'created_at';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 1000;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = $rules;

        return $state;
    }

    /**
     * @param string[] $values
     * @return array<string, mixed>
     */
    private static function rule(string $source, string $field, string $operator = 'is_not_null', array $values = []): array
    {
        return [
            'source'    => $source,
            'field'     => $field,
            'operator'  => $operator,
            'values'    => $values,
            'connector' => 'and',
            'enabled'   => true,
        ];
    }

    private function materializer(int $maxKeys = SettingsRegistry::FILTER_SET_MAX_KEYS, int $maxTitleKeys = SettingsRegistry::TITLE_FILTER_SET_MAX_KEYS): FilterSetMaterializer
    {
        $database = $this->mainDatabase();
        $logger = self::createStub(LoggerInterface::class);
        $handler = self::createStub(ResultHandler::class);

        return new FilterSetMaterializer(
            new SystemMonotonicClock(),
            $database,
            new SqliteRunnerFactory(),
            $logger,
            $handler,
            new FilterConditionBuilder(),
            new ConnectionChangeProbe($database, new SqliteRunnerFactory(), $logger, $handler),
            \Tests\Support\Web\SharedQuerySetsFixture::store($database, $logger),
            $maxKeys,
            $maxTitleKeys,
        );
    }

    private function mainDatabase(): MainDatabase
    {
        return new class ($this->db) extends MainDatabase {
            public function __construct(private SqliteConnection $handle) {}

            public function getDb(): SqliteConnection
            {
                return $this->handle;
            }
        };
    }

    private function rollupMaterializer(): CalculatedRollupMaterializer
    {
        return new CalculatedRollupMaterializer(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->mainDatabase(),
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new MediaTableQueryBuilder(),
            new ConnectionChangeProbe($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class)),
            \Tests\Support\Web\SharedQuerySetsFixture::store($this->mainDatabase(), self::createStub(LoggerInterface::class)),
        );
    }

    private function quote(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    private function seed(): void
    {
        $now = '2026-01-01 00:00:00';
        $sql = [];
        $sql[] = "INSERT INTO connections (id, config_key, name, type, enabled, created_at, updated_at)
                  VALUES (1, 'emby-a', 'a', 'emby', 1, '{$now}', '{$now}'),
                         (2, 'emby-b', 'b', 'emby', 1, '{$now}', '{$now}')";
        $sql[] = "INSERT INTO media_titles (id, kind, title, title_path, imdb_id, created_at, updated_at)
                  VALUES (1, 'series', 'Blade Runner', '/m/1', 'tt1', '{$now}', '{$now}'),
                         (2, 'series', 'Alien', '/m/2', NULL, '{$now}', '{$now}'),
                         (3, 'series', 'Solaris', '/m/3', NULL, '{$now}', '{$now}')";
        $sql[] = "INSERT INTO media_title_details (media_title_id, genres_json, metadata_sources_json) VALUES (1, '[\"Drama\"]', '{\"sonarr\":9,\"themoviedb\":1}'), (3, '[]', '{\"plex\":2}')";
        $sql[] = "INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at)
                  VALUES (101, 1, 1, '{$now}', '{$now}'), (301, 3, 1, '{$now}', '{$now}')";
        $sql[] = "INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at)
                  VALUES (1001, 101, 1, 1, 'Pilot', '{$now}', '{$now}'),
                         (3001, 301, 3, 1, NULL, '{$now}', '{$now}')";
        $sql[] = "INSERT INTO media_items (id, media_title_id, created_at, updated_at)
                  VALUES (11, 1, '{$now}', '{$now}'), (12, 1, '{$now}', '{$now}'),
                         (21, 2, '{$now}', '{$now}'), (22, 2, '{$now}', '{$now}'),
                         (31, 3, '{$now}', '{$now}')";
        $sql[] = "INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at)
                  VALUES (1001, 11, 1, 1, '{$now}'), (3001, 31, 3, 1, '{$now}')";
        // File 1 and file 3 share an (edge_hash, file_size) signature: a duplicate group.
        $sql[] = "INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension,
                        file_size, edge_hash, file_mtime, deleted_at, created_at)
                  VALUES (1, 11, 1, '/m/a.mkv', 'a.mkv', 'mkv', 100, X'AA', 1, NULL, '{$now}'),
                         (2, 21, 1, '/m/b.mkv', 'b.mkv', 'mkv', 200, X'BB', 1, NULL, '{$now}'),
                         (3, 22, 1, '/m/c.mkv', 'c.mkv', 'mkv', 100, X'AA', 1, NULL, '{$now}'),
                         (4, 31, 1, '/m/d.mkv', 'd.mkv', 'mkv', 400, X'DD', 1, NULL, '{$now}'),
                         (5, NULL, 1, '/m/e.mkv', 'e.mkv', 'mkv', 500, X'EE', 1, NULL, '{$now}'),
                         (6, 12, 1, '/m/f.mkv', 'f.mkv', 'mkv', 600, X'FF', 1, '{$now}', '{$now}')";
        // The merged texts: title 1 holds each, and title 3's row holds none.
        $sql[] = "UPDATE media_title_details SET summary_id = 2, tagline = 'More human', original_title = 'Lame', countries_json = '[\"FR\",\"US\"]', collection = 'Noir' WHERE media_title_id = 1";
        $sql[] = "UPDATE media_title_details SET countries_json = '[]' WHERE media_title_id = 3";
        $sql[] = 'UPDATE media_volumes SET summary_id = 1 WHERE id = 101';
        $sql[] = 'UPDATE media_entries SET summary_id = 1 WHERE id = 1001';
        // Media-server satellites: file 1 matches, file 3's rows exist and do not.
        // Overviews are shared strings, which each row names by id.
        $sql[] = "INSERT INTO shared_strings (id, kind, hash, value) VALUES (1, 2, 0, 'ep'), (2, 2, 0, 'an episode')";
        $sql[] = "INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, guid,
                        has_intro_marker, chapter_source, summary_id, created_at, updated_at)
                  VALUES (1001, 1, 'emby', 'r1', 'g1', 1, 'Media', 1, '{$now}', '{$now}'),
                         (3001, 1, 'emby', 'r3', 'g3', NULL, NULL, NULL, '{$now}', '{$now}')";
        $sql[] = "INSERT INTO mediaserver_volumes (media_volume_id, connection_id, service, remote_id, guid, created_at, updated_at)
                  VALUES (101, 1, 'jellyfin', 'v1', 'vg1', '{$now}', '{$now}'),
                         (301, 1, 'jellyfin', 'v3', NULL, '{$now}', '{$now}')";
        // Title 3 carries two emby rows. The winner is connection 1, whose rating_imdb is
        // NULL; the losing row on connection 2 has one. File 4 must not match.
        $sql[] = "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, library_type,
                        remote_id, title, rating_imdb, collections_json, created_at, updated_at)
                  VALUES (1, 1, 'emby', '1', 'show', 't1', 'Blade Runner', 8.1, '[\"Noir\"]', '{$now}', '{$now}'),
                         (3, 1, 'emby', '1', 'show', 't3a', 'Solaris', NULL, '[]', '{$now}', '{$now}'),
                         (3, 2, 'emby', '2', 'show', 't3b', 'Solaris', 9.9, '[\"Scifi\"]', '{$now}', '{$now}')";
        $sql[] = "INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, last_walked_at, created_at, updated_at)
                  VALUES (1, 'emby', '1', 'Shows', '{$now}', '{$now}', '{$now}'),
                         (2, 'emby', '2', NULL, '{$now}', '{$now}', '{$now}')";
        $sql[] = "INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, edition_title, created_at, updated_at)
                  VALUES (1, 1, 'emby', 'f1', 'Director', '{$now}', '{$now}'),
                         (3, 1, 'emby', 'f3', NULL, '{$now}', '{$now}')";
        $sql[] = "INSERT INTO mediamanager_titles (media_title_id, connection_id, rating_metacritic, created_at, updated_at, service)
                  VALUES (1, 1, 80, '{$now}', '{$now}', 'sonarr'), (3, 1, NULL, '{$now}', '{$now}', 'sonarr')";
        $sql[] = "INSERT INTO mediamanager_entries (media_entry_id, connection_id, summary_id, created_at, updated_at, service)
                  VALUES (1001, 1, 2, '{$now}', '{$now}', 'sonarr'),
                         (3001, 1, NULL, '{$now}', '{$now}', 'sonarr')";
        // File 1 holds x265 and file 3 holds HDR, both on connection 1. Connection 2 names its
        // format 7 DV, which no file holds.
        $sql[] = "INSERT INTO mediamanager_files (id, media_file_id, connection_id, service, remote_file_id, created_at, updated_at)
                  VALUES (1, 1, 1, 'sonarr', 'mf1', '{$now}', '{$now}'),
                         (3, 3, 1, 'sonarr', 'mf3', '{$now}', '{$now}')";
        $sql[] = "INSERT INTO mediamanager_custom_formats (id, connection_id, remote_id, name)
                  VALUES (1, 1, 7, 'x265'), (2, 1, 8, 'HDR'), (3, 2, 7, 'DV')";
        $sql[] = 'INSERT INTO mediamanager_file_custom_formats (mediamanager_file_id, mediamanager_custom_format_id, position)
                  VALUES (1, 1, 1), (3, 2, 1)';
        // File 1 carries a real `extra` document and file 3 an empty one, because
        // `is_not_null` on a raw JSON column means "holds something", not "is not NULL". File 4
        // was read by MediaInfo and has no track, so it has no audio, a known fact, while the
        // tracks of files 2 and 5, which MediaInfo has not read, are unknown.
        $sql[] = "INSERT INTO mediainfo_general_tracks (media_file_id, encoded_library_name, extra_json, source_mtime, source_size)
                  VALUES (1, 'x264', '{\"a\":1}', 1, 100), (3, NULL, '{}', 1, 100), (4, NULL, NULL, 1, 100)";
        $sql[] = 'UPDATE mediainfo_general_tracks SET derivation_version = ' . MediaInfoDerivation::VERSION;
        $sql[] = "INSERT INTO mediainfo_music_tags (media_file_id, album)
                  VALUES (1, 'Solaris OST'), (3, 'Other')";
        $sql[] = "INSERT INTO mediainfo_video_tracks (media_file_id, compression_mode, scan_type)
                  VALUES (1, 'Lossy', 'Progressive'), (3, NULL, 'Progressive')";
        // English is file 1's first audio track and file 3's second, which tells a rule on
        // track 1 from one on track 2.
        $sql[] = "INSERT INTO mediainfo_audio_tracks (media_file_id, stream_kind_order, bit_rate_nominal, language_normalized)
                  VALUES (1, 0, 128000, 'en'), (3, 0, NULL, 'ja'), (3, 1, NULL, 'en')";

        foreach ($sql as $statement) {
            self::assertTrue($this->db->exec($statement), 'seed failed: ' . $this->db->lastErrorMsg());
        }
    }
}
