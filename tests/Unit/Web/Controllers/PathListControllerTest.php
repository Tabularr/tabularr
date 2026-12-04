<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Web\Controllers\PathListController;
use App\Web\Http\Request;
use App\Web\Repositories\PathNavRepository;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Web\CheckedViewRenderer;

/** Verifies shared panels and persistence failures through real views and SQLite. */
final class PathListControllerTest extends TestCase
{
    use \Tests\Support\Config\BuildsWebSettings;

    use AssertsResults;

    private SqliteConnection $db;
    private AppSettingsRepository $appSettingsRepository;
    private PathNavRepository $repository;
    private PathListController $controller;

    private \App\Config\Config $webSettingsConfig;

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
        $this->webSettingsConfig = $this->settingsConfig();
        $this->repository = new PathNavRepository($this->appSettingsRepository, $this->webSettings($this->appSettingsRepository, $this->webSettingsConfig));
        $this->controller = new PathListController($this->repository, new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'), new ResultHandler($logger), $logger);
    }

    protected function tearDown(): void
    {
        $this->db->close();
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function modes(): array
    {
        return ['navigate' => ['navigate'], 'pick' => ['pick']];
    }

    #[DataProvider('modes')]
    public function testFavoritesRendersEmptyAndStoredListsInTheRequestedMode(string $mode): void
    {
        $get = new Request('GET', '/', ['mode' => $mode]);
        self::assertStringContainsString('No favorites yet.', $this->controller->favorites($get)->getBody());
        self::assertSucceeded($this->repository->saveFavorite('', 'T:/Movies', 'Films', 'fa-film', ''));
        $response = $this->controller->favorites($get);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString($mode === 'pick' ? '<button class="menu-item jump-list-link"' : '<a class="menu-item jump-list-link"', $response->getBody());
        self::assertStringContainsString('Films', $response->getBody());
    }

    #[DataProvider('modes')]
    public function testCreatePersistsTheNormalizedPathAndReturnsTheRequestedMode(string $mode): void
    {
        $saved = $this->controller->saveFavorite(new Request('POST', '/', body: ['mode' => $mode, 'path' => 'T:\\Movies/', 'label' => 'Films']));
        self::assertSame(200, $saved->getStatusCode());
        self::assertStringContainsString($mode === 'pick' ? '<button class="menu-item jump-list-link"' : '<a class="menu-item jump-list-link"', $saved->getBody());
        $favorite = $this->repository->loadFavorites()[0];
        self::assertSame('T:/Movies', $favorite['path']);
        self::assertSame('Films', $favorite['label']);
    }

    #[DataProvider('modes')]
    public function testEditPersistsTheChangedFavoriteAndReturnsTheRequestedMode(string $mode): void
    {
        self::assertSucceeded($this->repository->saveFavorite('', 'T:/Movies', 'Films', 'fa-film', ''));
        $favorite = $this->repository->loadFavorites()[0];
        $edited = $this->controller->saveFavorite(new Request('POST', '/', body: ['mode' => $mode, 'id' => $favorite['id'], 'path' => 'T:/TV', 'label' => 'Shows']));
        self::assertSame(200, $edited->getStatusCode());
        self::assertStringContainsString('Shows', $edited->getBody());
        self::assertStringContainsString($mode === 'pick' ? '<button class="menu-item jump-list-link"' : '<a class="menu-item jump-list-link"', $edited->getBody());
        self::assertSame('T:/TV', $this->repository->loadFavorites()[0]['path']);
        self::assertSame($favorite['id'], $this->repository->loadFavorites()[0]['id']);
    }

    #[DataProvider('modes')]
    public function testDeleteRemovesTheFavoriteAndReturnsTheEmptyPanel(string $mode): void
    {
        self::assertSucceeded($this->repository->saveFavorite('', 'T:/Movies', 'Films', 'fa-film', ''));
        $favorite = $this->repository->loadFavorites()[0];
        self::assertStringContainsString('No favorites yet.', $this->controller->deleteFavorite(new Request('POST', '/', body: ['mode' => $mode, 'id' => $favorite['id']]))->getBody());
        self::assertSame([], $this->repository->loadFavorites());
    }

    #[DataProvider('modes')]
    public function testRecentRendersEmptyAndStoredListsInTheRequestedMode(string $mode): void
    {
        $get = new Request('GET', '/', ['mode' => $mode]);
        self::assertStringContainsString('No recent paths yet.', $this->controller->recent($get)->getBody());
        self::assertSucceeded($this->repository->addRecentPath('T:/Movies'));
        $response = $this->controller->recent($get);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('T:/Movies', $response->getBody());
        self::assertStringContainsString($mode === 'pick' ? '<button class="menu-item jump-list-link"' : '<a class="menu-item jump-list-link"', $response->getBody());
    }

    /**
     * A Recent row's href names the tab state the request carries that a left click keeps, so
     * a new tab from it lands in the same place. Keep Search on carries the search, and Keep
     * Temporary Filter off leaves the tag behind.
     */
    public function testARecentRowHrefCarriesTheTabStateTheJumpKeeps(): void
    {
        self::assertSucceeded($this->appSettingsRepository->upsertRaw('ui.jump_keeps_search', '1'));
        self::assertSucceeded($this->appSettingsRepository->upsertRaw('ui.jump_keeps_temp_filter', '0'));
        // The reader hydrates once, so it is built again over the rows just written.
        $this->repository = new PathNavRepository($this->appSettingsRepository, $this->webSettings($this->appSettingsRepository, $this->settingsConfig()));
        $logger = self::createStub(LoggerInterface::class);
        $this->controller = new PathListController($this->repository, new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'), new ResultHandler($logger), $logger);
        self::assertSucceeded($this->repository->addRecentPath('T:/Movies'));

        $body = $this->controller->recent(new Request('GET', '/', [
            'mode' => 'navigate',
            'tab_library_ids' => '3',
            'tab_filter_preset_id' => '11',
            'tab_q' => 'dark',
            'tab_temp_filters' => '[{"field":"title_tags"}]',
        ]))->getBody();

        self::assertStringContainsString(
            'href="/media?path=T%3A%2FMovies&amp;library_ids=3&amp;filter_preset_id=11&amp;q=dark"',
            $body,
        );
        self::assertStringNotContainsString('temp_filters', $body);
    }

    /** A favorite matches its Recent row through normalization, and the first of two duplicates is the one edited. */
    public function testRecentMarksAPathThatIsAlreadyAFavorite(): void
    {
        self::assertSucceeded($this->repository->persistFavorites([
            ['id' => 'first', 'path' => 'T:\\Movies\\', 'label' => '', 'icon' => 'fa-folder', 'group' => ''],
            ['id' => 'second', 'path' => 'T:/Movies', 'label' => '', 'icon' => 'fa-folder', 'group' => ''],
        ]));
        self::assertSucceeded($this->repository->addRecentPath('T:/Movies'));
        self::assertSucceeded($this->repository->addRecentPath('T:/TV'));

        $body = $this->controller->recent(new Request('GET', '/', ['mode' => 'pick']))->getBody();

        self::assertMatchesRegularExpression('#data-path-list-action="edit-favorite"\s+data-id="first"#', $body);
        self::assertStringNotContainsString('data-id="second"', $body);
        self::assertSame(1, substr_count($body, 'data-path-list-action="favorite"'));
    }

    #[DataProvider('modes')]
    public function testClearRemovesRecentPathsAndReturnsTheEmptyPanel(string $mode): void
    {
        self::assertSucceeded($this->repository->addRecentPath('T:/Movies'));
        self::assertStringContainsString('No recent paths yet.', $this->controller->clearRecent(new Request('POST', '/', body: ['mode' => $mode]))->getBody());
        self::assertSame([], $this->repository->loadRecentPaths());
    }

    #[DataProvider('modes')]
    public function testAddFormOpensWithinThePanelWithTheRequestedPath(string $mode): void
    {
        $add = $this->controller->favorites(new Request('GET', '/', ['mode' => $mode, 'form' => 'add', 'path' => '/media/New & Old']));
        self::assertStringContainsString('data-path-list="favorites"', $add->getBody());
        self::assertStringContainsString('value="/media/New &amp; Old"', $add->getBody());
        self::assertStringNotContainsString('data-jump-list-body', $add->getBody());
    }

    #[DataProvider('modes')]
    public function testSeasonFavoriteSuggestsShowContextAndKeepsCustomLabels(string $mode): void
    {
        $path = '/media/TV/Show & Name/Season 01';
        $add = $this->controller->favorites(new Request('GET', '/', ['mode' => $mode, 'form' => 'add', 'path' => $path]));
        self::assertStringContainsString('value="Show &amp; Name / Season 01"', $add->getBody());

        self::assertSucceeded($this->repository->saveFavorite('', $path, 'My season', 'fa-tv', ''));
        $id = $this->repository->loadFavorites()[0]['id'];
        $edit = $this->controller->favorites(new Request('GET', '/', ['mode' => $mode, 'form' => 'edit', 'id' => $id]));
        self::assertStringContainsString('value="My season"', $edit->getBody());

        $saved = $this->controller->saveFavorite(new Request('POST', '/', body: ['mode' => $mode, 'id' => $id, 'path' => $path, 'label' => '']));
        self::assertStringContainsString('Show &amp; Name / Season 01', $saved->getBody());
        self::assertSame($path, $this->repository->loadFavorites()[0]['path']);
        self::assertSame('', $this->repository->loadFavorites()[0]['label']);
    }

    #[DataProvider('modes')]
    public function testEditFormPrefillsEveryStoredFavoriteField(string $mode): void
    {
        self::assertSucceeded($this->repository->saveFavorite('', '/media/TV', 'Shows', 'fa-tv', 'Library'));
        $id = $this->repository->loadFavorites()[0]['id'];
        $edit = $this->controller->favorites(new Request('GET', '/', ['mode' => $mode, 'form' => 'edit', 'id' => $id]));
        foreach (['Shows', 'fa-tv', 'Library', '/media/TV'] as $value) {
            self::assertStringContainsString('value="' . $value . '"', $edit->getBody());
        }
        self::assertStringContainsString('value="' . $id . '"', $edit->getBody());
    }

    #[DataProvider('modes')]
    public function testMissingEditRendersANoticeWithoutAForm(string $mode): void
    {
        $missing = $this->controller->favorites(new Request('GET', '/', ['mode' => $mode, 'form' => 'edit', 'id' => 'missing']));
        self::assertStringContainsString('Favorite not found.', $missing->getBody());
        self::assertStringNotContainsString('data-path-list-form', $missing->getBody());
    }

    /** @return iterable<string, array{string, array<string, string>, string}> */
    public static function refusedSaves(): iterable
    {
        foreach (['navigate', 'pick'] as $mode) {
            yield $mode . ' empty' => [$mode, ['path' => ' '], 'Path is required.'];
            yield $mode . ' duplicate' => [$mode, ['path' => '/media/TV/'], 'That folder is already a favorite.'];
            yield $mode . ' missing' => [$mode, ['path' => '/media/Other', 'id' => 'missing'], 'Favorite not found.'];
            yield $mode . ' cap' => [$mode, ['path' => '/media/Other'], 'Favorites limit reached (1).'];
            yield $mode . ' duplicate edit' => [$mode, ['path' => '/media/Other/', 'id' => 'kept'], 'That folder is already a favorite.'];
        }
    }

    /** @param array<string, string> $body */
    #[DataProvider('refusedSaves')]
    public function testRefusedSaveKeepsTheFormAndItsValues(string $mode, array $body, string $message): void
    {
        $favorites = [['id' => 'kept', 'path' => '/media/TV', 'label' => 'TV', 'icon' => 'fa-tv', 'group' => '']];
        if (($body['id'] ?? '') === 'kept') {
            $favorites[] = ['id' => 'other', 'path' => '/media/Other', 'label' => 'Other', 'icon' => 'fa-folder', 'group' => ''];
        }
        self::assertSucceeded($this->repository->persistFavorites($favorites));
        self::assertSucceeded($this->appSettingsRepository->upsertRaw('path_nav.favorites_max', '1'));
        $this->webSettings($this->appSettingsRepository, $this->webSettingsConfig);
        $response = $this->controller->saveFavorite(new Request('POST', '/', body: [...$body, 'mode' => $mode, 'label' => 'Unsaved <label>', 'group' => 'Group', 'icon' => 'fa-film']));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString($message, $response->getBody());
        self::assertStringContainsString('empty-state--error', $response->getBody());
        self::assertStringContainsString('data-path-list-form', $response->getBody());
        self::assertStringContainsString('value="Unsaved &lt;label&gt;"', $response->getBody());
        self::assertStringContainsString('value="Group"', $response->getBody());
        self::assertStringContainsString('value="fa-film"', $response->getBody());
        self::assertSame($favorites, $this->repository->loadFavorites());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function persistenceFailures(): iterable
    {
        foreach (['navigate', 'pick'] as $mode) {
            foreach (['saveFavorite' => 'Failed to save favorite.', 'deleteFavorite' => 'Failed to delete favorite.', 'clearRecent' => 'Failed to clear history.'] as $method => $message) {
                yield $mode . ' ' . $method => [$mode, $method, $message];
            }
        }
    }

    #[DataProvider('persistenceFailures')]
    public function testPersistenceFailureRendersHtmlAndKeepsTheStoredLists(string $mode, string $method, string $message): void
    {
        self::assertSucceeded($this->repository->persistFavorites([['id' => 'kept', 'path' => '/media/TV', 'label' => 'TV', 'icon' => 'fa-tv', 'group' => '']]));
        self::assertSucceeded($this->repository->addRecentPath('/media/TV'));
        $favorites = $this->repository->loadFavorites();
        $recent = $this->repository->loadRecentPaths();
        $this->db->exec("CREATE TRIGGER refuse_insert BEFORE INSERT ON app_settings BEGIN SELECT RAISE(ABORT, 'blocked'); END");
        $request = new Request('POST', '/', body: ['mode' => $mode, 'id' => 'kept', 'path' => '/media/TV', 'label' => 'Changed']);
        $response = $this->controller->{$method}($request);
        self::assertInstanceOf(\App\Web\Http\Response::class, $response);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('data-path-list=', $response->getBody());
        self::assertStringContainsString($message, $response->getBody());
        self::assertStringContainsString('empty-state--error', $response->getBody());
        self::assertSame($favorites, $this->repository->loadFavorites());
        self::assertSame($recent, $this->repository->loadRecentPaths());
    }

    public function testRecentRecordingRefusesEmptyNormalizedPaths(): void
    {
        $empty = $this->controller->addRecentPath(new Request('POST', '/', body: ['path' => ' / ']));
        self::assertSame(400, $empty->getStatusCode());
        $payload = json_decode($empty->getBody(), true);
        self::assertIsArray($payload);
        self::assertFalse($payload['ok']);
        self::assertSame([], $this->repository->loadRecentPaths());
    }

    public function testRecentRecordingReturnsJsonAndPersistsTheNormalizedPath(): void
    {
        $saved = $this->controller->addRecentPath(new Request('POST', '/', body: ['path' => 'T:\\Movies/']));
        self::assertSame(200, $saved->getStatusCode());
        $payload = json_decode($saved->getBody(), true);
        self::assertIsArray($payload);
        self::assertTrue($payload['ok']);
        self::assertSame('T:/Movies', $this->repository->loadRecentPaths()[0]['path']);
    }

    public function testRecentRecordingReturnsAJsonPersistenceFailure(): void
    {
        $this->db->exec("CREATE TRIGGER refuse_insert BEFORE INSERT ON app_settings BEGIN SELECT RAISE(ABORT, 'blocked'); END");
        $failed = $this->controller->addRecentPath(new Request('POST', '/', body: ['path' => '/media/Other']));
        self::assertSame(500, $failed->getStatusCode());
        $payload = json_decode($failed->getBody(), true);
        self::assertIsArray($payload);
        self::assertFalse($payload['ok']);
        self::assertSame([], $this->repository->loadRecentPaths());
    }
}
