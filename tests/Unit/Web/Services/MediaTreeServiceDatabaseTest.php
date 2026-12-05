<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Config\Model\MountMap;
use App\Config\Registry\LibraryRegistry;
use App\Core\Cache\CacheVersionRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Libraries\FolderGroupCountCacheRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Paths\TitlePathResolver;
use App\Tasks\Execution\TaskCatalogRepository;
use App\Web\Http\Request;
use App\Web\Models\MediaQueryState;
use App\Web\Query\AdditionalFilesMaterializer;
use App\Web\Query\CalculatedRollupMaterializer;
use App\Web\Query\FilterSetMaterializer;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Repositories\DistinctFilterValueRepository;
use App\Web\Repositories\FieldPopulationRepository;
use App\Web\Repositories\FileHistoryRepository;
use App\Web\Repositories\FolderGrowthRepository;
use App\Web\Repositories\FolderInterleavedPaginator;
use App\Web\Repositories\GeneralSearchRepository;
use App\Web\Repositories\MediaDetailRepository;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Repositories\MediaTableRepository;
use App\Web\Services\FilterVocabularyProvider;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaRowEnricher;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\MediaTableContextResolver;
use App\Web\Services\MediaTableService;
use App\Web\Services\MediaTreeService;
use App\Web\Services\StyleEvaluatorFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\RowHydratorFactory;

/** Pins browser tree behavior with the current database schema and real file queries. */
final class MediaTreeServiceDatabaseTest extends TestCase
{
    use \Tests\Support\Config\BuildsWebSettings;

    use CreatesTemporaryDirectories;

    private string $root;
    private string $library;
    private string $otherLibrary;
    private SqliteConnection $db;
    private Config $settingsConfig;
    private AppSettingsRepository $settings;
    private MediaTreeService $service;

    /** @var list<array<string, mixed>> The temporary filter the table context carries. */
    private array $tempFilterRules = [];

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('media-tree-db'));
        $this->library = $this->root . '/Library One';
        $this->otherLibrary = $this->root . '/Library Two';
        mkdir($this->library);
        mkdir($this->otherLibrary);
        $this->db = new SqliteConnection($this->root . '/tabularr.db');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $factory = new SqliteRunnerFactory();
        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $main,
            $logger,
            new RuntimeDatabase($logger, $this->root),
            new CacheSchema($logger),
            new MigrationState($this->root . '/migration-state.json'),
            new MigrationLock($this->root . '/migration.lock'),
        ))->migrate();
        $cache = new VersionedCache(
            new CacheVersionRepository($main, $logger, $factory),
            $logger,
            new DatabaseEpoch($this->root . '/epoch'),
        );
        $countCache = new FolderGroupCountCacheRepository($main, $logger, $factory);
        $libraries = new LibraryRepository(new \App\Core\Utils\SystemMonotonicClock(), $main, $factory, $logger, $cache, $handler);
        $settings = new AppSettingsRepository($main, $logger, $factory, $cache, $handler);
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap([]));
        $resolver = new TitlePathResolver(
            FixedLibraryRegistry::withPaths([
                new LibraryPath($this->library, 'series', 1, null, false),
                new LibraryPath($this->otherLibrary, 'series', 1, null, false),
            ]),
            new MountMapResolver($config, $logger),
        );
        $table = new MediaTableRepository(
            new \App\Core\Utils\SystemMonotonicClock(),
            $main,
            $logger,
            new MediaTableQueryBuilder(),
            $factory,
            RowHydratorFactory::withoutDiskCheck(),
            self::createStub(FolderInterleavedPaginator::class),
            self::createStub(CalculatedRollupMaterializer::class),
            self::createStub(FilterSetMaterializer::class),
            self::createStub(AdditionalFilesMaterializer::class),
            $countCache,
            $handler,
            new \App\Web\Query\TransientCountMemo(new \App\Core\Database\Changes\ConnectionChangeProbe($main, new SqliteRunnerFactory(), $logger, new ResultHandler($logger))),
            self::createStub(\App\Web\Repositories\SearchFileEstimate::class),
        );
        // The resolver reads the temporary filter from the table context, as the real one does.
        $filters = self::createStub(MediaFilterRuleResolver::class);
        $filters->method('resolveFilterRulesWithErrorsFromContext')->willReturnCallback(
            static fn(array $context): array => ['rules' => $context['temp_filter_rules'] ?? [], 'errors' => [], 'missing' => [], 'missing_details' => [], 'unreadable' => [], 'unusable_managers' => []],
        );
        $context = self::createStub(MediaTableContextResolver::class);
        $context->method('resolveTableContext')->willReturnCallback(fn(): Result => Result::successWithArray([
            'visible_column_keys' => ['file.filename'],
            'visible_column_configs' => [['key' => 'file.filename']],
            'resolved_column_preset_id' => 'fixture',
            'temp_filter_rules' => $this->tempFilterRules,
        ]));
        $enricher = self::createStub(MediaRowEnricher::class);
        foreach (['resolveMediaManagerLookupColumns', 'resolveFileColumnLookups', 'resolveMultiTrackColumns', 'resolvePlexNotSentColumns', 'resolveEpisodeOrderColumn', 'resolveStyleMatchSets'] as $method) {
            $enricher->method($method)->willReturnCallback(static fn(array $rows): array => $rows);
        }
        $lookups = self::createStub(MediaManagerLookupRepository::class);
        $lookups->method('loadTagMapsByType')->willReturn(Result::successWithArray([]));
        $lookups->method('loadCustomFormatMapsByType')->willReturn(Result::successWithArray([]));
        $browser = new MediaTableService(
            $logger,
            $handler,
            $table,
            new MediaDetailRepository(new \App\Core\Utils\SystemMonotonicClock(), $main, $logger, $factory),
            self::createStub(FileHistoryRepository::class),
            self::createStub(FolderGrowthRepository::class),
            self::createStub(DistinctFilterValueRepository::class),
            $libraries,
            self::createStub(TaskCatalogRepository::class),
            $lookups,
            $resolver,
            $filters,
            $enricher,
            $context,
            new FilterVocabularyProvider($libraries, $context, $handler, new MediaServerGroupVisibility(StubConnectionRegistry::empty()->providers()), self::createStub(LibraryRegistry::class)),
            self::createStub(FieldPopulationRepository::class),
            self::createStub(GeneralSearchRepository::class),
            new StyleEvaluatorFactory(new MediaServerGroupVisibility(StubConnectionRegistry::empty()->providers()), self::createStub(ExtensionGroupService::class), self::createStub(\App\Library\Libraries\LibraryRepository::class)),
            self::createStub(Config::class),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            \Tests\Support\Web\TitleArtworkUrlsFactory::withoutProviders(self::createStub(\App\Core\Database\MainDatabase::class), self::createStub(\App\Connections\Registry\ConnectionRegistry::class)),
            \Tests\Support\Web\TitleProviderCreditsFactory::withoutProviders(self::createStub(\App\Core\Database\MainDatabase::class)),
            self::createStub(\App\Connections\Registry\ConnectionRegistry::class),
            \Tests\Support\MetadataProvider\FixedNfoIds::none(),
            self::createStub(\App\Web\Services\FolderValues::class),
            self::createStub(\App\Web\Services\TitleCards::class),
            new \App\MetadataProvider\MetadataProviderGoneMatches(new \App\MetadataProvider\MetadataProviderTitlesRegistry([]), self::createStub(\App\MetadataProvider\Repositories\MetadataProviderConversionAbsenceRepository::class), new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class))),
            new \App\MetadataProvider\MetadataProviderDeclines(new \App\MetadataProvider\MetadataProviderTitlesRegistry([]), self::createStub(\App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository::class), new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class))),
        );
        $this->settingsConfig = $this->settingsConfig();
        $this->settings = $settings;
        $this->service = new MediaTreeService($browser, $libraries, $resolver, $this->webSettings($settings, $this->settingsConfig), $handler, $logger, \Tests\Support\Files\ProbeGuardFactory::probesEverything());
        $this->insert('INSERT INTO libraries (id, name) VALUES (?, ?)', [1, 'One']);
        $this->insert('INSERT INTO libraries (id, name) VALUES (?, ?)', [2, 'Two']);
        $this->insert('INSERT INTO library_paths (library_id, path) VALUES (?, ?)', [1, $this->library]);
        $this->insert('INSERT INTO library_paths (library_id, path) VALUES (?, ?)', [2, $this->otherLibrary]);
    }

    protected function tearDown(): void
    {
        $this->db->close();
        parent::tearDown();
    }

    /** Roots retain library scope and the table context without fetching file rows. */
    public function testRootPayloadKeepsSelectedLibraryAndColumnContext(): void
    {
        $payload = $this->payload('', '2');
        $vars = $payload['tree_table_vars'];
        self::assertSame([
            false,
            [],
            [$this->rootFolder($this->otherLibrary, false)],
            ['page' => 1, 'per_page' => 'all', 'total_rows' => 1, 'returned_rows' => 1, 'total_pages' => 1, 'mode' => 'tree', 'filter_narrows' => false],
            'tree',
            ['file.filename'],
            [['key' => 'file.filename']],
            2,
            'fixture',
            '',
            [$this->library, $this->otherLibrary],
        ], [
            $payload['defer_initial_table_fetch'], $vars['rows'], $vars['treeRows'], $vars['meta'],
            is_array($vars['state']) ? $vars['state']['view'] : null, $vars['visibleColumnKeys'], $vars['visibleColumnConfigs'],
            $vars['treeLibraryId'], $vars['treeColumnPresetId'],
            $vars['treePathPrefix'], $vars['libraryPaths'],
        ]);
    }

    /** An unscoped root lists every configured library path in path order. */
    public function testAllLibraryRootsAppearInPathOrder(): void
    {
        self::assertSame([
            $this->rootFolder($this->library, false),
            $this->rootFolder($this->otherLibrary, false),
        ], $this->payload()['tree_table_vars']['treeRows']);
    }

    /** A path outside the library boundary falls back to configured roots. */
    public function testOutsidePathIsDroppedBeforeBuildingTheTree(): void
    {
        $payload = $this->payload($this->library . ' Extra', '1');
        self::assertSame([
            '', [$this->rootFolder($this->library, false)],
        ], [$payload['tree_table_vars']['treePathPrefix'], $payload['tree_table_vars']['treeRows']]);
    }

    /** An empty library has no children, and an install without paths has no roots. */
    public function testEmptyLibrariesAndMissingLibraryPathsProduceNoInventedRows(): void
    {
        $empty = $this->payload($this->library)['tree_table_vars']['treeRows'];
        $this->db->exec('DELETE FROM library_paths');
        self::assertSame([
            [$this->rootFolder($this->library, true)], [],
        ], [$empty, $this->payload()['tree_table_vars']['treeRows']]);
    }

    /**
     * Immediate children put visible folders before direct files and exclude deleted files. A
     * dot-named title is a folder the scan indexes, and a NAS recycle bin is not.
     */
    public function testImmediateChildrenUseFilesystemFoldersAndLiveDirectFiles(): void
    {
        mkdir($this->library . '/Zulu');
        mkdir($this->library . '/alpha');
        mkdir($this->library . '/.hack SIGN');
        mkdir($this->library . '/#recycle');
        $this->seedFile('old.mkv', 1, '2025-01-01 00:00:00');
        $this->seedFile('new.mkv', 1, '2025-01-02 00:00:00');
        $this->seedFile('missing.mkv', 1, '2025-01-03 00:00:00', onDisk: false);
        $this->seedFile('alpha/nested.mkv');
        $this->seedFile('deleted.mkv', deleted: true);
        $this->seedFile('foreign.mkv', 2);
        self::assertSame([
            ['folder', $this->library, 1, '', true, null, 0, $this->library],
            ['folder', '.hack SIGN', 2, $this->library, false, null, 0, $this->library . '/' . '.hack SIGN'],
            ['folder', 'alpha', 2, $this->library, false, null, 0, $this->library . '/' . 'alpha'],
            ['folder', 'Zulu', 2, $this->library, false, null, 0, $this->library . '/' . 'Zulu'],
            ['file', 'missing.mkv', 2, $this->library, null, true, null, $this->library . '/' . 'missing.mkv'],
            ['file', 'new.mkv', 2, $this->library, null, true, null, $this->library . '/' . 'new.mkv'],
            ['file', 'old.mkv', 2, $this->library, null, true, null, $this->library . '/' . 'old.mkv'],
        ], $this->rowSummary($this->payload($this->library, '1')));
    }

    /** Inside a title the tree hides a dot folder, as the scan does. */
    public function testADotFolderInsideATitleIsNotListed(): void
    {
        mkdir($this->library . '/Show/.actors', 0777, true);
        mkdir($this->library . '/Show/Season 01');
        self::assertSame([
            ['folder', $this->library . '/Show', 1, '', true, null, 0, $this->library . '/Show'],
            ['folder', 'Season 01', 2, $this->library . '/Show', false, null, 0, $this->library . '/Show/Season 01'],
        ], $this->rowSummary($this->payload($this->library . '/Show')));
    }

    /**
     * A listing marks no file missing from disk, because Check Files on Disk asks about the
     * rows in view once scrolling rests rather than while the folder opens.
     */
    public function testImmediateChildrenMarkNoFileMissing(): void
    {
        $this->seedFile('missing.mkv', onDisk: false);
        self::assertSame([
            ['folder', $this->library, 1, '', true, null, 0, $this->library],
            ['file', 'missing.mkv', 2, $this->library, null, true, null, $this->library . '/' . 'missing.mkv'],
        ], $this->rowSummary($this->payload($this->library, '1')));
    }

    /** A pre-expanded title marks no file missing from disk either. */
    public function testTitleExpansionMarksNoFileMissing(): void
    {
        $title = $this->seedTitle('Show');
        $this->insert('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)', ['ui.tree_title_pre_expand_depth', '2']);
        $this->webSettings($this->settings, $this->settingsConfig);
        $this->seedFile('Show/Season 01/missing.mkv', onDisk: false);
        mkdir($title . '/Season 01');
        self::assertSame([
            ['folder', $title, 1, '', true, null, 0, $title],
            ['folder', 'Season 01', 2, $title, true, null, 0, $title . '/' . 'Season 01'],
            ['file', 'missing.mkv', 3, $title . '/Season 01', null, true, null, $title . '/Season 01' . '/' . 'missing.mkv'],
        ], $this->rowSummary($this->payload($title)));
    }

    /** Title expansion emits nested folders in preorder and retains the database file order. */
    #[DataProvider('separators')]
    public function testTitleExpansionPinsNestingOrderingAndNormalizedPaths(string $separator): void
    {
        $title = $this->seedTitle('Amélie Show');
        $this->insert('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)', ['ui.tree_title_pre_expand_depth', '2']);
        $this->webSettings($this->settings, $this->settingsConfig);
        $this->seedFile('Amélie Show/zeta/Episode 2.mkv');
        $this->seedFile('Amélie Show/Bravo/Episode 1.mkv');
        $this->seedFile('Amélie Show/alpha/Deep/Épisode 3.mkv');
        $this->seedFile('Amélie Show/alpha/Deep/More/hidden.mkv');
        $this->seedFile('Amélie Show/old.mkv', 1, '2025-01-01 00:00:00');
        $this->seedFile('Amélie Show/new.mkv', 1, '2025-01-02 00:00:00', onDisk: false);
        $this->seedFile('Amélie Show/deleted-only/deleted.mkv', deleted: true);
        $this->seedFile('Amélie Show/foreign-only/foreign.mkv', 2);
        $path = str_replace('/', $separator, $title) . $separator;
        self::assertSame([
            ['folder', $title, 1, '', true, null, 0, $title],
            ['folder', 'alpha', 2, $title, true, null, 0, $title . '/' . 'alpha'],
            ['folder', 'Deep', 3, $title . '/alpha', true, null, 0, $title . '/alpha' . '/' . 'Deep'],
            ['folder', 'More', 4, $title . '/alpha/Deep', false, null, 0, $title . '/alpha/Deep' . '/' . 'More'],
            ['file', 'Épisode 3.mkv', 4, $title . '/alpha/Deep', null, true, null, $title . '/alpha/Deep' . '/' . 'Épisode 3.mkv'],
            ['folder', 'Bravo', 2, $title, true, null, 0, $title . '/' . 'Bravo'],
            ['file', 'Episode 1.mkv', 3, $title . '/Bravo', null, true, null, $title . '/Bravo' . '/' . 'Episode 1.mkv'],
            ['folder', 'zeta', 2, $title, true, null, 0, $title . '/' . 'zeta'],
            ['file', 'Episode 2.mkv', 3, $title . '/zeta', null, true, null, $title . '/zeta' . '/' . 'Episode 2.mkv'],
            ['file', 'new.mkv', 2, $title, null, true, null, $title . '/' . 'new.mkv'],
            ['file', 'old.mkv', 2, $title, null, true, null, $title . '/' . 'old.mkv'],
        ], $this->rowSummary($this->payload($path, '1')));
    }

    /** A temporary filter narrows a pre-expanded title jump, whose rows carry their match. */
    public function testTitleExpansionAppliesTheTemporaryFilter(): void
    {
        $title = $this->seedTitle('Show');
        $this->insert('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)', ['ui.tree_title_pre_expand_depth', '2']);
        $this->webSettings($this->settings, $this->settingsConfig);
        $this->seedFile('Show/Season 01/Episode 1.mkv');
        $this->seedFile('Show/Season 01/Episode 2.mkv');
        $this->tempFilterRules = [['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['Episode 1'], 'enabled' => true]];

        $payload = $this->payload($title, '1');
        $files = array_values(array_filter(
            (array) $payload['tree_table_vars']['treeRows'],
            static fn(mixed $row): bool => is_array($row) && ($row['type'] ?? '') === 'file',
        ));

        self::assertSame([['Episode 1.mkv', true]], array_map(
            static fn(array $row): array => [$row['filename'] ?? null, $row['filter_match'] ?? null],
            $files,
        ));
        $meta = $payload['tree_table_vars']['meta'] ?? null;
        self::assertIsArray($meta);
        self::assertTrue($meta['filter_narrows'] ?? null);
    }

    /**
     * A jump to a folder whose files the filter leaves out says so under the root, as opening
     * the folder in the tree does, rather than opening it blank.
     */
    public function testAJumpToAFolderTheFilterEmptiesSaysSo(): void
    {
        $this->seedFile('Loose/clip.mkv');
        $this->tempFilterRules = [['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['nothing like it'], 'enabled' => true]];
        $folder = $this->library . '/Loose';

        self::assertSame([
            ['folder', $folder, 1, '', true, null, 0, $folder],
            ['filter-empty', null, 2, $folder, null, null, null, null],
        ], $this->rowSummary($this->payload($folder, '1')));
    }

    /** A pre-expanded title the filter empties says so too. */
    public function testAJumpToATitleTheFilterEmptiesSaysSo(): void
    {
        $title = $this->seedTitle('Show');
        $this->insert('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)', ['ui.tree_title_pre_expand_depth', '2']);
        $this->webSettings($this->settings, $this->settingsConfig);
        $this->seedFile('Show/Season 01/Episode 1.mkv');
        $this->tempFilterRules = [['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['nothing like it'], 'enabled' => true]];

        self::assertSame([
            ['folder', $title, 1, '', true, null, 0, $title],
            ['filter-empty', null, 2, $title, null, null, null, null],
        ], $this->rowSummary($this->payload($title, '1')));
    }

    /**
     * A jump to a folder the scan has not reached lists its files from disk as placeholders
     * under the root, as opening the folder in the tree does.
     */
    public function testAJumpToAnUnscannedFolderListsItsFilesFromDisk(): void
    {
        $folder = $this->library . '/Fresh';
        mkdir($folder);
        file_put_contents($folder . '/new episode.mkv', 'x');

        $payload = $this->payload($folder, '1');

        self::assertSame([
            ['folder', $folder, 1, '', true, null, 0, $folder],
            ['file', 'new episode.mkv', 2, $folder, null, true, 1, $folder . '/new episode.mkv'],
        ], $this->rowSummary($payload));
        $rows = $payload['tree_table_vars']['treeRows'];
        self::assertIsArray($rows);
        $placeholder = $rows[1] ?? null;
        self::assertIsArray($placeholder);
        self::assertTrue($placeholder['is_placeholder'] ?? null);
    }

    /** A jump to an empty folder with no filter opens it empty. */
    public function testAJumpToAnEmptyFolderListsNothingUnderIt(): void
    {
        $folder = $this->library . '/Empty';
        mkdir($folder);

        self::assertSame([
            ['folder', $folder, 1, '', true, null, 0, $folder],
        ], $this->rowSummary($this->payload($folder, '1')));
    }

    /** A saved zero depth limits a title jump to immediate children. */
    public function testDisabledExpansionDoesNotIncludeNestedFiles(): void
    {
        $title = $this->seedTitle('Show');
        $this->seedFile('Show/Season 01/episode.mkv');
        $this->seedFile('Show/trailer.mkv');
        mkdir($title . '/Extras');
        $this->insert('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)', ['ui.tree_title_pre_expand_depth', '0']);
        $this->webSettings($this->settings, $this->settingsConfig);
        self::assertSame([
            ['folder', $title, 1, '', true, null, 0, $title],
            ['folder', 'Extras', 2, $title, false, null, 0, $title . '/' . 'Extras'],
            ['folder', 'Season 01', 2, $title, false, null, 0, $title . '/' . 'Season 01'],
            ['file', 'trailer.mkv', 2, $title, null, true, null, $title . '/' . 'trailer.mkv'],
        ], $this->rowSummary($this->payload($title)));
    }

    /**
     * The files a tree jump renders follow the header's sort, on a plain folder and inside a
     * pre-expanded title.
     *
     * @param array<string, string> $sort
     * @param list<string> $expected
     */
    #[DataProvider('rootSorts')]
    public function testRootFilesFollowTheRequestedSort(array $sort, array $expected): void
    {
        $title = $this->seedTitle('Show');
        $this->insert('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)', ['ui.tree_title_pre_expand_depth', '2']);
        $this->webSettings($this->settings, $this->settingsConfig);
        $this->seedFile('Show/b.mkv', 1, '2025-01-01 00:00:00');
        $this->seedFile('Show/a.mkv', 1, '2025-01-02 00:00:00');
        $this->seedFile('Show/c.mkv', 1, '2025-01-03 00:00:00');
        $this->seedFile('y.mkv', 1, '2025-01-01 00:00:00');
        $this->seedFile('x.mkv', 1, '2025-01-02 00:00:00');
        $files = [];
        foreach ([$this->payload($title, '', $sort), $this->payload($this->library, '', $sort)] as $payload) {
            foreach ($this->rowSummary($payload) as $row) {
                if ($row[0] === 'file') {
                    $files[] = $row[1];
                }
            }
        }

        self::assertSame($expected, $files);
    }

    /** @return array<string, array{array<string, string>, list<string>}> */
    public static function rootSorts(): array
    {
        return [
            'file name ascending' => [['sort' => 'filename', 'dir' => 'asc'], ['a.mkv', 'b.mkv', 'c.mkv', 'x.mkv', 'y.mkv']],
            'file name descending' => [['sort' => 'filename', 'dir' => 'desc'], ['c.mkv', 'b.mkv', 'a.mkv', 'y.mkv', 'x.mkv']],
            'date added, oldest first' => [['sort' => 'created_at', 'dir' => 'asc'], ['b.mkv', 'a.mkv', 'c.mkv', 'y.mkv', 'x.mkv']],
        ];
    }

    /** A grouping folder at title depth stays immediate without a title identity row. */
    public function testGroupingFolderAtTitleDepthDoesNotExpandRecursively(): void
    {
        $this->seedFile('Group/Show/Season 01/episode.mkv');
        self::assertSame([
            ['folder', $this->library . '/Group', 1, '', true, null, 0, $this->library . '/Group'],
            ['folder', 'Show', 2, $this->library . '/Group', false, null, 0, $this->library . '/Group' . '/' . 'Show'],
        ], $this->rowSummary($this->payload($this->library . '/Group')));
    }

    /** A path in another configured library passes the guard while file queries retain the selected scope. */
    public function testCrossLibraryPathDoesNotExposeFilesFromTheOtherLibrary(): void
    {
        file_put_contents($this->otherLibrary . '/other.mkv', 'x');
        $this->insert('INSERT INTO media_files (filename, file_path, library_id, file_extension, file_size, file_mtime, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', ['other.mkv', $this->otherLibrary . '/other.mkv', 2, 'mkv', 1, 0, '2025-01-01 00:00:00']);
        self::assertSame([
            $this->rootFolder($this->otherLibrary, true),
        ], $this->payload($this->otherLibrary, '1')['tree_table_vars']['treeRows']);
    }

    /** Unicode placeholders carry normalized paths, file metadata, and provisional identity. */
    #[DataProvider('separators')]
    public function testUnicodePlaceholdersAcceptBothSeparators(string $separator): void
    {
        mkdir($this->library . '/Épisodes');
        file_put_contents($this->library . '/Amélie.MKV', 'hello');
        touch($this->library . '/Amélie.MKV', 1_700_000_000);
        $rows = $this->service->buildPlaceholderTreeRows(str_replace('/', $separator, $this->library) . $separator, 5);
        self::assertSame([
            ['folder', 'Épisodes', $this->library . '/Épisodes', null, 0, 5, true, null, null, null, null],
            ['file', 'Amélie.MKV', $this->library . '/Amélie.MKV', $this->library . '/Amélie.MKV', 1, 5, true, true, 0, 5, 1_700_000_000],
        ], array_map(static fn(array $row): array => [
            $row['type'], $row['item_name'], $row['full_path'], $row['file_path'] ?? null,
            $row['file_count'], $row['depth'], $row['is_placeholder'], $row['exists'] ?? null,
            $row['id'] ?? null, $row['file_size'] ?? null, $row['file_mtime'] ?? null,
        ], $rows));
    }

    /**
     * A backslash separates folders only on Windows. Elsewhere it is a character of a name,
     * so a backslash spelling names another folder there.
     *
     * @return array<string, array{string}>
     */
    public static function separators(): array
    {
        return PHP_OS_FAMILY === 'Windows'
            ? ['forward slash' => ['/'], 'backslash' => ['\\']]
            : ['forward slash' => ['/']];
    }

    /**
     * Returns the tree payload for a browser request through the public service boundary.
     * @param array<string, string> $sort the request's `sort` and `dir`
     * @return array{defer_initial_table_fetch: mixed, tree_table_vars: array<array-key, mixed>}
     */
    private function payload(string $path = '', string $libraries = '', array $sort = []): array
    {
        $result = $this->service->buildTreeRootPayload(MediaQueryState::fromRequest(new Request('GET', '/media', [
            'path' => $path, 'library_ids' => $libraries, 'view' => 'tree',
        ] + $sort)));
        if ($result->isFailure()) {
            self::fail($result->getMessage());
        }
        $payload = $result->getValue();
        $vars = $payload['tree_table_vars'] ?? null;
        if (!is_array($vars)) {
            self::fail('The tree payload requires table variables.');
        }
        return ['defer_initial_table_fetch' => $payload['defer_initial_table_fetch'] ?? null, 'tree_table_vars' => $vars];
    }

    /**
     * Returns the root row contract for configured roots and path jumps.
     * @return array<string, mixed>
     */
    private function rootFolder(string $path, bool $jump): array
    {
        $row = [
            'type' => 'folder', 'item_name' => $path, 'full_path' => $path, 'file_count' => 0,
            'depth' => 1, 'parent_path' => '', 'is_library_root' => true,
        ];
        if (!$jump) {
            $row['is_hard_drive_icon'] = true;
        }
        if ($jump) {
            $row['pre_expanded'] = true;
        }
        return $row;
    }

    /**
     * Projects the tree fields that control ordering, indentation, expansion, and folder badges.
     * @param array{tree_table_vars: array<array-key, mixed>} $payload
     * @return list<list<mixed>>
     */
    private function rowSummary(array $payload): array
    {
        $rows = $payload['tree_table_vars']['treeRows'];
        if (!is_array($rows)) {
            self::fail('The tree payload requires rows.');
        }
        $summary = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                self::fail('Each tree row requires named fields.');
            }
            $summary[] = [
                $row['type'], $row['item_name'] ?? $row['filename'] ?? null, $row['depth'], $row['parent_path'],
                $row['pre_expanded'] ?? null, $row['exists'] ?? null, $row['file_count'] ?? null, $row['full_path'] ?? $row['file_path'] ?? null,
            ];
        }
        return $summary;
    }

    /** Creates a title identity at the configured title depth. */
    private function seedTitle(string $name): string
    {
        $path = $this->library . '/' . $name;
        mkdir($path);
        $this->insert('INSERT INTO media_titles (title, title_path, created_at, updated_at) VALUES (?, ?, ?, ?)', [
            $name, $path, '2025-01-01 00:00:00', '2025-01-01 00:00:00',
        ]);
        return $path;
    }

    /** Seeds a file row and optionally its on-disk counterpart. */
    private function seedFile(string $relative, int $libraryId = 1, string $created = '2025-01-01 00:00:00', bool $deleted = false, bool $onDisk = true): void
    {
        $path = $this->library . '/' . $relative;
        if ($onDisk) {
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, 'x');
        }
        $this->insert('INSERT INTO media_files (filename, file_path, library_id, created_at, deleted_at, file_extension, file_size, file_mtime) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [
            basename($path), $path, $libraryId, $created, $deleted ? $created : null, 'mkv', 1, 0,
        ]);
    }

    /**
     * Executes bound fixture writes on the disposable database.
     * @param list<string|int|null> $values
     */
    private function insert(string $sql, array $values): void
    {
        $statement = $this->db->prepare($sql);
        if ($statement === false) {
            Result::databaseFailure($this->db->lastErrorMsg())->log(new ResultHandler(self::createStub(LoggerInterface::class)), __METHOD__);
            self::fail($this->db->lastErrorMsg());
        }
        foreach ($values as $index => $value) {
            $statement->bindValue($index + 1, $value, is_int($value) ? SQLITE3_INTEGER : ($value === null ? SQLITE3_NULL : SQLITE3_TEXT));
        }
        $statement->execute();
        $statement->close();
    }
}
