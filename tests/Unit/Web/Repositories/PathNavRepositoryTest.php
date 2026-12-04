<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Config\AppSettingsRepository;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ResultSubtype;
use App\Web\Repositories\FavoriteSaveRefusal;
use App\Web\Repositories\PathNavRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

final class PathNavRepositoryTest extends TestCase
{
    use \Tests\Support\Config\BuildsWebSettings;

    use AssertsResults;

    private \App\Config\Config $settingsConfig;
    private SqliteConnection $db;
    private AppSettingsRepository $appSettingsRepository;
    private PathNavRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('PRAGMA journal_mode=WAL');
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS app_settings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                setting_key TEXT NOT NULL UNIQUE,
                setting_value TEXT NOT NULL,
                value_type TEXT NOT NULL DEFAULT 'string',
                category TEXT NOT NULL DEFAULT 'general',
                description TEXT,
                deleted_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);

        $versionedCache = self::createStub(\App\Core\Cache\VersionedCache::class);
        $versionedCache->method('bump')->willReturn(\App\Core\Models\Result::successWithInt(0));

        $this->appSettingsRepository = new AppSettingsRepository(
            $libraryDb,
            $logger,
            new SqliteRunnerFactory(),
            $versionedCache,
            new \App\Core\Utils\ResultHandler($logger),
        );
        $this->settingsConfig = $this->settingsConfig();
        $this->repository = new PathNavRepository($this->appSettingsRepository, $this->webSettings($this->appSettingsRepository, $this->settingsConfig));
    }

    protected function tearDown(): void
    {
        $this->db->close();
        parent::tearDown();
    }

    public function testFavoritesAreEmptyByDefault(): void
    {
        self::assertSame([], $this->repository->loadFavorites());
    }

    public function testPersistAndLoadFavoritesRoundTrips(): void
    {
        $favorites = [
            ['id' => '1', 'path' => '/media/Movies', 'label' => 'Movies', 'icon' => 'fa-film', 'group' => ''],
            ['id' => '2', 'path' => '/media/Anime', 'label' => 'Anime', 'icon' => 'fa-folder', 'group' => 'Video'],
        ];

        self::assertTrue($this->repository->persistFavorites($favorites)->isSuccess());

        $loaded = $this->repository->loadFavorites();
        self::assertCount(2, $loaded);
        self::assertSame('/media/Movies', $loaded[0]['path']);
        self::assertSame('Anime', $loaded[1]['label']);
        self::assertSame('Video', $loaded[1]['group']);
    }

    public function testLoadFavoritesNormalizesMissingFields(): void
    {
        // Persist a partial entry; loader should fill the missing keys with ''.
        self::assertTrue($this->repository->persistFavorites([['path' => '/media/X']])->isSuccess());

        $loaded = $this->repository->loadFavorites();
        self::assertSame(
            ['id' => '', 'path' => '/media/X', 'label' => '', 'icon' => 'fa-folder', 'group' => ''],
            $loaded[0],
        );
    }

    public function testSaveFavoriteCreatesANormalizedEntryAndReturnsTheSavedList(): void
    {
        $saved = self::assertSucceeded($this->repository->saveFavorite('', ' T:\\Movies\\ ', ' Movies ', ' fa-film ', ' Video '));

        self::assertCount(1, $saved);
        self::assertNotSame('', $saved[0]['id']);
        self::assertSame('T:/Movies', $saved[0]['path']);
        self::assertSame('Movies', $saved[0]['label']);
        self::assertSame('fa-film', $saved[0]['icon']);
        self::assertSame('Video', $saved[0]['group']);
        self::assertSame($saved, $this->repository->loadFavorites());
    }

    public function testSaveFavoriteEditsInPlaceEvenAtTheLimit(): void
    {
        self::assertSucceeded($this->appSettingsRepository->upsertRaw('path_nav.favorites_max', '2'));
        $this->webSettings($this->appSettingsRepository, $this->settingsConfig);
        self::assertSucceeded($this->repository->persistFavorites([
            ['id' => 'first', 'path' => '/old', 'label' => 'Old', 'icon' => 'fa-folder', 'group' => ''],
            ['id' => 'second', 'path' => '/other', 'label' => '', 'icon' => 'fa-film', 'group' => ''],
        ]));

        $saved = self::assertSucceeded($this->repository->saveFavorite('first', 'T:\\New\\', 'New', 'fa-star', 'Video'));

        self::assertSame(['first', 'second'], array_column($saved, 'id'));
        self::assertSame(['id' => 'first', 'path' => 'T:/New', 'label' => 'New', 'icon' => 'fa-star', 'group' => 'Video'], $saved[0]);
        self::assertSame('/other', $saved[1]['path']);
        self::assertSame($saved, $this->repository->loadFavorites());
    }

    #[DataProvider('favoriteRefusals')]
    public function testSaveFavoriteRefusesInvalidChangesWithoutWriting(
        string $id,
        string $path,
        FavoriteSaveRefusal $reason,
        string $message,
    ): void {
        self::assertSucceeded($this->appSettingsRepository->upsertRaw('path_nav.favorites_max', '2'));
        $this->webSettings($this->appSettingsRepository, $this->settingsConfig);
        self::assertSucceeded($this->repository->persistFavorites([
            ['id' => 'first', 'path' => 'T:\\Movies\\', 'icon' => 'fa-film'],
            ['id' => 'second', 'path' => '/other', 'icon' => 'fa-folder'],
        ]));
        $before = $this->repository->loadFavorites();

        $result = $this->repository->saveFavorite($id, $path, 'Changed', 'fa-star', 'Video');

        self::assertTrue($result->isFailure());
        self::assertSame(ResultSubtype::InvalidArgumentFailure, $result->getSubtype());
        self::assertSame(LogLevel::Notice, $result->getLogLevel());
        self::assertSame($reason, $result->getFailureReason());
        self::assertSame($message, $result->getMessage());
        self::assertSame($before, $this->repository->loadFavorites());
    }

    /** @return array<string, array{string, string, FavoriteSaveRefusal, string}> */
    public static function favoriteRefusals(): array
    {
        return [
            'empty create' => ['', ' ', FavoriteSaveRefusal::EmptyPath, 'Path is required.'],
            'empty edit' => ['first', ' ', FavoriteSaveRefusal::EmptyPath, 'Path is required.'],
            'normalized empty' => ['', '/', FavoriteSaveRefusal::EmptyPath, 'Path is required.'],
            'duplicate create' => ['', 'T:/Movies/', FavoriteSaveRefusal::DuplicatePath, 'That folder is already a favorite.'],
            'duplicate edit' => ['second', 'T:/Movies', FavoriteSaveRefusal::DuplicatePath, 'That folder is already a favorite.'],
            'create at cap' => ['', '/new', FavoriteSaveRefusal::LimitReached, 'Favorites limit reached (2).'],
            'missing edit' => ['missing', '/new', FavoriteSaveRefusal::NotFound, 'Favorite not found.'],
        ];
    }

    public function testEditingAFavoriteCanKeepItsOwnPath(): void
    {
        self::assertSucceeded($this->repository->persistFavorites([['id' => 'first', 'path' => 'T:/Movies']]));

        $saved = self::assertSucceeded($this->repository->saveFavorite('first', 'T:\\Movies\\', 'Renamed', 'fa-film', ''));

        self::assertCount(1, $saved);
        self::assertSame('T:/Movies', $saved[0]['path']);
        self::assertSame('Renamed', $saved[0]['label']);
    }

    public function testStoredDuplicateFavoritesKeepRendering(): void
    {
        self::assertSucceeded($this->repository->persistFavorites([
            ['id' => 'first', 'path' => '/movies'],
            ['id' => 'second', 'path' => '/movies'],
        ]));

        self::assertSame(['first', 'second'], array_column($this->repository->loadFavorites(), 'id'));
    }

    public function testRemoveFavoriteReturnsAndPersistsTheRemainingList(): void
    {
        self::assertSucceeded($this->repository->persistFavorites([
            ['id' => 'first', 'path' => '/movies', 'icon' => 'fa-film'],
            ['id' => 'second', 'path' => '/tv', 'icon' => 'fa-folder'],
        ]));

        $remaining = self::assertSucceeded($this->repository->removeFavorite('first'));

        self::assertSame(['second'], array_column($remaining, 'id'));
        self::assertSame($remaining, $this->repository->loadFavorites());
        self::assertSame($remaining, self::assertSucceeded($this->repository->removeFavorite('missing')));
        self::assertSame([], self::assertSucceeded($this->repository->removeFavorite('second')));
        self::assertSame([], $this->repository->loadFavorites());
    }

    public function testClearRecentPathsPersistsAnEmptyList(): void
    {
        self::assertSucceeded($this->repository->addRecentPath('/movies'));
        self::assertSucceeded($this->repository->clearRecentPaths());

        self::assertSame([], $this->repository->loadRecentPaths());
        $setting = self::assertSucceeded($this->appSettingsRepository->getByKey(PathNavRepository::RECENT_PATHS_KEY));
        self::assertSame([], $setting['value']);
    }

    public function testRecentPathsDeduplicateNormalizedStoredEntriesAndRefreshTheTimestamp(): void
    {
        self::assertSucceeded($this->repository->persistRecentPaths([
            ['path' => '/other', 'at' => 1],
            ['path' => 'T:\\Movies\\', 'at' => 2],
            ['path' => 'T:/Movies/', 'at' => 3],
            ['path' => 'T:/movies', 'at' => 4],
        ]));

        self::assertSucceeded($this->repository->addRecentPath(' T:\\Movies\\ '));

        $recent = $this->repository->loadRecentPaths();
        self::assertSame(['T:/Movies', '/other', 'T:/movies'], array_column($recent, 'path'));
        self::assertGreaterThan(3, $recent[0]['at']);
        self::assertSame(1, $recent[1]['at']);
        self::assertSame(4, $recent[2]['at']);
    }

    #[DataProvider('emptyRecentPaths')]
    public function testAnEmptyRecentPathWritesNothing(string $path): void
    {
        self::assertSucceeded($this->repository->addRecentPath($path));

        self::assertSame([], self::assertSucceeded($this->appSettingsRepository->getByKey(PathNavRepository::RECENT_PATHS_KEY)));
    }

    public function testAnEmptyRecentPathLeavesExistingHistoryUntouched(): void
    {
        self::assertSucceeded($this->repository->addRecentPath('/movies'));
        $before = $this->repository->loadRecentPaths();
        $this->db->exec("CREATE TRIGGER refuse_writes BEFORE INSERT ON app_settings BEGIN SELECT RAISE(ABORT, 'blocked'); END");

        self::assertSucceeded($this->repository->addRecentPath(' '));

        self::assertSame($before, $this->repository->loadRecentPaths());
    }

    /** @return array<string, array{string}> */
    public static function emptyRecentPaths(): array
    {
        return ['empty' => [''], 'whitespace' => ['   '], 'normalized empty' => ['/']];
    }

    public function testRecentPathsHonorTheConfiguredCap(): void
    {
        self::assertSucceeded($this->appSettingsRepository->upsertRaw('path_nav.recent_paths_max', '2'));
        $this->webSettings($this->appSettingsRepository, $this->settingsConfig);
        foreach (['/first', '/second', '/third'] as $path) {
            self::assertSucceeded($this->repository->addRecentPath($path));
        }

        self::assertSame(['/third', '/second'], array_column($this->repository->loadRecentPaths(), 'path'));
    }

    /** @param 'create'|'edit'|'remove'|'add recent'|'clear recent' $operation */
    #[DataProvider('pathListWrites')]
    public function testPathListWritesPropagatePersistenceFailures(string $operation): void
    {
        self::assertSucceeded($this->repository->persistFavorites([['id' => 'first', 'path' => '/movies']]));
        self::assertSucceeded($this->repository->addRecentPath('/movies'));
        $favorites = $this->repository->loadFavorites();
        $recent = $this->repository->loadRecentPaths();
        $this->db->exec("CREATE TRIGGER refuse_writes BEFORE INSERT ON app_settings BEGIN SELECT RAISE(ABORT, 'blocked'); END");

        $result = match ($operation) {
            'create' => $this->repository->saveFavorite('', '/new', '', '', ''),
            'edit' => $this->repository->saveFavorite('first', '/new', '', '', ''),
            'remove' => $this->repository->removeFavorite('first'),
            'add recent' => $this->repository->addRecentPath('/new'),
            'clear recent' => $this->repository->clearRecentPaths(),
        };

        self::assertTrue($result->isFailure());
        self::assertSame(ResultSubtype::DatabaseFailure, $result->getSubtype());
        self::assertStringContainsString('blocked', $result->getMessage());
        self::assertSame($favorites, $this->repository->loadFavorites());
        self::assertSame($recent, $this->repository->loadRecentPaths());
    }

    /** @return array<string, array{'create'|'edit'|'remove'|'add recent'|'clear recent'}> */
    public static function pathListWrites(): array
    {
        return [
            'create' => ['create'], 'edit' => ['edit'], 'remove' => ['remove'],
            'add recent' => ['add recent'], 'clear recent' => ['clear recent'],
        ];
    }

    #[DataProvider('iconSpecsAndTheirStoredForm')]
    public function testFavoriteIconsAreNormalizedOnSaveAndRead(string $given, string $stored): void
    {
        $data = self::assertSucceeded($this->repository->saveFavorite('', '/tv', '', $given, ''));

        self::assertSame($stored, $data[0]['icon']);
        self::assertSucceeded($this->repository->persistFavorites([['id' => 'old', 'path' => '/old', 'icon' => $given]]));
        self::assertSame($stored, $this->repository->loadFavorites()[0]['icon']);
    }

    /** @return array<string, array{string, string}> */
    public static function iconSpecsAndTheirStoredForm(): array
    {
        $sixtyFour = 'fa-' . str_repeat('a', 61);
        $sixtyFive = 'fa-' . str_repeat('a', 62);

        return [
            'a plain class'          => ['fa-folder', 'fa-folder'],
            'a multi-word class'     => ['fa-folder-open', 'fa-folder-open'],
            'digits are allowed'     => ['fa-1', 'fa-1'],
            'surrounding space is trimmed off first' => ['  fa-star  ', 'fa-star'],
            'exactly 64 characters is kept' => [$sixtyFour, $sixtyFour],
            'one character past 64 is refused' => [$sixtyFive, 'fa-folder'],

            'the empty icon'         => ['', 'fa-folder'],
            'without the prefix'     => ['folder', 'fa-folder'],
            'a different prefix'     => ['md-folder', 'fa-folder'],
            'uppercase is refused'   => ['fa-Folder', 'fa-folder'],
            'a trailing dash'        => ['fa-folder-', 'fa-folder'],
            'a double dash'          => ['fa-folder--open', 'fa-folder'],
            'a leading dash'         => ['-fa-folder', 'fa-folder'],
            'a class with a space'   => ['fa-solid fa-folder', 'fa-folder'],
            'markup in the class'    => ['fa-x" onerror="alert(1)', 'fa-folder'],
            'a newline past the end' => ["fa-folder\nfa-evil", 'fa-folder'],
        ];
    }

    public function testRecentPathsAreEmptyByDefault(): void
    {
        self::assertSame([], $this->repository->loadRecentPaths());
    }

    public function testAddRecentPathPrependsNewestFirst(): void
    {
        self::assertTrue($this->repository->addRecentPath('/media/A')->isSuccess());
        self::assertTrue($this->repository->addRecentPath('/media/B')->isSuccess());

        $recent = $this->repository->loadRecentPaths();
        self::assertSame('/media/B', $recent[0]['path']);
        self::assertSame('/media/A', $recent[1]['path']);
    }

    public function testAddRecentPathDeduplicatesAndMovesToFront(): void
    {
        self::assertTrue($this->repository->addRecentPath('/media/A')->isSuccess());
        self::assertTrue($this->repository->addRecentPath('/media/B')->isSuccess());
        self::assertTrue($this->repository->addRecentPath('/media/A')->isSuccess());

        $recent = $this->repository->loadRecentPaths();
        self::assertCount(2, $recent);
        self::assertSame('/media/A', $recent[0]['path']);
        self::assertSame('/media/B', $recent[1]['path']);
    }

    public function testAddRecentPathCapsToConfiguredMax(): void
    {
        // The cap is the registry default when the setting is absent.
        $max = (int) SettingsRegistry::SETTING_DEFAULTS['path_nav.recent_paths_max']['default'];
        for ($i = 0; $i < $max + 5; $i++) {
            self::assertTrue($this->repository->addRecentPath('/media/dir' . $i)->isSuccess());
        }

        $recent = $this->repository->loadRecentPaths();
        self::assertCount($max, $recent);
        // The five oldest fell off, so the oldest survivor is dir5.
        self::assertSame('/media/dir' . ($max + 4), $recent[0]['path']);
        self::assertSame('/media/dir5', $recent[$max - 1]['path']);
    }

    public function testDefaultMaximumsFallBackWhenSettingAbsent(): void
    {
        self::assertSame(50, $this->repository->recentPathsMax());
        self::assertSame(50, $this->repository->favoritesMax());
    }

    // Tag pins

    public function testTagPinsAreEmptyByDefault(): void
    {
        self::assertSame([], $this->repository->loadTagPins());
    }

    /**
     * The list is pin order and nothing else, so what comes back is what went in.
     * A key names a tag rather than a row id, which is what makes a rename keep a pin.
     */
    public function testTagPinsRoundTripInPinOrder(): void
    {
        self::assertTrue($this->repository->persistTagPins(['gamma', 'alpha'])->isSuccess());

        self::assertSame(['gamma', 'alpha'], $this->repository->loadTagPins());
    }

    /**
     * A duplicate would show the same tag twice at the top of the panel, and a blank
     * entry would render a row for no tag. Both are dropped on the way out, because a
     * list written by an older build, or by hand, still has to render.
     */
    public function testLoadTagPinsDropsBlanksAndKeepsTheFirstOfARepeatedKey(): void
    {
        self::assertTrue(
            $this->repository->persistTagPins(['anime', '  ', 'kids', 'anime', ''])->isSuccess(),
        );

        self::assertSame(['anime', 'kids'], $this->repository->loadTagPins());
    }

    /** A key surrounded by space is the same key. */
    public function testLoadTagPinsTrimsEachKey(): void
    {
        self::assertTrue($this->repository->persistTagPins(['  anime  '])->isSuccess());

        self::assertSame(['anime'], $this->repository->loadTagPins());
    }

    /**
     * The cap is enforced on both sides. Persist refuses to store more than the
     * maximum, and load refuses to hand back more than it, so a list written before
     * the cap existed cannot outlive it.
     */
    public function testTheTagPinCapHoldsOnPersistAndOnLoad(): void
    {
        $tooMany = [];
        for ($i = 0; $i < SettingsRegistry::PATH_NAV_TAG_PINS_MAX + 5; $i++) {
            $tooMany[] = 'tag' . $i;
        }

        self::assertTrue($this->repository->persistTagPins($tooMany)->isSuccess());
        self::assertCount(SettingsRegistry::PATH_NAV_TAG_PINS_MAX, $this->repository->loadTagPins());

        // A longer list written straight to the setting, as an older build would have.
        self::assertTrue($this->appSettingsRepository->upsertJson(
            PathNavRepository::TAG_PINS_KEY,
            $tooMany,
        )->isSuccess());
        self::assertCount(SettingsRegistry::PATH_NAV_TAG_PINS_MAX, $this->repository->loadTagPins());
    }

    /**
     * A merge moves the pin rather than dropping it, the same treatment a saved
     * filter preset naming the source key gets. Merging "anime" into "animation"
     * otherwise unpins the tag the user cared about.
     */
    public function testAMergeRewritesThePinnedKeyInPlace(): void
    {
        self::assertTrue($this->repository->persistTagPins(['kids', 'anime'])->isSuccess());

        $rewritten = $this->repository->replacePinnedTitleTag('anime', 'animation');

        self::assertTrue($rewritten->isSuccess(), $rewritten->getMessage());
        self::assertSame(1, $rewritten->getValue());
        self::assertSame(['kids', 'animation'], $this->repository->loadTagPins());
    }

    /** Merging into a tag that is already pinned leaves one pin, not two. */
    public function testAMergeIntoAnAlreadyPinnedTagCollapsesTheTwoPins(): void
    {
        self::assertTrue($this->repository->persistTagPins(['animation', 'anime'])->isSuccess());

        self::assertTrue($this->repository->replacePinnedTitleTag('anime', 'animation')->isSuccess());

        self::assertSame(['animation'], $this->repository->loadTagPins());
    }

    /** A merge of a tag nobody pinned writes nothing. */
    public function testAMergeOfAnUnpinnedTagIsANoOp(): void
    {
        self::assertTrue($this->repository->persistTagPins(['kids'])->isSuccess());

        $rewritten = $this->repository->replacePinnedTitleTag('anime', 'animation');

        self::assertTrue($rewritten->isSuccess(), $rewritten->getMessage());
        self::assertSame(0, $rewritten->getValue());
        self::assertSame(['kids'], $this->repository->loadTagPins());
    }

    // The clear-filters preferences

    /**
     * One reader per jump rule key, and each one answers the registry's default when no
     * row exists. A missing row is the normal state: nothing writes these until the user
     * changes one, and a reader with its own default would silently change the shipped
     * behavior.
     *
     * @param callable(PathNavRepository): bool $read
     */
    #[DataProvider('jumpRuleReaders')]
    public function testEachJumpRuleReaderDefaultsToTheRegistryValue(string $key, bool $shipped, callable $read): void
    {
        self::assertSame($shipped, SettingsRegistry::defaultBool($key), $key);
        self::assertSame($shipped, $read($this->repository), $key);
    }

    /** And each one honors a stored value against its default, which is the whole point of the toggle. */
    #[DataProvider('jumpRuleReaders')]
    public function testEachJumpRuleReaderHonorsAStoredValue(string $key, bool $shipped, callable $read): void
    {
        self::assertTrue($this->appSettingsRepository->upsertRaw($key, $shipped ? '0' : '1')->isSuccess());
        $this->webSettings($this->appSettingsRepository, $this->settingsConfig);

        self::assertSame(!$shipped, $read($this->repository), $key);
    }

    /** @return array<string, array{string, bool, callable(PathNavRepository): bool}> */
    public static function jumpRuleReaders(): array
    {
        return [
            'keep the filter preset' => [
                'ui.jump_keeps_filter_preset',
                true,
                static fn(PathNavRepository $r): bool => $r->jumpKeepsFilterPreset(),
            ],
            'keep the search' => [
                'ui.jump_keeps_search',
                false,
                static fn(PathNavRepository $r): bool => $r->jumpKeepsSearch(),
            ],
            'keep the temporary filter' => [
                'ui.jump_keeps_temp_filter',
                false,
                static fn(PathNavRepository $r): bool => $r->jumpKeepsTempFilter(),
            ],
            'open tags in all libraries' => [
                'ui.tags_all_libraries',
                true,
                static fn(PathNavRepository $r): bool => $r->tagsAllLibraries(),
            ],
        ];
    }

    /** An edit trims its id and sparse persisted lists return consecutive indexes. */
    public function testTrimmedFavoriteIdAndSparsePersistence(): void
    {
        self::assertSucceeded($this->repository->persistFavorites([
            4 => ['id' => 'first', 'path' => '/first', 'label' => 'First', 'icon' => 'fa-folder', 'group' => ''],
            9 => ['id' => 'second', 'path' => '/second', 'label' => 'Second', 'icon' => 'fa-folder', 'group' => ''],
        ]));
        $saved = self::assertSucceeded($this->repository->saveFavorite(' first ', '/edited', 'Edited', 'fa-film', 'Video'));
        self::assertSame([0, 1], array_keys($saved));
        self::assertSame('first', $saved[0]['id']);
        self::assertSame('/edited', $saved[0]['path']);
        self::assertSame('second', $saved[1]['id']);
    }


    /** Sparse recent paths keep list storage and an absent timestamp reads as zero. */
    public function testRecentPathStorageAndTimestampDefaults(): void
    {
        self::assertSucceeded($this->repository->persistRecentPaths([4 => ['path' => '/first'], 9 => ['path' => '/second', 'at' => 123]]));
        self::assertSame([['path' => '/first', 'at' => 0], ['path' => '/second', 'at' => 123]], $this->repository->loadRecentPaths());
        $stored = self::assertSucceeded($this->appSettingsRepository->getByKey(PathNavRepository::RECENT_PATHS_KEY));
        self::assertIsArray($stored['value']);
        self::assertSame([0, 1], array_keys($stored['value']));
        self::assertSame('fa-star', PathNavRepository::normalizeFavoriteIcon(' fa-star '));
    }

    /** Tag pin storage caps the supplied list before it reaches the settings store. */
    public function testStoredTagPinsRespectTheMaximum(): void
    {
        $keys = array_map(static fn(int $id): string => 'tag-' . $id, range(1, SettingsRegistry::PATH_NAV_TAG_PINS_MAX + 1));
        self::assertSucceeded($this->repository->persistTagPins($keys));
        $stored = self::assertSucceeded($this->appSettingsRepository->getByKey(PathNavRepository::TAG_PINS_KEY));
        self::assertIsArray($stored['value']);
        self::assertCount(SettingsRegistry::PATH_NAV_TAG_PINS_MAX, $stored['value']);
        self::assertSame(array_slice($keys, 0, SettingsRegistry::PATH_NAV_TAG_PINS_MAX), $this->repository->loadTagPins());
    }

    /** Failed settings reads preserve the registered navigation defaults. */
    public function testReadFailuresKeepDefaults(): void
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(\App\Core\Models\Result::databaseFailure('Unavailable settings'));
        $settings->method('getAll')->willReturn(\App\Core\Models\Result::databaseFailure('Unavailable settings'));
        $repository = new PathNavRepository($settings, $this->webSettings($settings));
        self::assertSame(SettingsRegistry::defaultInt('path_nav.favorites_max'), $repository->favoritesMax());
        self::assertSame(SettingsRegistry::defaultInt('path_nav.recent_paths_max'), $repository->recentPathsMax());
        foreach (self::jumpRuleReaders() as [$key, $shipped, $read]) {
            self::assertSame($shipped, $read($repository), $key);
        }
    }

}
