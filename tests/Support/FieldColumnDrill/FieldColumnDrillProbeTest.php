<?php

declare(strict_types=1);

namespace Tests\Support\FieldColumnDrill;

use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\MediaManager\MediaManagerDeepLinks;
use App\MediaServer\MediaServerDeepLinks;
use App\MediaTable\Fields\FieldComparisonCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaFieldColumns;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\UiPreset;
use App\Tasks\Results\TaskResultRepository;
use App\Web\Models\MediaQueryState;
use App\Web\Models\MediaTableRow;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Repositories\DistinctFilterValueRepository;
use App\Web\Repositories\FieldPopulationRepository;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Repositories\MediaRowEnrichmentRepository;
use App\Web\Services\ArtworkProxyUrlBuilder;
use App\Web\Services\CoverProxyUrlBuilder;
use App\Web\Services\MediaRowEnricher;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\StyleEvaluator;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/**
 * The child half of `MediaFieldColumnsRenameDrillTest`. It runs every field-driven SQL
 * generator against a schema whose drilled columns carry new names, with the drill's
 * `MediaFieldColumns` naming them.
 *
 * It runs only under `tests/Support/FieldColumnDrill/bootstrap.php`, which no suite uses,
 * and the first test fails when the real column map was loaded instead.
 */
final class FieldColumnDrillProbeTest extends TestCase
{
    private SqliteConnection $db;
    private SqliteStatementRunner $runner;
    private MainDatabase $mainDatabase;

    protected function setUp(): void
    {
        $path = Cast::toString(getenv(FieldColumnDrill::DATABASE_ENV));
        self::assertFileExists($path, 'The parent test passes the drilled database in ' . FieldColumnDrill::DATABASE_ENV . '.');
        $this->db = new SqliteConnection($path);
        $this->runner = new SqliteStatementRunner($this->db, self::createStub(LoggerInterface::class));
        $this->mainDatabase = self::createStub(MainDatabase::class);
        $this->mainDatabase->method('getDb')->willReturn($this->db);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheDrillColumnMapIsTheOneLoaded(): void
    {
        self::assertSame('extra_drill', MediaFieldColumns::column('mediainfo_general_tracks', 'extra'));
        self::assertSame('extra_drill', MediaColumnReferenceCatalog::physicalColumn('general', 'extra'));
        self::assertSame('genres_json', MediaColumnReferenceCatalog::physicalColumn('title', 'genres'));
    }

    /**
     * Every catalog column projects, in the flat data query and in the per-file template
     * query. Calculated columns are left out, because their declared SQL names its columns
     * and changes with a rename step.
     */
    public function testEveryColumnProjects(): void
    {
        $keys = array_keys(array_filter(
            MediaColumnReferenceCatalog::columns(),
            static fn(array $column): bool => ($column['calculated'] ?? false) !== true,
        ));
        $builder = new MediaTableQueryBuilder();

        $data = $builder->buildDataQuery($this->state(), $keys);
        $this->assertExecutes($data->sql, $data->bindings, 'flat data query');
        $template = $builder->buildTemplateFieldValuesQuery([1], $keys);
        $this->assertExecutes($template->sql, $template->bindings, 'template field values');
    }

    public function testEveryDrilledColumnSorts(): void
    {
        $builder = new MediaTableQueryBuilder();
        $columns = MediaColumnReferenceCatalog::columns();
        foreach ($this->drilledKeys() as $key) {
            $sortKey = Cast::toString($columns[$key]['sort_key'] ?? '');
            if ($sortKey === '') {
                continue;
            }
            $state = $this->state();
            $state->sort = $sortKey;
            $query = $builder->buildDataQuery($state, [$key]);
            $this->assertExecutes($query->sql, $query->bindings, 'sort by ' . $key);
        }
    }

    public function testEveryDrilledFieldFiltersWithEveryOperator(): void
    {
        $builder = new MediaTableQueryBuilder();
        $conditions = new FilterConditionBuilder();
        $fields = MediaTableMetadata::filterFields();
        $compiled = 0;
        foreach ($this->drilledKeys() as $key) {
            $meta = $fields[$key] ?? null;
            if ($meta === null) {
                continue;
            }
            foreach ((array) ($meta['operators'] ?? []) as $operator) {
                $rule = $this->rule($key, Cast::toString($operator), Cast::toString($meta['type'] ?? 'text'));
                $state = $this->state();
                $state->filterRules = [$rule];
                $query = $builder->buildAllIdsQuery($state);
                $this->assertExecutes($query->sql, $query->bindings, $key . ' ' . Cast::toString($operator));
                foreach ($conditions->collectFilterSetSources([$rule]) as $source) {
                    $this->assertExecutes($source->keySelectSql, $source->bindings, $key . ' ' . Cast::toString($operator) . ' as a key set');
                }
                $compiled++;
            }
        }
        self::assertGreaterThan(100, $compiled, 'The drill compiles a filter per operator of every drilled field.');
    }

    public function testEveryDrilledFieldComparesWithAFieldOfItsDomain(): void
    {
        $builder = new MediaTableQueryBuilder();
        $byDomain = [];
        foreach (array_keys(MediaTableMetadata::filterFields()) as $key) {
            [$source, $field] = explode('.', $key, 2);
            $comparison = FieldComparisonCatalog::field($source, $field);
            if ($comparison !== null) {
                $byDomain[$comparison['domain']][] = $key;
            }
        }

        $compared = 0;
        foreach ($this->drilledKeys() as $key) {
            [$source, $field] = explode('.', $key, 2);
            $comparison = FieldComparisonCatalog::field($source, $field);
            $partner = $comparison === null ? null : (array_values(array_diff($byDomain[$comparison['domain']], [$key]))[0] ?? null);
            if ($partner === null) {
                continue;
            }
            [$partnerSource, $partnerField] = explode('.', $partner, 2);
            $state = $this->state();
            $state->filterRules = [[
                'columns' => [['source' => $source, 'field' => $field]],
                'operator' => 'eq',
                'values' => [],
                'compare_to' => ['columns' => [['source' => $partnerSource, 'field' => $partnerField]]],
            ]];
            $query = $builder->buildAllIdsQuery($state);
            $this->assertExecutes($query->sql, $query->bindings, $key . ' compared with ' . $partner);
            $compared++;
        }
        self::assertGreaterThan(5, $compared, 'The drill compares every drilled field that has a domain partner.');
    }

    public function testEveryDrilledGroupProbesItsPopulation(): void
    {
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(static function (string $namespace, string $key, callable $loader): Result {
            $result = $loader();
            self::assertInstanceOf(Result::class, $result);

            return $result;
        });
        // A side-table probe that fails degrades to "not populated" and logs, so the logged
        // failures are the evidence.
        $failures = [];
        $resultHandler = self::createStub(ResultHandler::class);
        $resultHandler->method('log')->willReturnCallback(static function (Result $result) use (&$failures): void {
            if ($result->isFailure()) {
                $failures[] = $result->getMessage();
            }
        });
        $repository = new FieldPopulationRepository(
            $this->mainDatabase,
            self::createStub(LoggerInterface::class),
            $resultHandler,
            new SqliteRunnerFactory(),
            $cache,
        );

        foreach ($this->drilledKeys() as $key) {
            [$group] = explode('.', $key, 2);
            $result = $repository->groupFieldPopulation($group);
            self::assertTrue($result->isSuccess(), $key . ': ' . $result->getMessage());
            self::assertArrayHasKey($key, $result->getValue(), 'The population probe answers for ' . $key . '.');
        }
        self::assertSame([], $failures, 'No population probe failed.');
    }

    public function testEveryDrilledEnumFieldSuggestsValues(): void
    {
        $repository = $this->distinctFilterValueRepository();
        $suggested = 0;
        foreach ($this->drilledKeys() as $key) {
            [$source, $field] = explode('.', $key, 2);
            if (!MediaTableMetadata::isEnumFilterField($source, $field)) {
                continue;
            }
            $result = $repository->fetchDistinctFilterValues($source, $field, 10, 'x');
            self::assertTrue($result->isSuccess(), $key . ': ' . $result->getMessage());
            $suggested++;
        }
        self::assertGreaterThan(5, $suggested, 'The drill suggests values for every drilled enum field.');
    }

    /**
     * `entry.volume_plus_entry` has no column of its own, so no drilled key names it. Its
     * suggestions read both drilled `number` columns.
     */
    public function testTheDerivedEpisodeFieldSuggestsValues(): void
    {
        $result = $this->distinctFilterValueRepository()->fetchDistinctFilterValues('entry', 'volume_plus_entry', 10, '1');

        self::assertTrue($result->isSuccess(), 'entry.volume_plus_entry: ' . $result->getMessage());
    }

    public function testTheMultiTrackFetchReturnsEachDrilledFieldUnderItsKey(): void
    {
        $repository = $this->mediaRowEnrichmentRepository();
        foreach (MediaColumnReferenceCatalog::partitionMultiTrackKeys($this->drilledKeys())['multiTrack'] as $group => $info) {
            $fields = array_values(array_unique(array_merge(...array_values($info['columns']))));
            $result = $repository->fetchMultiTrackColumns($group, $info['table'], $fields, [1]);
            self::assertTrue($result->isSuccess(), $group . ': ' . $result->getMessage());
        }
    }

    public function testAJsonStyleMatchReadsTheDrilledColumn(): void
    {
        $real = $this->mediaRowEnrichmentRepository();
        $matches = 0;
        $repository = $this->createMock(MediaRowEnrichmentRepository::class);
        $repository->expects(self::atLeastOnce())
            ->method('fetchJsonBlobStyleMatches')
            ->willReturnCallback(function (string $group, SqlFragment $condition, array $ids) use ($real, &$matches): Result {
                $result = $real->fetchJsonBlobStyleMatches($group, $condition, array_map(Cast::toInt(...), $ids));
                self::assertTrue($result->isSuccess(), $group . ': ' . $result->getMessage() . "\n" . $condition->sql);
                $matches++;

                return $result;
            });

        $styles = [];
        foreach (['extra', 'misc'] as $field) {
            $styles[] = [
                'id' => 'drill_' . $field,
                'enabled' => true,
                'columns' => [['source' => 'general', 'field' => $field]],
                'operator' => 'contains',
                'values' => ['x'],
                'decoration' => ['icon' => 'fa-flag', 'iconColor' => '', 'borderColor' => '', 'textColor' => ''],
            ];
        }
        $preset = new UiPreset(1, 'style', 'Drill', false, false, ['version' => 1, 'styles' => $styles], '', '');
        $evaluator = new StyleEvaluator([$preset], new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()));

        $enricher = new MediaRowEnricher(
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new \App\Web\Services\MediaRowColumnResolver(
                new \App\Core\Utils\SystemMonotonicClock(),
                self::createStub(LoggerInterface::class),
                self::createStub(ResultHandler::class),
                $repository,
                self::createStub(MediaManagerLookupRepository::class),
                new \App\Web\Query\FilterConditionBuilder(),
            ),
            self::createStub(LibraryRepository::class),
            self::createStub(TaskResultRepository::class),
            $this->mainDatabase,
            new SqliteRunnerFactory(),
            self::createStub(LibraryRegistry::class),
            self::createStub(Config::class),
            new CoverProxyUrlBuilder(),
            new ArtworkProxyUrlBuilder(),
            new MediaManagerDeepLinks([]),
            new MediaServerDeepLinks([]),
            self::createStub(\App\Web\Services\StyleWhenMatcher::class),
            self::createStub(\App\Web\Services\PlexNotSentColumnResolver::class),
            self::createStub(\App\Web\Services\TitleEpisodeOrderColumnResolver::class),
        );
        $row = MediaTableRow::fromRow(['id' => 1, 'filename' => 'a.mkv']);
        $enricher->resolveStyleMatchSets([$row], ['general.extra', 'general.misc'], $evaluator);

        self::assertSame(2, $matches, 'Both JSON columns ran their style match.');
    }

    /**
     * Every column and filter key whose field reads a drilled column.
     *
     * @return list<string>
     */
    private function drilledKeys(): array
    {
        $keys = [];
        $candidates = array_unique(array_merge(
            array_keys(MediaColumnReferenceCatalog::columns()),
            array_keys(MediaTableMetadata::filterFields()),
        ));
        foreach ($candidates as $key) {
            [$group, $field] = explode('.', $key, 2);
            $table = MediaColumnReferenceCatalog::fieldTable($group, $field);
            if (isset(FieldColumnDrill::COLUMNS[$table][$field])) {
                $keys[] = $key;
            }
        }
        sort($keys);

        return $keys;
    }

    /** @return array<string, mixed> */
    private function rule(string $key, string $operator, string $type): array
    {
        [$source, $field] = explode('.', $key, 2);
        $value = in_array($type, ['text', 'filename', 'title_tag_set'], true) ? 'x' : '1';

        return [
            'columns' => [['source' => $source, 'field' => $field]],
            'operator' => $operator,
            'values' => [$value],
            'resolved_lookup' => [
                'ids_by_type' => ['radarr' => [7]],
                'connection_ids_by_type' => ['radarr' => [1]],
                'tag_ids' => [1],
            ],
        ];
    }

    private function state(): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'filename';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 100;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';

        return $state;
    }

    private function distinctFilterValueRepository(): DistinctFilterValueRepository
    {
        return new DistinctFilterValueRepository(
            $this->mainDatabase,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    private function mediaRowEnrichmentRepository(): MediaRowEnrichmentRepository
    {
        return new MediaRowEnrichmentRepository(
            $this->mainDatabase,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    /** @param array<string, array{0: float|int|string|null, 1: int}> $bindings */
    private function assertExecutes(string $sql, array $bindings, string $what): void
    {
        $result = $this->runner->fetchAll($sql, $bindings, 'field column drill', 'FieldColumnDrillProbeTest');
        self::assertTrue($result->isSuccess(), $what . ' failed: ' . $result->getMessage() . "\n" . $sql);
    }
}
