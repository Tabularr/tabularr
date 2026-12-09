<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Web\Controllers\MediaTableController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Models\MediaQueryState;
use App\Web\Services\MediaDiskCheck;
use App\Web\Services\SelectionRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\RunOptionsFactory;
use Tests\Support\StubConnectionRegistry;

final class MediaTableControllerTest extends TestCase
{
    use \Tests\Support\Config\BuildsWebSettings;
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    private \App\Config\Config $settingsConfig;
    private SqliteConnection $db;
    private AppSettingsRepository $appSettingsRepository;
    private MediaTableController $controller;
    private ResultHandler $resultHandler;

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
        $this->resultHandler = new ResultHandler($logger);

        $sqliteRunnerFactory = new SqliteRunnerFactory();

        $versionedCache = self::createStub(\App\Core\Cache\VersionedCache::class);
        $versionedCache->method('bump')->willReturn(\App\Core\Models\Result::successWithInt(0));

        $this->appSettingsRepository = new AppSettingsRepository(
            $libraryDb,
            $logger,
            $sqliteRunnerFactory,
            $versionedCache,
            $this->resultHandler,
        );

        $this->settingsConfig = $this->settingsConfig();

        // Build the controller with real AppSettingsRepository/ResultHandler
        // and mocks for everything else rememberedState doesn't touch. The CsrfService
        // here is the render path's `ensureSessionToken()` and nothing else: refusing a
        // request with no token is the kernel's job, and CsrfGuard holds those cases.
        $this->controller = new MediaTableController(
            new \App\Core\Utils\SystemMonotonicClock(),
            self::createStub(\App\Web\Services\MediaTableService::class),
            self::createStub(\App\Web\Templating\ViewRenderer::class),
            $this->resultHandler,
            $logger,
            self::csrfService(true),
            self::createStub(\App\Web\Services\FileIconService::class),
            self::libraryRepositoryStub(),
            $this->appSettingsRepository,
            $this->webSettings($this->appSettingsRepository, $this->settingsConfig),
            new \App\Web\Repositories\PathNavRepository($this->appSettingsRepository, $this->webSettings($this->appSettingsRepository, $this->settingsConfig)),
            $this->makeTreeService(),
            new \App\Realtime\Mercure\MercureSettings('', null, null, false),
            new \App\Web\Presenters\TaskDefinitionPresenter(RunOptionsFactory::with([])),
            StubConnectionRegistry::allScanProviders()->providers(),
            ProbeGuardFactory::probesEverything(),
            new \App\Web\Services\PinnedTasks\PinnedTaskService($this->appSettingsRepository, new \App\Tasks\Execution\TaskRegistry(), $this->resultHandler),
            new \App\Tasks\Execution\TaskRegistry(),
            self::gridRowsStub(),
            new \App\Core\Utils\DateFormatterFactory(self::createStub(\App\Config\Config::class), new \App\Config\Automatic\AutomaticSettings()),
            self::createStub(\App\Web\Services\MediaDiskCheck::class),
            self::createStub(\App\Web\Services\TitleCards::class),
            self::createStub(\App\Web\Services\LibraryViews::class),
            self::createStub(\App\Web\Services\SelectionFolderCoverage::class),
        );
    }

    /** A grid row builder that builds no rows, with the column shape a real one returns. */
    private static function gridRowsStub(): \App\Web\Presenters\MediaGridRows
    {
        $gridRows = self::createStub(\App\Web\Presenters\MediaGridRows::class);
        $gridRows->method('columns')->willReturn(['keys' => [], 'metadata' => [], 'configs' => []]);

        return $gridRows;
    }

    /** A CsrfService that answers `validateRequest()` with `$valid` and nothing else. */
    private static function csrfService(bool $valid): \App\Web\Security\CsrfService
    {
        $csrfService = self::createStub(\App\Web\Security\CsrfService::class);
        $csrfService->method('validateRequest')->willReturn($valid);

        return $csrfService;
    }

    /**
     * MediaTreeService is final; the setUp controller never exercises the tree
     * branch, so a real service over mocked collaborators satisfies the
     * constructor. Tree-specific tests build their own via buildController().
     */
    private function makeTreeService(): \App\Web\Services\MediaTreeService
    {
        return new \App\Web\Services\MediaTreeService(
            self::createStub(\App\Web\Services\MediaTableService::class),
            self::libraryRepositoryStub(),
            self::createStub(\App\Library\Paths\TitlePathResolver::class),
            $this->webSettings($this->appSettingsRepository, $this->settingsConfig),
            $this->resultHandler,
            self::createStub(LoggerInterface::class),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
        parent::tearDown();
    }

    // Helpers

    /**
     * Seed a gate setting with an arbitrary string value.
     */
    private function seedGateValue(string $key, string $value): void
    {
        $this->db->exec(sprintf(
            "INSERT OR REPLACE INTO app_settings (setting_key, setting_value, value_type, category)
             VALUES ('%s', '%s', 'string', 'ui')",
            $this->db->escapeString($key),
            $this->db->escapeString($value),
        ));
        $this->webSettings($this->appSettingsRepository, $this->settingsConfig);
    }

    /**
     * Read a persisted control value directly from the DB.
     */
    private function readPersisted(string $settingKey): ?string
    {
        $stmt = $this->db->prepare(
            'SELECT setting_value FROM app_settings WHERE setting_key = :key AND deleted_at IS NULL',
        );
        $this->assertNotFalse($stmt, 'prepare failed in readPersisted');
        $stmt->bindValue(':key', $settingKey, SQLITE3_TEXT);
        $result = $stmt->execute();
        $this->assertNotFalse($result, 'execute failed in readPersisted');
        $row = $result->fetchArray(SQLITE3_ASSOC);
        $result->finalize();

        if (!is_array($row)) {
            return null;
        }

        $val = $row['setting_value'] ?? null;

        return $val !== null ? \App\Core\Utils\Cast::toString($val) : null;
    }

    /**
     * Build a mock Request that returns the given body params from getStringInput and getInputParam.
     *
     * @param array<string, string> $bodyParams
     */
    private function mockRequest(array $bodyParams): Request
    {
        $request = self::createStub(Request::class);
        $request->method('getStringInput')
            ->willReturnCallback(
                static function (string $key, string $default = '') use ($bodyParams): string {
                    return $bodyParams[$key] ?? $default;
                },
            );

        $request->method('getInputParam')
            ->willReturnCallback(
                static function (string $key, mixed $default = null) use ($bodyParams): mixed {
                    return array_key_exists($key, $bodyParams) ? $bodyParams[$key] : $default;
                },
            );

        return $request;
    }

    /**
     * Build a mock Request configured for index() calls.
     *
     * @param array<string, string> $queryParams Query string values.
     * @param array<string, string> $headers Header values (lowercase key).
     * @param bool $isHtmx Whether to simulate an HTMX request.
     */
    private function mockIndexRequest(
        array $queryParams = [],
        array $headers = [],
        bool  $isHtmx = false,
    ): Request {
        $request = self::createStub(Request::class);
        $request->method('getQueryParams')
            ->willReturn($queryParams);

        $request->method('getStringQuery')
            ->willReturnCallback(
                static function (string $key, string $default = '') use ($queryParams): string {
                    return $queryParams[$key] ?? $default;
                },
            );

        $request->method('getIntQuery')
            ->willReturnCallback(
                static function (string $key, int $default = 0) use ($queryParams): int {
                    if (!isset($queryParams[$key])) {
                        return $default;
                    }
                    return (int) $queryParams[$key];
                },
            );

        $request->method('getHeader')
            ->willReturnCallback(
                static function (string $name, ?string $default = null) use ($headers): ?string {
                    return $headers[strtolower($name)] ?? $default;
                },
            );

        $request->method('isHtmx')
            ->willReturn($isHtmx);

        $request->method('wantsJson')
            ->willReturn(str_contains(strtolower($headers['accept'] ?? ''), 'application/json'));

        $request->method('withQueryParam')
            ->willReturnCallback(function () use ($request): Request {
                return $request;
            });

        return $request;
    }

    /**
     * Build the minimal Media Table payload needed by index response rendering.
     *
     * @return array<string, mixed>
     */
    private function indexPayload(MediaQueryState $state, bool $deferInitialFetch = false): array
    {
        return [
            'rows'                      => [],
            'meta'                      => ['page' => 1, 'per_page' => '50', 'total_rows' => 0, 'returned_rows' => 0, 'total_pages' => 1],
            'state'                     => ['view' => $state->view, 'q' => $state->q, 'column_preset_id' => ''],
            'libraries'                 => [],
            'filter_presets'            => [],
            'column_presets'            => [],
            'style_presets'             => [],
            'active_style_preset_ids'   => [],
            'column_metadata'           => [],
            'column_sort_keys'     => [],
            'condition_labels'    => [],
            'filter_lookup_data'        => ['libraries' => [], 'mediamanager_tags' => [], 'mediamanager_custom_formats' => []],
            'visible_column_keys'       => [],
            'visible_column_configs'    => [],
            'defer_initial_table_fetch' => $deferInitialFetch,
            'style_evaluator'           => null,
        ];
    }

    // Tests

    public function testFullPageSeedsFavoritePathsInTheToolbarBody(): void
    {
        $this->seedGateValue('path_nav_favorites', '[{"id":"one","path":"/media/Movies","label":"Movies","group":"Library","icon":"fa-film"}]');
        $service = self::createStub(\App\Web\Services\MediaTableService::class);
        $payload = fn(MediaQueryState $state): Result => Result::successWithArray($this->indexPayload($state, true));
        $service->method('fetchPageShell')->willReturnCallback($payload);
        $service->method('fetchRows')->willReturnCallback($payload);
        $libraries = self::libraryRepositoryStub();
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([]));
        $libraries->method('listPathSources')->willReturn(Result::successWithArray([]));
        $views = new class (__DIR__ . '/../../../../src/Web/Views') extends \App\Web\Templating\ViewRenderer {
            /** @param array<string, mixed> $data */
            public function render(string $template, array $data = []): string
            {
                if ($template === 'layout.php') {
                    return \App\Core\Utils\Cast::toString($data['contentHtml'] ?? '');
                }
                return parent::render($template, $data);
            }
        };
        $controller = $this->buildController([
            \App\Web\Services\MediaTableService::class => $service,
            \App\Web\Templating\ViewRenderer::class => $views,
            \App\Library\Libraries\LibraryRepository::class => $libraries,
        ]);

        $response = $controller->index($this->mockIndexRequest(['path' => '/media/Movies']));

        self::assertStringContainsString('data-favorite-paths="[&quot;/media/Movies&quot;]"', $response->getBody());
        self::assertStringNotContainsString('data-favorite-paths="[]"', $response->getBody());
    }

    /**
     * A grid block reads the state as a scroll page does. The held total counts only on a
     * request that says it comes from script, as the grid's fetch does.
     */
    public function testGridRowsAnswerTheBlockWithItsTotals(): void
    {
        $seen = null;
        $service = self::createStub(\App\Web\Services\MediaTableService::class);
        $service->method('fetchRows')->willReturnCallback(static function (MediaQueryState $state) use (&$seen): Result {
            $seen = $state;

            return Result::successWithArray([
                'meta' => ['total_rows' => 2247, 'total_files' => 2209, 'page' => 3, 'per_page' => 200],
                'visible_column_keys' => ['file.filename'],
            ]);
        });
        $gridRows = self::createStub(\App\Web\Presenters\MediaGridRows::class);
        $row = ['id' => 7, 'kind' => 'file', 'attrs' => [], 'cells' => ['a.mkv']];
        $gridRows->method('rows')->willReturn([$row]);
        $gridRows->method('columns')->willReturn(['keys' => ['file.filename'], 'metadata' => [], 'configs' => []]);

        $libraries = self::createStub(\App\Library\Libraries\LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray(['/library']));

        $response = $this->buildController([
            \App\Web\Services\MediaTableService::class => $service,
            \App\Web\Presenters\MediaGridRows::class => $gridRows,
            \App\Library\Libraries\LibraryRepository::class => $libraries,
        ])->rows(new Request('GET', '/ui/media/rows', [
            'view' => 'folder', 'page' => '3', 'known_total_rows' => '2247', 'sort' => 'filename',
        ], ['X-Requested-With' => 'XMLHttpRequest']));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('rows_fetch;dur=', $response->getHeaders()['Server-Timing'] ?? '');
        self::assertInstanceOf(MediaQueryState::class, $seen);
        self::assertSame(3, $seen->page);
        self::assertSame(\App\MediaTable\Fields\MediaTableMetadata::GRID_BLOCK_ROWS, $seen->perPage);
        self::assertSame(2247, $seen->knownTotalRows);
        self::assertTrue($seen->sortExplicit);
        self::assertSame([
            'total_rows' => 2247, 'total_files' => 2209, 'total_matches' => null, 'counted' => true, 'page' => 3, 'per_page' => 200,
            'column_keys' => ['file.filename'], 'rows' => [$row],
        ], $this->jsonBody($response)['data']);
    }

    public function testGridRowsRefuseTheTreeView(): void
    {
        $service = $this->createMock(\App\Web\Services\MediaTableService::class);
        $service->expects(self::never())->method('fetchRows');

        $response = $this->buildController([\App\Web\Services\MediaTableService::class => $service])
            ->rows(new Request('GET', '/ui/media/rows', ['view' => 'tree']));

        self::assertSame(422, $response->getStatusCode());
        self::assertFalse($this->jsonBody($response)['ok']);
    }

    public function testAGridRowThatIsGoneAnswersNoRow(): void
    {
        $service = self::createStub(\App\Web\Services\MediaTableService::class);
        $service->method('fetchSingleRow')->willReturn(Result::fileNotFoundFailure('No such file.'));

        $response = $this->buildController([\App\Web\Services\MediaTableService::class => $service])
            ->gridRow(new Request('GET', '/ui/media/rows/42', [], [], [], ['id' => '42']));

        self::assertSame(['id' => 42, 'row' => null], $this->jsonBody($response)['data']);
    }

    /**
     * A disk check answers each file and folder the service answered, keyed as the grid keys
     * its rows, with the badge a missing folder's cell takes.
     */
    public function testADiskCheckAnswersEachRowAndTheMissingFolderBadge(): void
    {
        $check = self::createStub(\App\Web\Services\MediaDiskCheck::class);
        $check->method('check')->willReturn(Result::successWithArray([
            'files' => [7 => 'missing', 9 => 'stale'],
            'folders' => ['/library/Show' => 'present'],
            'changed' => [],
        ]));

        $response = $this->buildController([\App\Web\Services\MediaDiskCheck::class => $check])
            ->diskCheck(new Request('POST', '/ui/media/disk-check', [], [], ['files' => [7, 9], 'folders' => ['/library/Show']]));

        $data = $this->jsonBody($response)['data'];
        self::assertIsArray($data);
        self::assertSame(['7' => 'missing', '9' => 'stale'], $data['files']);
        self::assertSame(['/library/Show' => 'present'], $data['folders']);
        self::assertSame(\App\Web\Presenters\MediaGridRows::folderMissingBadgeHtml(), $data['folder_missing_badge_html']);
    }

    /** The body's ids and paths reach the check cleaned as a selection is: positive ids, no blanks. */
    public function testADiskCheckHandsTheServiceTheCleanedBody(): void
    {
        $check = $this->createMock(\App\Web\Services\MediaDiskCheck::class);
        $check->expects(self::once())->method('check')
            ->with([7, 9], ['/library/Show'])
            ->willReturn(Result::successWithArray(['files' => [], 'folders' => [], 'changed' => []]));

        $response = $this->buildController([\App\Web\Services\MediaDiskCheck::class => $check])
            ->diskCheck(new Request('POST', '/ui/media/disk-check', [], [], ['files' => [7, '9', 0, -3, 'x'], 'folders' => ['/library/Show', ' ', '']]));

        $data = $this->jsonBody($response)['data'];
        self::assertIsArray($data);
        self::assertSame([[], []], [$data['files'], $data['folders']]);
    }

    /**
     * The check lets go of the session before it asks the disk, or every block of rows from the
     * same browser waits for the session file while the share answers.
     */
    public function testADiskCheckReleasesTheSessionBeforeAskingTheDisk(): void
    {
        $previousId = session_id() ?: '';
        $savePath = $this->createTemporaryDirectory('disk-check-session');
        ini_set('session.use_cookies', '0');
        ini_set('session.cache_limiter', '');
        session_save_path($savePath);
        session_id('diskchecktest');
        self::assertTrue(session_start());
        $statusDuringCheck = null;
        $check = self::createStub(\App\Web\Services\MediaDiskCheck::class);
        $check->method('check')->willReturnCallback(static function () use (&$statusDuringCheck): Result {
            $statusDuringCheck = session_status();

            return Result::successWithArray(['files' => [], 'folders' => [], 'changed' => []]);
        });

        try {
            $this->buildController([\App\Web\Services\MediaDiskCheck::class => $check])
                ->diskCheck(new Request('POST', '/ui/media/disk-check', [], [], ['files' => [7]]));
        } finally {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            session_id($previousId);
        }

        self::assertSame(PHP_SESSION_NONE, $statusDuringCheck);
    }

    /** Each list reaches the check cut to its cap. */
    public function testADiskCheckCutsTheBodyToTheCheckCaps(): void
    {
        $folders = array_map(static fn(int $n): string => '/library/Show ' . $n, range(1, MediaDiskCheck::MAX_FOLDERS + 5));
        $check = $this->createMock(MediaDiskCheck::class);
        $check->expects(self::once())->method('check')
            ->with(range(1, MediaDiskCheck::MAX_FILES), array_slice($folders, 0, MediaDiskCheck::MAX_FOLDERS))
            ->willReturn(Result::successWithArray(['files' => [], 'folders' => [], 'changed' => []]));

        $response = $this->buildController([MediaDiskCheck::class => $check])
            ->diskCheck(new Request('POST', '/ui/media/disk-check', [], [], ['files' => range(1, MediaDiskCheck::MAX_FILES + 50), 'folders' => $folders]));

        self::assertSame(200, $response->getStatusCode());
    }

    /** A body far past the caps is refused before the check runs. */
    public function testADiskCheckRefusesABodyFarPastTheCaps(): void
    {
        $check = $this->createMock(MediaDiskCheck::class);
        $check->expects(self::never())->method('check');
        $files = range(1, MediaDiskCheck::MAX_FILES * SelectionRequest::REFUSED_PAST_CAP + 1);

        $response = $this->buildController([MediaDiskCheck::class => $check])
            ->diskCheck(new Request('POST', '/ui/media/disk-check', [], [], ['files' => $files]));

        self::assertSame(422, $response->getStatusCode());
        self::assertFalse($this->jsonBody($response)['ok']);
    }

    /**
     * The answer is built before anything is queued, and the folders of the changed files go
     * to the automatic scan in the work the response runs once it is sent.
     */
    public function testADiskCheckQueuesTheAutoScanOnlyAfterTheAnswerIsSent(): void
    {
        $queued = [];
        $check = self::createStub(MediaDiskCheck::class);
        $check->method('check')->willReturn(Result::successWithArray([
            'files' => [7 => 'missing'],
            'folders' => [],
            'changed' => ['/library/Show/7.mkv' => null],
        ]));
        $check->method('queueAutoScan')->willReturnCallback(static function (array $changed) use (&$queued): void {
            $queued[] = $changed;
        });

        $response = $this->buildController([MediaDiskCheck::class => $check])
            ->diskCheck(new Request('POST', '/ui/media/disk-check', [], [], ['files' => [7]]));

        self::assertSame([], $queued);
        self::assertCount(1, $response->afterSendWork());
        foreach ($response->afterSendWork() as $work) {
            $work();
        }
        self::assertSame([['/library/Show/7.mkv' => null]], $queued);
    }

    /** A check that could not read the files' records is an error, not an empty answer. */
    public function testADiskCheckThatFailsAnswersAnError(): void
    {
        $check = self::createStub(\App\Web\Services\MediaDiskCheck::class);
        $check->method('check')->willReturn(Result::databaseFailure('database is locked'));

        $response = $this->buildController([\App\Web\Services\MediaDiskCheck::class => $check])
            ->diskCheck(new Request('POST', '/ui/media/disk-check', [], [], ['files' => [7]]));

        self::assertSame(500, $response->getStatusCode());
        self::assertFalse($this->jsonBody($response)['ok']);
    }

    /** A failure other than a missing row is an error, so the grid keeps the row it holds. */
    public function testAGridRowThatFailsToLoadAnswersAnError(): void
    {
        $service = self::createStub(\App\Web\Services\MediaTableService::class);
        $service->method('fetchSingleRow')->willReturn(Result::runtimeFailure('database is locked'));

        $response = $this->buildController([\App\Web\Services\MediaTableService::class => $service])
            ->gridRow(new Request('GET', '/ui/media/rows/42', [], [], [], ['id' => '42']));

        self::assertSame(500, $response->getStatusCode());
        self::assertFalse($this->jsonBody($response)['ok']);
    }

    /**
     * The table partial gets a grid block for the flat view, and for a text search in the tree
     * view, which pages flat results on the canvas as the flat view does.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function gridBlockViews(): iterable
    {
        yield 'flat view' => ['flat', true];
        yield 'tree view search' => ['tree', true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('gridBlockViews')]
    public function testEveryViewBuildsTheGridBlock(string $view, bool $builds): void
    {
        $service = self::createStub(\App\Web\Services\MediaTableService::class);
        $service->method('fetchRows')->willReturn(Result::successWithArray([
            'rows' => [['id' => 1, 'filename' => 'a.mkv', 'file_path' => '/m/a.mkv']],
            'meta' => ['page' => 1, 'per_page' => 200, 'total_rows' => 1, 'returned_rows' => 1, 'total_pages' => 1, 'mode' => 'virtual'],
            'state' => ['view' => $view, 'q' => 'a', 'column_preset_id' => ''],
            'visible_column_keys' => ['file.filename'],
            'visible_column_configs' => [],
            'column_metadata' => [],
        ]));
        $gridRows = $this->createMock(\App\Web\Presenters\MediaGridRows::class);
        $gridRows->method('columns')->willReturn(['keys' => ['file.filename'], 'metadata' => [], 'configs' => []]);
        $gridRows->expects($builds ? self::once() : self::never())->method('rows')->willReturn([]);
        $captured = [];
        $viewRenderer = self::createStub(\App\Web\Templating\ViewRenderer::class);
        $viewRenderer->method('render')->willReturnCallback(static function (string $template, array $vars) use (&$captured): string {
            if ($template === 'partials/media-table.php') {
                $captured = $vars;
            }

            return '';
        });

        $libraries = self::libraryRepositoryStub();
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([]));

        $this->buildController([
            \App\Web\Services\MediaTableService::class => $service,
            \App\Web\Presenters\MediaGridRows::class => $gridRows,
            \App\Web\Templating\ViewRenderer::class => $viewRenderer,
            \App\Library\Libraries\LibraryRepository::class => $libraries,
        ])->index($this->mockIndexRequest(['view' => $view, 'q' => 'a'], [], true));

        self::assertArrayHasKey('gridBlock', $captured);
        self::assertSame($builds, $captured['gridBlock'] !== null);
    }

    public function testIdsInRangeReturnsTheOrderedIdsFromTheService(): void
    {
        $service = $this->createMock(\App\Web\Services\MediaTableService::class);
        $service->expects(self::once())->method('fetchIdsInRange')
            ->with(self::isInstanceOf(Request::class), 101, 100)
            ->willReturn(Result::successWithArray(['ids' => [101, 102, 100]], 'ok'));

        $response = $this->buildController([\App\Web\Services\MediaTableService::class => $service])
            ->idsInRange(new Request('GET', '/ui/media/ids-in-range', [
                'view' => 'flat', 'from_id' => '101', 'to_id' => '100',
            ]));

        self::assertSame(200, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame([101, 102, 100], $decoded['ids']);
    }

    /** The drag cannot ask the server mid-gesture, so a Shift range carries its paths. */
    public function testIdsInRangeCarriesThePathsBesideTheIds(): void
    {
        $service = self::createStub(\App\Web\Services\MediaTableService::class);
        $service->method('fetchIdsInRange')->willReturn(Result::successWithArray([
            'ids'   => [101, 100],
            'paths' => ['/media/b.mkv', '/media/a.mkv'],
        ], 'ok'));

        $decoded = $this->jsonBody($this->buildController([\App\Web\Services\MediaTableService::class => $service])
            ->idsInRange(new Request('GET', '/ui/media/ids-in-range', [
                'view' => 'flat', 'from_id' => '101', 'to_id' => '100',
            ])));

        self::assertSame([101, 100], $decoded['ids']);
        self::assertSame(['/media/b.mkv', '/media/a.mkv'], $decoded['paths']);
    }

    public function testSelectionPathsResolvesTheIdsInTheBody(): void
    {
        $service = $this->createMock(\App\Web\Services\MediaTableService::class);
        $service->expects(self::once())->method('fetchLivePathsByIds')
            ->with([7, 9])
            ->willReturn(Result::successWithArray([7 => '/media/a.mkv', 9 => '/media/b.mkv'], 'ok'));
        $service->expects(self::never())->method('fetchMatchingPaths');

        $response = $this->buildController([\App\Web\Services\MediaTableService::class => $service])
            ->selectionPaths(new Request('POST', '/ui/media/selection/paths', [], [], ['files' => [7, '9', 0, -3, 'x']]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            'ok'         => true,
            'files'      => [['id' => 7, 'path' => '/media/a.mkv'], ['id' => 9, 'path' => '/media/b.mkv']],
            'over_limit' => false,
        ], $this->jsonBody($response));
    }

    /** Select all is resolved under the table's filters, never from a client id list. */
    public function testSelectionPathsResolvesSelectAllThroughTheTableFilters(): void
    {
        $service = $this->createMock(\App\Web\Services\MediaTableService::class);
        $service->expects(self::once())->method('fetchMatchingPaths')
            ->with(self::isInstanceOf(Request::class), \App\Config\SettingsRegistry::SELECTION_PATHS_MAX)
            ->willReturn(Result::successWithArray(['paths' => [3 => '/media/c.mkv'], 'over_limit' => false], 'ok'));
        $service->expects(self::never())->method('fetchLivePathsByIds');

        $decoded = $this->jsonBody($this->buildController([\App\Web\Services\MediaTableService::class => $service])
            ->selectionPaths(new Request('POST', '/ui/media/selection/paths', ['q' => 'anime'], [], ['all_matching' => true])));

        self::assertSame([['id' => 3, 'path' => '/media/c.mkv']], $decoded['files']);
        self::assertFalse($decoded['over_limit']);
    }

    public function testSelectionPathsReportsSelectAllPastTheCap(): void
    {
        $service = self::createStub(\App\Web\Services\MediaTableService::class);
        $service->method('fetchMatchingPaths')
            ->willReturn(Result::successWithArray(['paths' => [], 'over_limit' => true], 'ok'));

        $decoded = $this->jsonBody($this->buildController([\App\Web\Services\MediaTableService::class => $service])
            ->selectionPaths(new Request('POST', '/ui/media/selection/paths', [], [], ['all_matching' => true])));

        self::assertTrue($decoded['ok']);
        self::assertTrue($decoded['over_limit']);
        self::assertSame([], $decoded['files']);
    }

    public function testSelectionPathsRefusesMoreIdsThanTheCap(): void
    {
        $service = $this->createMock(\App\Web\Services\MediaTableService::class);
        $service->expects(self::never())->method('fetchLivePathsByIds');

        $ids = range(1, \App\Config\SettingsRegistry::SELECTION_PATHS_MAX + 1);
        $response = $this->buildController([\App\Web\Services\MediaTableService::class => $service])
            ->selectionPaths(new Request('POST', '/ui/media/selection/paths', [], [], ['files' => $ids]));

        self::assertSame(422, $response->getStatusCode());
        $decoded = $this->jsonBody($response);
        self::assertFalse($decoded['ok']);
        self::assertTrue($decoded['over_limit']);
    }

    /** A lookup the database could not answer is a 500 the page refuses on, not an empty list. */
    public function testSelectionPathsReportsAFailedLookup(): void
    {
        $service = self::createStub(\App\Web\Services\MediaTableService::class);
        $service->method('fetchLivePathsByIds')->willReturn(Result::databaseFailure('database is locked'));

        $response = $this->buildController([\App\Web\Services\MediaTableService::class => $service])
            ->selectionPaths(new Request('POST', '/ui/media/selection/paths', [], [], ['files' => [7]]));

        self::assertSame(500, $response->getStatusCode());
        self::assertFalse($this->jsonBody($response)['ok']);
    }

    public function testIdsInRangeReportsInvalidEndpoints(): void
    {
        $service = self::createStub(\App\Web\Services\MediaTableService::class);
        $service->method('fetchIdsInRange')->willReturn(
            Result::invalidArgumentFailure('A range endpoint is outside the current table.', LogLevel::Warning),
        );

        $response = $this->buildController([\App\Web\Services\MediaTableService::class => $service])
            ->idsInRange(new Request('GET', '/ui/media/ids-in-range', [
                'view' => 'flat', 'from_id' => '101', 'to_id' => '999',
            ]));

        self::assertSame(422, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertFalse($decoded['ok']);
    }

    public function testGateOnPersistsView(): void
    {
        $this->seedGateValue('ui.default_view_mode', 'last_used');

        $request = $this->mockRequest(['view' => 'tree']);
        $response = $this->controller->rememberedState($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame('tree', $this->readPersisted('media_table.last_view'));
    }

    public function testGateOffDoesNotPersistView(): void
    {
        $this->seedGateValue('ui.default_view_mode', '__all__');

        $request = $this->mockRequest(['view' => 'tree']);
        $this->controller->rememberedState($request);

        $this->assertNull($this->readPersisted('media_table.last_view'));
    }

    public function testGateOnPersistsFilterPreset(): void
    {
        $this->seedGateValue('ui.default_filter_preset', 'last_used');

        $request = $this->mockRequest(['filter_preset_id' => 'my-preset']);
        $this->controller->rememberedState($request);

        $this->assertSame('my-preset', $this->readPersisted('media_table.last_filter_preset_id'));
    }

    public function testGateOffDoesNotPersistFilterPreset(): void
    {
        $this->seedGateValue('ui.default_filter_preset', '__all__');

        $request = $this->mockRequest(['filter_preset_id' => 'my-preset']);
        $this->controller->rememberedState($request);

        $this->assertNull($this->readPersisted('media_table.last_filter_preset_id'));
    }

    public function testGateOnPersistsColumnPreset(): void
    {
        $this->seedGateValue('ui.default_view_mode', 'last_used');

        $request = $this->mockRequest(['column_preset_id' => 'compact']);
        $this->controller->rememberedState($request);

        $this->assertSame('compact', $this->readPersisted('media_table.last_column_preset_id'));
    }

    public function testGateOnPersistsLibrary(): void
    {
        $this->seedGateValue('ui.default_library', 'last_used');

        $request = $this->mockRequest(['library_ids' => '5']);
        $this->controller->rememberedState($request);

        $this->assertSame('5', $this->readPersisted('media_table.last_library_ids'));
    }

    public function testGateOnPersistsDetailShellVisible(): void
    {
        $this->seedGateValue('ui.default_header_visibility', 'last_used');

        $request = $this->mockRequest(['detail_shell_visible' => '0']);
        $this->controller->rememberedState($request);

        $this->assertSame('0', $this->readPersisted('media_table.detail_shell_visible'));
    }

    public function testGateOffDoesNotPersistDetailShellVisible(): void
    {
        $this->seedGateValue('ui.default_header_visibility', 'hide');

        $request = $this->mockRequest(['detail_shell_visible' => '0']);
        $this->controller->rememberedState($request);

        $this->assertNull($this->readPersisted('media_table.detail_shell_visible'));
    }

    public function testMultiValueEmptyClearPersistsEmptyString(): void
    {
        $this->seedGateValue('ui.default_filter_preset', 'last_used');

        // Simulate clearing all styles. The JS sends an empty string.
        $request = $this->mockRequest(['style_preset_ids' => '']);
        $this->controller->rememberedState($request);

        $this->assertSame('', $this->readPersisted('media_table.last_style_preset_ids'));
    }

    public function testMultiValuePersistsMultipleIds(): void
    {
        $this->seedGateValue('ui.default_filter_preset', 'last_used');

        $request = $this->mockRequest(['style_preset_ids' => 'a,b,c']);
        $this->controller->rememberedState($request);

        $this->assertSame('a,b,c', $this->readPersisted('media_table.last_style_preset_ids'));
    }

    public function testEphemeralParamIsNeverPersisted(): void
    {
        // Seed all gates so no persistent control is accidentally skipped.
        $this->seedGateValue('ui.default_view_mode', 'last_used');
        $this->seedGateValue('ui.default_filter_preset', 'last_used');
        $this->seedGateValue('ui.default_column_preset', 'last_used');
        $this->seedGateValue('ui.default_library', 'last_used');
        $this->seedGateValue('ui.default_style_presets', 'last_used');
        $this->seedGateValue('ui.default_header_visibility', 'last_used');

        // Pass an ephemeral param (q). It should not create any
        // media_table.last_* row.
        $request = $this->mockRequest(['q' => 'search term']);
        $this->controller->rememberedState($request);

        $this->assertNull($this->readPersisted('media_table.last_view'));
        $this->assertNull($this->readPersisted('media_table.last_filter_preset_id'));
        // multiValue controls (library, styles) are only written when their
        // param is explicitly present in the request. Absent means skip.
        $this->assertNull($this->readPersisted('media_table.last_library_ids'));
    }

    public function testEmptyValueSkippedForNonMultiValue(): void
    {
        $this->seedGateValue('ui.default_view_mode', 'last_used');

        // Empty view value. Should be skipped (not persisted).
        $request = $this->mockRequest(['view' => '']);
        $this->controller->rememberedState($request);

        $this->assertNull($this->readPersisted('media_table.last_view'));
    }

    public function testResponseIsOk(): void
    {
        $request = $this->mockRequest([]);
        $response = $this->controller->rememberedState($request);

        $this->assertInstanceOf(Response::class, $response);
        $body = (string) ($response->getBody());
        /** @var array{ok?: bool} $decoded */
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue((bool) ($decoded['ok'] ?? false));
    }

    public function testRememberSearchTypesPersistsCanonicalCatalogOrder(): void
    {
        $response = $this->controller->rememberSearchTypes(
            $this->mockRequest(['types' => 'person,unknown,movie']),
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('movie,person', $this->readPersisted('ui.top_search_types'));
    }

    public function testRememberSearchTypesPersistsAnEmptySelection(): void
    {
        $this->controller->rememberSearchTypes($this->mockRequest(['types' => '']));

        $this->assertSame('', $this->readPersisted('ui.top_search_types'));
    }

    public function testRememberSearchTypesRejectsAMissingField(): void
    {
        $response = $this->controller->rememberSearchTypes($this->mockRequest([]));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertNull($this->readPersisted('ui.top_search_types'));
    }

    public function testHtmxIndexDoesNotRestoreSavedFilterPreset(): void
    {
        $this->seedGateValue('ui.default_filter_preset', 'last_used');
        $this->seedGateValue('media_table.last_filter_preset_id', 'saved-preset');

        $capturedFilterPresetId = 'not-called';
        $mediaTableService = $this->createMock(\App\Web\Services\MediaTableService::class);
        $mediaTableService->expects(self::once())
            ->method('fetchRows')
            ->willReturnCallback(function (MediaQueryState $state) use (&$capturedFilterPresetId): Result {
                $capturedFilterPresetId = $state->filterPresetId;
                return Result::successWithArray($this->indexPayload($state));
            });

        $libraryRepository = self::libraryRepositoryStub();
        $libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([]));
        $libraryRepository->method('listPathSources')->willReturn(Result::successWithArray([]));

        $controller = $this->buildController([
            \App\Web\Services\MediaTableService::class    => $mediaTableService,
            \App\Library\Libraries\LibraryRepository::class => $libraryRepository,
        ]);

        $response = @$controller->index($this->mockIndexRequest([], ['hx-request' => 'true'], true));

        $this->assertInstanceOf(Response::class, $response);
        $this->assertNull($capturedFilterPresetId);
    }

    public function testFullPageIndexRestoresSavedFilterPreset(): void
    {
        $this->seedGateValue('ui.default_filter_preset', 'last_used');
        $this->seedGateValue('media_table.last_filter_preset_id', 'saved-preset');

        $capturedFilterPresetId = null;
        $mediaTableService = $this->createMock(\App\Web\Services\MediaTableService::class);
        $mediaTableService->expects(self::once())
            ->method('fetchPageShell')
            ->willReturnCallback(function (MediaQueryState $state) use (&$capturedFilterPresetId): Result {
                $capturedFilterPresetId = $state->filterPresetId;
                return Result::successWithArray($this->indexPayload($state, true));
            });

        $libraryRepository = self::libraryRepositoryStub();
        $libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([]));
        $libraryRepository->method('listPathSources')->willReturn(Result::successWithArray([]));

        $controller = $this->buildController([
            \App\Web\Services\MediaTableService::class    => $mediaTableService,
            \App\Library\Libraries\LibraryRepository::class => $libraryRepository,
        ]);

        $response = @$controller->index($this->mockIndexRequest());

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame('saved-preset', $capturedFilterPresetId);
    }

    /**
     * Only a full page load that names no `context` opens in the filter preset's default. A
     * partial fetch with none means Matching files, and a URL that names one keeps it.
     *
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    #[DataProvider('additionalFilesRequests')]
    public function testOnlyAPageLoadWithoutAContextTakesThePresetsDefault(array $query, array $headers, bool $htmx, bool $explicit): void
    {
        $captured = null;
        $service = $this->createMock(\App\Web\Services\MediaTableService::class);
        $service->expects(self::once())->method('fetchRows')
            ->willReturnCallback(function (MediaQueryState $state) use (&$captured): Result {
                $captured = $state->additionalFilesExplicit;
                return Result::successWithArray($this->indexPayload($state));
            });
        $libraries = self::libraryRepositoryStub();
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([]));
        $libraries->method('listPathSources')->willReturn(Result::successWithArray([]));
        $controller = $this->buildController([
            \App\Web\Services\MediaTableService::class => $service,
            \App\Library\Libraries\LibraryRepository::class => $libraries,
        ]);

        @$controller->index($this->mockIndexRequest($query, $headers, $htmx));

        self::assertSame($explicit, $captured);
    }

    /** @return iterable<string, array{array<string, string>, array<string, string>, bool, bool}> */
    public static function additionalFilesRequests(): iterable
    {
        yield 'page load without a context' => [['path' => '/media/TV'], [], false, false];
        yield 'page load with a context' => [['path' => '/media/TV', 'additional_files' => 'folder'], [], false, true];
        yield 'page load naming Matching files' => [['path' => '/media/TV', 'additional_files' => 'matches'], [], false, true];
        yield 'partial fetch without a context' => [['path' => '/media/TV'], ['hx-request' => 'true'], true, true];
    }

    /**
     * A task-results or work-folder link is a jump. It keeps the remembered preset only while
     * Keep Filter Preset is on, as the jump in the page does, and task results drop the library.
     *
     * @param array<string, string> $query
     * @param list<int> $libraries
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('jumpPlaceLinks')]
    public function testFullPageJumpPlaceLinkFollowsKeepFilterPreset(array $query, string $keepPreset, string $preset, array $libraries): void
    {
        $this->seedGateValue('ui.default_filter_preset', 'last_used');
        $this->seedGateValue('media_table.last_filter_preset_id', 'saved-preset');
        $this->seedGateValue('ui.default_library', 'last_used');
        $this->seedGateValue('media_table.last_library_ids', '3');
        $this->seedGateValue('ui.jump_keeps_filter_preset', $keepPreset);

        $capturedState = null;
        $service = $this->createMock(\App\Web\Services\MediaTableService::class);
        $service->expects(self::once())->method('fetchRows')
            ->willReturnCallback(function (MediaQueryState $state) use (&$capturedState): Result {
                $capturedState = $state;
                return Result::successWithArray($this->indexPayload($state));
            });
        $libraryRepository = self::libraryRepositoryStub();
        $libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([]));
        $libraryRepository->method('listPathSources')->willReturn(Result::successWithArray([]));
        $controller = $this->buildController([
            \App\Web\Services\MediaTableService::class => $service,
            \App\Library\Libraries\LibraryRepository::class => $libraryRepository,
        ]);

        @$controller->index($this->mockIndexRequest($query));

        self::assertInstanceOf(MediaQueryState::class, $capturedState);
        self::assertSame($preset, $capturedState->filterPresetId);
        self::assertSame($libraries, $capturedState->activeLibraryIds);
    }

    /** @return iterable<string, array{array<string, string>, string, string, list<int>}> */
    public static function jumpPlaceLinks(): iterable
    {
        yield 'task results keeping the preset' => [['task_result_job_id' => '23970'], '1', 'saved-preset', []];
        yield 'task results dropping the preset' => [['task_result_job_id' => '23970'], '0', '__none__', []];
        yield 'work folder keeping the preset' => [['work_folder_id' => '4'], '1', 'saved-preset', [3]];
        yield 'work folder dropping the preset' => [['work_folder_id' => '4'], '0', '__none__', [3]];
    }

    /** A task-results link drops the remembered library, because the results replace it. */
    public function testFullPageTaskResultsSkipRememberedLibrary(): void
    {
        $this->seedGateValue('ui.default_filter_preset', 'last_used');
        $this->seedGateValue('media_table.last_filter_preset_id', 'saved-preset');
        $this->seedGateValue('ui.default_library', 'last_used');
        $this->seedGateValue('media_table.last_library_ids', '3');
        $this->seedGateValue('ui.jump_keeps_filter_preset', '0');

        $capturedState = null;
        $service = $this->createMock(\App\Web\Services\MediaTableService::class);
        $service->expects(self::once())->method('fetchRows')
            ->willReturnCallback(function (MediaQueryState $state) use (&$capturedState): Result {
                $capturedState = $state;
                return Result::successWithArray($this->indexPayload($state));
            });
        $libraries = self::libraryRepositoryStub();
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([]));
        $libraries->method('listPathSources')->willReturn(Result::successWithArray([]));
        $controller = $this->buildController([
            \App\Web\Services\MediaTableService::class => $service,
            \App\Library\Libraries\LibraryRepository::class => $libraries,
        ]);

        @$controller->index($this->mockIndexRequest(['task_result_job_id' => '23970']));

        self::assertInstanceOf(MediaQueryState::class, $capturedState);
        self::assertSame(23970, $capturedState->taskResultJobId);
        self::assertSame('__none__', $capturedState->filterPresetId);
        self::assertSame([], $capturedState->activeLibraryIds);
    }

    /**
     * A first visit opens on FOLDER view.
     *
     * The gate ships as "Last Used", and on a fresh install there is no last use. The view
     * descriptor's fallback used to be the empty string, which made applyUiSettingsToState()
     * apply nothing at all. So the state kept MediaQueryState's request-shaped 'flat' and
     * every new installation landed on the flat file list, which is not the intended first
     * impression and is not what any setting says.
     */
    public function testFullPageIndexOpensOnFolderViewWhenNothingWasEverSaved(): void
    {
        $this->seedGateValue('ui.default_view_mode', 'last_used');

        $this->assertSame('folder', $this->captureIndexView($this->mockIndexRequest()));
    }

    /** A saved "last used" view still wins over the fallback. */
    public function testFullPageIndexRestoresTheSavedViewWhenThereIsOne(): void
    {
        $this->seedGateValue('ui.default_view_mode', 'last_used');
        $this->seedGateValue('media_table.last_view', 'tree');

        $this->assertSame('tree', $this->captureIndexView($this->mockIndexRequest()));
    }

    /** And an explicit choice in Settings to Media Table wins over both. */
    public function testFullPageIndexUsesTheConfiguredViewWhenTheGateNamesOne(): void
    {
        $this->seedGateValue('ui.default_view_mode', 'flat');
        $this->seedGateValue('media_table.last_view', 'tree');

        $this->assertSame('flat', $this->captureIndexView($this->mockIndexRequest()));
    }

    /**
     * The saved default sort reaches the query.
     *
     * The defaults were written into the request after the state had read it, so a saved
     * default applied only when it equaled the registry default. A real Request is used,
     * because the stub's withQueryParam() changes nothing and hid exactly that.
     */
    public function testFullPageIndexSortsByTheSavedDefaultSort(): void
    {
        $this->seedGateValue('ui.default_sort_field', 'file.file_size');
        $this->seedGateValue('ui.default_sort_direction', 'desc');

        $state = $this->captureIndexState(new Request('GET', '/media'));

        self::assertSame('size', $state->sort);
        self::assertSame('desc', $state->dir);
        self::assertFalse($state->sortExplicit, 'A saved default leaves room for the column preset sort.');
    }

    /** A sort the URL names is explicit, and the saved default does not replace it. */
    public function testASortInTheUrlIsExplicitAndBeatsTheSavedDefault(): void
    {
        $this->seedGateValue('ui.default_sort_field', 'file.file_size');

        $state = $this->captureIndexState(new Request('GET', '/media', ['sort' => 'title', 'dir' => 'asc']));

        self::assertSame('title', $state->sort);
        self::assertSame('asc', $state->dir);
        self::assertTrue($state->sortExplicit);
    }

    /** The state a full-page index() hands to the query, with the fetch path it took. */
    /** @param list<string> $libraryRoots what every library path lookup answers */
    private function captureIndexState(Request $request, array $libraryRoots = []): MediaQueryState
    {
        $captured = null;
        $mediaTableService = self::createStub(\App\Web\Services\MediaTableService::class);
        $capture = function (MediaQueryState $state) use (&$captured): Result {
            $captured = $state;
            return Result::successWithArray($this->indexPayload($state, true));
        };
        $mediaTableService->method('fetchPageShell')->willReturnCallback($capture);
        $mediaTableService->method('fetchRows')->willReturnCallback($capture);

        $libraryRepository = self::libraryRepositoryStub();
        $libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray($libraryRoots));
        $libraryRepository->method('listPathSources')->willReturn(Result::successWithArray([]));

        @$this->buildController([
            \App\Web\Services\MediaTableService::class   => $mediaTableService,
            \App\Library\Libraries\LibraryRepository::class => $libraryRepository,
        ])->index($request);

        self::assertInstanceOf(MediaQueryState::class, $captured, 'index() never queried.');

        return $captured;
    }

    private const array LIBRARY_VIEWS = [
        3 => ['view' => 'flat', 'name' => 'Movies'],
        4 => ['view' => 'folder', 'name' => 'TV Shows'],
        5 => ['view' => 'folder', 'name' => 'Anime'],
    ];

    /**
     * A page load with one library picked shows the view the library names, and the page learns
     * the person's own view beside it, which the library's view never replaces.
     */
    public function testAPageLoadShowsTheViewOfThePickedLibrary(): void
    {
        $this->seedGateValue('media_table.last_library_ids', '3');
        $this->seedGateValue('media_table.last_view', 'tree');

        [$view, $libraryView] = $this->captureIndexLibraryView(new Request('GET', '/media'));

        self::assertSame('flat', $view);
        self::assertSame(['by_id' => self::LIBRARY_VIEWS, 'own' => 'tree', 'shown' => true], $libraryView);
        self::assertSame('tree', $this->readPersisted('media_table.last_view'), 'A library\'s view is never written as the person\'s own.');
    }

    /** Several libraries show their view when every one names the same view. */
    public function testAPageLoadWithSeveralLibrariesShowsTheViewTheyAgreeOn(): void
    {
        $this->seedGateValue('ui.multiple_library_selection', '1');
        $this->seedGateValue('media_table.last_view', 'tree');

        self::assertSame('folder', $this->captureIndexLibraryView(new Request('GET', '/media', ['library_ids' => '4,5']))[0]);
        self::assertSame('tree', $this->captureIndexLibraryView(new Request('GET', '/media', ['library_ids' => '3,4']))[0]);
    }

    /**
     * All Libraries and a library on Last Used show the person's own view, which Settings, Media
     * Table, Default View names when it names one.
     */
    public function testAPageLoadWithNoLibraryViewShowsThePersonsOwnView(): void
    {
        $this->seedGateValue('media_table.last_view', 'tree');
        self::assertSame(['tree', ['by_id' => self::LIBRARY_VIEWS, 'own' => 'tree', 'shown' => false]], $this->captureIndexLibraryView(new Request('GET', '/media')));
        self::assertSame('tree', $this->captureIndexLibraryView(new Request('GET', '/media', ['library_ids' => '9']))[0]);

        $this->seedGateValue('ui.default_view_mode', 'posters');
        self::assertSame(['posters', ['by_id' => self::LIBRARY_VIEWS, 'own' => 'posters', 'shown' => false]], $this->captureIndexLibraryView(new Request('GET', '/media', ['library_ids' => '9'])));
        self::assertSame('flat', $this->captureIndexLibraryView(new Request('GET', '/media', ['library_ids' => '3']))[0]);
    }

    /** A view the address names wins over the library's, as it wins over every remembered view. */
    public function testAViewTheAddressNamesWinsOverTheLibrarysView(): void
    {
        $this->seedGateValue('media_table.last_view', 'tree');

        self::assertSame(['posters', ['by_id' => self::LIBRARY_VIEWS, 'own' => 'tree', 'shown' => false]], $this->captureIndexLibraryView(new Request('GET', '/media', ['library_ids' => '3', 'view' => 'posters'])));
    }

    /**
     * The view a full-page index() hands to the query, as `viewName()` says it, and the library
     * views the page's bootstrap carries.
     *
     * @return array{string, mixed}
     */
    private function captureIndexLibraryView(Request $request): array
    {
        $captured = null;
        $mediaTableService = self::createStub(\App\Web\Services\MediaTableService::class);
        $capture = function (MediaQueryState $state) use (&$captured): Result {
            $captured = $state->viewName();
            return Result::successWithArray($this->indexPayload($state, true));
        };
        $mediaTableService->method('fetchPageShell')->willReturnCallback($capture);
        $mediaTableService->method('fetchRows')->willReturnCallback($capture);
        $libraryRepository = self::libraryRepositoryStub();
        $libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([]));
        $libraryRepository->method('listPathSources')->willReturn(Result::successWithArray([]));
        $libraryViews = self::createStub(\App\Web\Services\LibraryViews::class);
        $libraryViews->method('byId')->willReturn(self::LIBRARY_VIEWS);
        $page = null;
        $renderer = self::createStub(\App\Web\Templating\ViewRenderer::class);
        $renderer->method('render')->willReturnCallback(
            static function (string $template, array $vars = []) use (&$page): string {
                if ($template === 'pages/media-table.php') {
                    $page = $vars['libraryView'] ?? null;
                }

                return '';
            },
        );

        @$this->buildController([
            \App\Web\Services\MediaTableService::class      => $mediaTableService,
            \App\Library\Libraries\LibraryRepository::class => $libraryRepository,
            \App\Web\Services\LibraryViews::class           => $libraryViews,
            \App\Web\Templating\ViewRenderer::class         => $renderer,
        ])->index($request);

        self::assertIsString($captured, 'index() never queried.');

        return [$captured, $page];
    }

    public function testSingleLibraryModeRestoresOnlyTheFirstRememberedLibrary(): void
    {
        $this->seedGateValue('ui.multiple_library_selection', '0');
        $this->seedGateValue('media_table.last_library_ids', '3,1');

        $state = $this->captureIndexState(new Request('GET', '/media'));

        self::assertSame([3], $state->activeLibraryIds);
    }

    /**
     * A page load that names a path outside the remembered library serves All libraries,
     * because two places that contradict each other let the narrower one win.
     */
    public function testANamedPathOutsideTheRememberedLibraryServesAllLibraries(): void
    {
        $this->seedGateValue('media_table.last_library_ids', '3');

        $state = $this->captureIndexState(new Request('GET', '/media', ['path' => '/media/movies/Heat']), ['/media/tv']);

        self::assertSame([], $state->activeLibraryIds);
        self::assertSame('/media/movies/Heat', $state->path);
    }

    /** A named path inside the remembered library keeps it, and so does a request with no path. */
    public function testANamedPathInsideTheRememberedLibraryKeepsIt(): void
    {
        $this->seedGateValue('media_table.last_library_ids', '3');

        $inside = $this->captureIndexState(new Request('GET', '/media', ['path' => '/media/tv/Show']), ['/media/tv']);
        $noPath = $this->captureIndexState(new Request('GET', '/media'), ['/media/tv']);

        self::assertSame([3], $inside->activeLibraryIds);
        self::assertSame([3], $noPath->activeLibraryIds);
    }

    /** A named path wins over a named library too, because the path is the narrower place. */
    public function testANamedPathWinsOverANamedLibraryThatDoesNotHoldIt(): void
    {
        $state = $this->captureIndexState(
            new Request('GET', '/media', ['path' => '/media/movies/Heat', 'library_ids' => '3']),
            ['/media/tv'],
        );

        self::assertSame([], $state->activeLibraryIds);
    }

    /** One click in the Libraries menu switches libraries unless a person turns several on. */
    public function testOneLibraryAtATimeIsTheDefault(): void
    {
        $this->seedGateValue('media_table.last_library_ids', '3,1');

        $state = $this->captureIndexState(new Request('GET', '/media'));

        self::assertSame([3], $state->activeLibraryIds);
    }

    public function testMultipleLibrarySelectionKeepsEveryRememberedLibraryWhenTurnedOn(): void
    {
        $this->seedGateValue('ui.multiple_library_selection', '1');
        $this->seedGateValue('media_table.last_library_ids', '3,1');

        $state = $this->captureIndexState(new Request('GET', '/media'));

        self::assertSame([3, 1], $state->activeLibraryIds);
    }

    public function testSingleLibraryModeNormalizesTheInitialExplicitScope(): void
    {
        $this->seedGateValue('ui.multiple_library_selection', '0');

        $state = $this->captureIndexState(new Request('GET', '/media', ['library_ids' => '2,3']));

        self::assertSame([2], $state->activeLibraryIds);
    }

    public function testSingleLibraryModeDoesNotChangeAnExistingTabsPartialScope(): void
    {
        $this->seedGateValue('ui.multiple_library_selection', '0');

        $state = $this->captureIndexState(new Request('GET', '/media', ['library_ids' => '2,3'], ['hx-request' => 'true']));

        self::assertSame([2, 3], $state->activeLibraryIds);
    }

    /** The view a full-page index() hands to the shell query. */
    private function captureIndexView(Request $request): string
    {
        $captured = '';
        $mediaTableService = $this->createMock(\App\Web\Services\MediaTableService::class);
        $mediaTableService->expects(self::once())
            ->method('fetchPageShell')
            ->willReturnCallback(function (MediaQueryState $state) use (&$captured): Result {
                $captured = $state->view;
                return Result::successWithArray($this->indexPayload($state, true));
            });

        $libraryRepository = self::libraryRepositoryStub();
        $libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([]));
        $libraryRepository->method('listPathSources')->willReturn(Result::successWithArray([]));

        @$this->buildController([
            \App\Web\Services\MediaTableService::class   => $mediaTableService,
            \App\Library\Libraries\LibraryRepository::class => $libraryRepository,
        ])->index($request);

        return $captured;
    }

    /** @return array<string, mixed> */
    private function jsonBody(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * Build a controller with overridable mock dependencies.
     *
     * @param array<string, object> $overrides Map of constructor param class → mock instance.
     */
    private function buildController(array $overrides = []): MediaTableController
    {
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = $overrides[ResultHandler::class] ?? new ResultHandler($logger);
        \assert($resultHandler instanceof ResultHandler);

        $mediaTableService = $overrides[\App\Web\Services\MediaTableService::class]
            ?? self::createStub(\App\Web\Services\MediaTableService::class);
        \assert($mediaTableService instanceof \App\Web\Services\MediaTableService);

        $viewRenderer = $overrides[\App\Web\Templating\ViewRenderer::class]
            ?? self::createStub(\App\Web\Templating\ViewRenderer::class);
        \assert($viewRenderer instanceof \App\Web\Templating\ViewRenderer);

        $csrfService = $overrides[\App\Web\Security\CsrfService::class] ?? self::csrfService(true);
        \assert($csrfService instanceof \App\Web\Security\CsrfService);

        $fileIconService = $overrides[\App\Web\Services\FileIconService::class]
            ?? self::createStub(\App\Web\Services\FileIconService::class);
        \assert($fileIconService instanceof \App\Web\Services\FileIconService);

        $libraryRepository = $overrides[\App\Library\Libraries\LibraryRepository::class]
            ?? self::libraryRepositoryStub();
        \assert($libraryRepository instanceof \App\Library\Libraries\LibraryRepository);

        $appSettingsRepository = $overrides[AppSettingsRepository::class] ?? $this->appSettingsRepository;
        \assert($appSettingsRepository instanceof AppSettingsRepository);

        $mediaFilterRuleResolver = $overrides[\App\Web\Services\MediaFilterRuleResolver::class]
            ?? self::createStub(\App\Web\Services\MediaFilterRuleResolver::class);
        \assert($mediaFilterRuleResolver instanceof \App\Web\Services\MediaFilterRuleResolver);

        $titlePathResolver = self::createStub(\App\Library\Paths\TitlePathResolver::class);

        // Real tree service wired to the same mocks so index()'s tree branch
        // exercises the moved buildTreeRootPayload against these stubs.
        $mediaTreeService = new \App\Web\Services\MediaTreeService(
            $mediaTableService,
            $libraryRepository,
            $titlePathResolver,
            $this->webSettings($appSettingsRepository),
            $resultHandler,
            $logger,
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );

        $gridRows = $overrides[\App\Web\Presenters\MediaGridRows::class]
            ?? self::gridRowsStub();
        \assert($gridRows instanceof \App\Web\Presenters\MediaGridRows);

        $diskCheck = $overrides[\App\Web\Services\MediaDiskCheck::class]
            ?? self::createStub(\App\Web\Services\MediaDiskCheck::class);
        \assert($diskCheck instanceof \App\Web\Services\MediaDiskCheck);

        $titleCards = $overrides[\App\Web\Services\TitleCards::class]
            ?? self::createStub(\App\Web\Services\TitleCards::class);
        \assert($titleCards instanceof \App\Web\Services\TitleCards);

        $mercureSettings = $overrides[\App\Realtime\Mercure\MercureSettings::class]
            ?? new \App\Realtime\Mercure\MercureSettings('', null, null, false);
        \assert($mercureSettings instanceof \App\Realtime\Mercure\MercureSettings);

        $rootGuard = $overrides[\App\Core\Files\UnreachableRootGuard::class] ?? ProbeGuardFactory::probesEverything();
        \assert($rootGuard instanceof \App\Core\Files\UnreachableRootGuard);

        $libraryViews = $overrides[\App\Web\Services\LibraryViews::class]
            ?? self::createStub(\App\Web\Services\LibraryViews::class);
        \assert($libraryViews instanceof \App\Web\Services\LibraryViews);

        return new MediaTableController(
            new \App\Core\Utils\SystemMonotonicClock(),
            $mediaTableService,
            $viewRenderer,
            $resultHandler,
            $logger,
            $csrfService,
            $fileIconService,
            $libraryRepository,
            $appSettingsRepository,
            $this->webSettings($appSettingsRepository),
            new \App\Web\Repositories\PathNavRepository($appSettingsRepository, $this->webSettings($appSettingsRepository)),
            $mediaTreeService,
            $mercureSettings,
            new \App\Web\Presenters\TaskDefinitionPresenter(RunOptionsFactory::with([])),
            StubConnectionRegistry::allScanProviders()->providers(),
            $rootGuard,
            new \App\Web\Services\PinnedTasks\PinnedTaskService($appSettingsRepository, new \App\Tasks\Execution\TaskRegistry(), $resultHandler),
            new \App\Tasks\Execution\TaskRegistry(),
            $gridRows,
            new \App\Core\Utils\DateFormatterFactory(self::createStub(\App\Config\Config::class), new \App\Config\Automatic\AutomaticSettings()),
            $diskCheck,
            $titleCards,
            $libraryViews,
            self::createStub(\App\Web\Services\SelectionFolderCoverage::class),
        );
    }

    #[DataProvider('documentTitlePaths')]
    public function testFullPageTitleNamesOnlyTheUrlPath(string $path, string $expected): void
    {
        $service = self::createStub(\App\Web\Services\MediaTableService::class);
        $service->method('fetchRows')->willReturn(Result::successWithArray([]));
        $title = null;
        $renderer = self::createStub(\App\Web\Templating\ViewRenderer::class);
        $renderer->method('render')->willReturnCallback(
            static function (string $template, array $vars) use (&$title): string {
                if ($template === 'layout.php') {
                    $title = $vars['pageTitle'];
                }
                return '';
            },
        );
        $controller = $this->buildController([
            \App\Web\Services\MediaTableService::class => $service,
            \App\Web\Templating\ViewRenderer::class => $renderer,
            \App\Library\Libraries\LibraryRepository::class => self::libraryRepositoryWithNoPaths(),
        ]);

        $controller->index(new Request('GET', '/media', ['view' => 'flat', 'path' => $path, 'library_ids' => '7']));

        self::assertSame($expected, $title);
    }

    /** @return iterable<string, array{string, string}> */
    public static function documentTitlePaths(): iterable
    {
        yield 'no path' => ['', 'Tabularr'];
        yield 'folder' => ['/tv/Folder & More', 'Folder & More - Tabularr'];
        yield 'trailing separator' => ['/tv/Season 01/', 'Season 01 - Tabularr'];
        yield 'Windows path' => ['C:\\TV\\Season 01\\', 'Season 01 - Tabularr'];
        yield 'root' => ['/', 'Tabularr'];
    }

    /**
     * Tree full-page render uses the shared shell. Control gates and detail
     * panel visibility flow through renderFullPage, not a tree-special copy.
     */
    public function testTreeFullPageUsesSharedShell(): void
    {
        // Shell payload. Matches what fetchPageShell returns.
        $shellPayload = [
            'rows'                      => [],
            'meta'                      => ['page' => 1, 'per_page' => 'all', 'total_rows' => 0, 'returned_rows' => 0, 'total_pages' => 1],
            'state'                     => ['view' => 'flat', 'q' => '', 'column_preset_id' => ''],
            'libraries'                 => [],
            'filter_presets'            => [],
            'column_presets'            => [],
            'style_presets'             => [],
            'active_style_preset_ids'   => [],
            'column_metadata'           => [],
            'column_sort_keys'     => [],
            'condition_labels'    => [],
            'filter_lookup_data'        => ['libraries' => [], 'mediamanager_tags' => [], 'mediamanager_custom_formats' => []],
            'visible_column_keys'       => [],
            'visible_column_configs'    => [],
            'defer_initial_table_fetch' => true,
            'style_evaluator'           => null,
        ];

        $mediaTableService = self::createStub(\App\Web\Services\MediaTableService::class);
        $mediaTableService->method('fetchPageShell')
            ->willReturn(Result::successWithArray($shellPayload));

        // Return at least one library path so tree root rows are built.
        $libraryRepo = self::libraryRepositoryStub();
        $libraryRepo->method('listPathStrings')
            ->willReturn(Result::successWithArray(['/test/lib']));
        $libraryRepo->method('listPathSources')->willReturn(Result::successWithArray([]));

        // Capture the vars passed to pages/media-table.php.
        /** @var array<string, mixed>|null $capturedBodyVars */
        $capturedBodyVars = null;
        $viewRenderer = self::createStub(\App\Web\Templating\ViewRenderer::class);
        $viewRenderer->method('render')
            ->willReturnCallback(
                function (string $template, array $vars = []) use (&$capturedBodyVars): string {
                    if ($template === 'pages/media-table.php') {
                        $capturedBodyVars = $vars;
                    }
                    return '<html></html>';
                },
            );

        $controller = $this->buildController([
            \App\Web\Services\MediaTableService::class   => $mediaTableService,
            \App\Library\Libraries\LibraryRepository::class => $libraryRepo,
            \App\Web\Templating\ViewRenderer::class        => $viewRenderer,
        ]);

        $request = $this->mockIndexRequest(['view' => 'tree']);

        // suppress output from response header emission
        $response = @$controller->index($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertNotNull($capturedBodyVars, 'Expected pages/media-table.php to be rendered');

        // Shared shell keys must be present for tree.
        $this->assertArrayHasKey('controlGates', $capturedBodyVars, 'Tree full page must include controlGates');
        $this->assertArrayHasKey('mediaDetailShellVisible', $capturedBodyVars, 'Tree full page must include mediaDetailShellVisible');
        $this->assertArrayHasKey('mercureUrl', $capturedBodyVars, 'Tree full page must include mercureUrl');
        $this->assertArrayHasKey('taskDefinitions', $capturedBodyVars, 'Tree full page must include taskDefinitions');

        // Tree-specific vars must also be present.
        $this->assertArrayHasKey('treeRows', $capturedBodyVars, 'Tree full page must include treeRows');

        /** @var array<string, mixed> $capturedMeta */
        $capturedMeta = $capturedBodyVars['meta'] ?? [];
        $this->assertSame('tree', $capturedMeta['mode'] ?? '', 'Tree meta mode must be tree');

        // defer must be false for tree (the bug fix).
        $this->assertFalse((bool) ($capturedBodyVars['deferInitialTableFetch'] ?? true), 'Tree must not trigger deferred initial table fetch');
    }

    /**
     * A request with view=tree and Accept: application/json must return flat
     * rows via the shared fetchRows pipeline. The tree branch is skipped when
     * wantsJson() is true.
     */
    public function testTreeWithJsonReturnsFlatRows(): void
    {
        $flatRows = [
            ['id' => 1, 'filename' => 'video.mkv', 'file_path' => '/test/video.mkv', 'title' => 'A Movie'],
            ['id' => 2, 'filename' => 'show.mkv', 'file_path' => '/test/show.mkv', 'title' => 'A Show'],
        ];

        $fetchRowsPayload = [
            'rows'                      => $flatRows,
            'meta'                      => ['page' => 1, 'per_page' => 'all', 'total_rows' => 2, 'returned_rows' => 2, 'total_pages' => 1],
            'state'                     => ['view' => 'tree', 'q' => '', 'column_preset_id' => ''],
            'libraries'                 => [],
            'filter_presets'            => [],
            'column_presets'            => [],
            'style_presets'             => [],
            'active_style_preset_ids'   => [],
            'column_metadata'           => [],
            'column_sort_keys'     => [],
            'condition_labels'    => [],
            'filter_lookup_data'        => ['libraries' => [], 'mediamanager_tags' => [], 'mediamanager_custom_formats' => []],
            'visible_column_keys'       => [],
            'visible_column_configs'    => [],
            'defer_initial_table_fetch' => false,
            'style_evaluator'           => null,
        ];

        $mediaTableService = self::createStub(\App\Web\Services\MediaTableService::class);
        $mediaTableService->method('fetchRows')
            ->willReturn(Result::successWithArray($fetchRowsPayload));

        $controller = $this->buildController([
            \App\Web\Services\MediaTableService::class => $mediaTableService,
        ]);

        $request = $this->mockIndexRequest(
            ['view' => 'tree'],
            ['accept' => 'application/json'],
        );

        $response = @$controller->index($request);

        $this->assertInstanceOf(Response::class, $response);
        $body = (string) ($response->getBody());
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded, 'JSON response must decode to array');

        $this->assertTrue((bool) ($decoded['ok'] ?? false), 'JSON response must be ok');
        $this->assertArrayHasKey('data', $decoded, 'JSON response must have data key');
        /** @var array<string, mixed> $data */
        $data = $decoded['data'] ?? [];
        $this->assertArrayHasKey('rows', $data, 'JSON data must contain rows');
        /** @var list<array<string, mixed>> $rows */
        $rows = $data['rows'];
        $this->assertCount(2, $rows, 'JSON data must contain flat rows');
        $this->assertSame('video.mkv', $rows[0]['filename'] ?? '', 'Row filename must match');
    }

    // fieldPopulation() endpoint

    public function testFieldPopulationReturnsMapForValidGroup(): void
    {
        $service = $this->createMock(\App\Web\Services\MediaTableService::class);
        $service->expects(self::once())
            ->method('fetchGroupFieldPopulation')
            ->with('video')
            ->willReturn(Result::successWithArray(['video.format' => true, 'video.encoded_date' => false], 'ok'));

        $controller = $this->buildController([\App\Web\Services\MediaTableService::class => $service]);

        $request = self::createStub(Request::class);
        $request->method('getStringQuery')->willReturnCallback(
            static fn(string $k, string $d = ''): string => $k === 'group' ? 'video' : $d,
        );

        $response = $controller->fieldPopulation($request);
        $this->assertInstanceOf(Response::class, $response);
        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['ok']);
        // Flat "group.column" to bool map.
        $this->assertSame(['video.format' => true, 'video.encoded_date' => false], $decoded['data']);
    }

    public function testFieldPopulationEmptyMapSerializesAsObject(): void
    {
        $service = self::createStub(\App\Web\Services\MediaTableService::class);
        $service->method('fetchGroupFieldPopulation')
            ->willReturn(Result::successWithArray([], 'ok'));

        $controller = $this->buildController([\App\Web\Services\MediaTableService::class => $service]);

        $request = self::createStub(Request::class);
        $request->method('getStringQuery')->willReturnCallback(
            static fn(string $k, string $d = ''): string => $k === 'group' ? 'file' : $d,
        );

        $response = $controller->fieldPopulation($request);
        // json_encode([]) would be []; object semantics must keep it {}.
        $this->assertStringContainsString('"data":{}', (string) $response->getBody());
    }

    public function testFieldPopulationRejectsUnknownGroup(): void
    {
        $service = self::createStub(\App\Web\Services\MediaTableService::class);
        $service->method('fetchGroupFieldPopulation')
            ->willReturn(Result::invalidArgumentFailure('Unknown group: nope', LogLevel::Warning)->withCategory('FieldPopulationRepository'));

        $controller = $this->buildController([\App\Web\Services\MediaTableService::class => $service]);

        $request = self::createStub(Request::class);
        $request->method('getStringQuery')->willReturnCallback(
            static fn(string $k, string $d = ''): string => $k === 'group' ? 'nope' : $d,
        );

        $response = $controller->fieldPopulation($request);
        $this->assertSame(400, $response->getStatusCode());
        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertFalse($decoded['ok']);
    }
    // The table fragment's template variables

    /**
     * The table partial reads ten named variables, and each is mapped from one payload
     * key by hand. Every one of those mappings escaped a mutation baseline. The payload
     * key could be swapped for the fallback (`[] ?? $payload['rows']` always yields `[]`),
     * and nothing asserted a single one.
     *
     * A dropped mapping is not an error anywhere: the partial reads an undefined variable
     * as empty, so the table renders with no rows, or with no columns, or with every cell
     * unstyled. Which reads as "the filter matched nothing" rather than as a bug.
     */
    public function testEveryTableTemplateVariableComesFromItsOwnPayloadKey(): void
    {
        $evaluator = new \App\Web\Services\StyleEvaluator(
            [],
            new \App\Web\Services\MediaServerGroupVisibility(
                StubConnectionRegistry::allScanProviders()->providers(),
            ),
        );
        $payload = [
            'rows'                   => [['id' => 1, 'filename' => 'a.mkv']],
            'meta'                   => ['page' => 3],
            'state'                  => ['view' => 'folder', 'q' => 'needle'],
            'visible_column_keys'    => ['file.filename'],
            'visible_column_configs' => [['key' => 'file.filename']],
            'column_metadata'        => [['key' => 'file.filename', 'label' => 'Filename']],
            'column_sort_keys'       => ['file.filename' => 'filename'],
            'style_evaluator'        => $evaluator,
        ];

        $vars = $this->tableFragmentVars($payload);

        self::assertSame($payload['rows'], $vars['rows']);
        self::assertSame($payload['meta'], $vars['meta']);
        self::assertSame($payload['state'], $vars['state']);
        self::assertSame($payload['visible_column_keys'], $vars['visibleColumnKeys']);
        self::assertSame($payload['visible_column_configs'], $vars['visibleColumnConfigs']);
        self::assertSame($payload['column_metadata'], $vars['columnMetadata']);
        self::assertArrayNotHasKey('columnBuilderGroups', $vars);
        self::assertSame($evaluator, $vars['styleEvaluator'], 'the evaluator must be the payload\'s own instance');
        self::assertArrayHasKey('fileIconMap', $vars, 'the icon map is the controller\'s own, not the payload\'s');
        self::assertArrayHasKey('libraryPaths', $vars);
    }

    /**
     * A payload missing a key falls back to that key's own documented empty rather than to
     * a neighbor's value. The fallbacks exist because the deferred shell and the tree
     * branch each carry a different subset.
     */
    public function testAnAbsentPayloadKeyFallsBackToItsOwnEmpty(): void
    {
        $vars = $this->tableFragmentVars([]);

        self::assertSame([], $vars['rows']);
        self::assertSame([], $vars['meta']);
        self::assertSame([], $vars['state']);
        self::assertSame([], $vars['visibleColumnKeys']);
        self::assertSame([], $vars['visibleColumnConfigs']);
        self::assertSame([], $vars['columnMetadata']);
        self::assertArrayNotHasKey('columnBuilderGroups', $vars);
        self::assertNull($vars['styleEvaluator'], 'no evaluator is null, never a stand-in that decides nothing');
    }

    /**
     * The row-count header the client reads to decide whether to show the empty state
     * counts the rows actually rendered. Asserted alongside the view header, which the
     * client reads to keep its own mode in step.
     */
    public function testTheFragmentHeadersReportTheRenderedRowCountAndView(): void
    {
        $response = $this->tableFragmentResponse([
            'rows'  => [['id' => 1], ['id' => 2], ['id' => 3]],
            'state' => ['view' => 'folder'],
        ]);

        self::assertSame('3', $response->getHeaders()['X-Media-Table-Row-Count'] ?? null);
        self::assertSame('folder', $response->getHeaders()['X-Media-Table-View'] ?? null);
    }

    /** An empty table still reports its count, so the client can tell empty from broken. */
    public function testAnEmptyFragmentReportsZeroRatherThanNoHeader(): void
    {
        $response = $this->tableFragmentResponse(['rows' => [], 'state' => []]);

        self::assertSame('0', $response->getHeaders()['X-Media-Table-Row-Count'] ?? null);
        self::assertSame('', $response->getHeaders()['X-Media-Table-View'] ?? null);
    }

    // The HTMX target switch

    /**
     * One route, three answers, chosen by the `HX-Target` header alone: the suggestions
     * list, the column-preset `<select>`, and the table fragment. Each escaped a baseline.
     * the two named targets could be compared with `!==` and the default could be returned
     * for all three, which swaps one control's markup into another's slot.
     *
     * What lands where is not recoverable by the client: HTMX swaps whatever comes back
     * into the element it asked for, so a preset `<select>` arriving at the table target
     * replaces the whole table with a dropdown.
     */
    #[DataProvider('htmxTargetsAndTheirPartials')]
    public function testTheHtmxTargetHeaderChoosesWhichPartialIsRendered(string $target, string $expectedPartial): void
    {
        $rendered = [];
        $viewRenderer = self::createStub(\App\Web\Templating\ViewRenderer::class);
        $viewRenderer->method('render')->willReturnCallback(
            static function (string $template) use (&$rendered): string {
                $rendered[] = $template;

                return '<div></div>';
            },
        );

        $mediaTableService = self::createStub(\App\Web\Services\MediaTableService::class);
        $mediaTableService->method('fetchRows')->willReturn(Result::successWithArray([
            'rows' => [], 'state' => [], 'column_presets' => [],
        ], 'ok'));
        $mediaTableService->method('fetchSearchSuggestions')->willReturn(Result::successWithArray([
            'query' => '', 'items' => [], 'has_more' => false, 'shown_count' => 0,
        ], 'ok'));

        $request = new Request('GET', '/media', [], ['HX-Request' => 'true', 'HX-Target' => $target], [], []);

        $this->buildController([
            \App\Web\Services\MediaTableService::class   => $mediaTableService,
            \App\Web\Templating\ViewRenderer::class        => $viewRenderer,
            \App\Library\Libraries\LibraryRepository::class => self::libraryRepositoryWithNoPaths(),
        ])->index($request);

        self::assertContains($expectedPartial, $rendered, 'HX-Target ' . $target);
    }

    /** @return array<string, array{string, string}> */
    public static function htmxTargetsAndTheirPartials(): array
    {
        return [
            'the column-preset select' => ['column-preset-select-wrap', 'partials/column-preset-select.php'],
            'the search suggestions'   => ['top-search-suggestions', 'partials/top-search-suggestions.php'],
            'anything else is the table' => ['media-table-wrap', 'partials/media-table.php'],
            'no target at all'         => ['', 'partials/media-table.php'],
        ];
    }

    /** `part=files` asks for the files that hold the query, and their answer says it is that part. */
    public function testTheFilePartOfASearchIsItsOwnAnswer(): void
    {
        $seen = [];
        $viewRenderer = self::createStub(\App\Web\Templating\ViewRenderer::class);
        $viewRenderer->method('render')->willReturnCallback(static function (string $template, array $vars) use (&$seen): string {
            $seen = $vars;

            return '<div></div>';
        });
        $mediaTableService = $this->createMock(\App\Web\Services\MediaTableService::class);
        $mediaTableService->expects(self::never())->method('fetchSearchSuggestions');
        $mediaTableService->expects(self::once())->method('fetchFileSuggestions')->willReturn(Result::successWithArray([
            'query' => 'flux', 'items' => [], 'has_more' => false, 'shown_count' => 0, 'stopped' => true,
        ], 'ok'));

        $this->buildController([
            \App\Web\Services\MediaTableService::class => $mediaTableService,
            \App\Web\Templating\ViewRenderer::class => $viewRenderer,
        ])->searchSuggestions(new Request('GET', '/media/search', ['q' => 'flux', 'part' => 'files', 'follows' => '1'], ['HX-Request' => 'true'], [], []));

        self::assertSame(
            ['flux', 'files', true, true, false, false],
            [$seen['query'], $seen['part'], $seen['followsHits'], $seen['stopped'], $seen['fileSearch'], $seen['closeSearch']],
        );
    }

    /** `part=close` asks for the close matches, and the first part says whether to ask for them. */
    public function testTheCloseMatchesOfASearchAreTheirOwnAnswer(): void
    {
        $seen = [];
        $viewRenderer = self::createStub(\App\Web\Templating\ViewRenderer::class);
        $viewRenderer->method('render')->willReturnCallback(static function (string $template, array $vars) use (&$seen): string {
            $seen[] = [$vars['query'], $vars['part'], $vars['closeSearch'], $vars['stopped'], $vars['shown_count']];

            return '<div></div>';
        });
        $mediaTableService = $this->createMock(\App\Web\Services\MediaTableService::class);
        $mediaTableService->expects(self::once())->method('fetchSearchSuggestions')->willReturn(Result::successWithArray([
            'query' => 'frends', 'items' => [], 'has_more' => false, 'shown_count' => 0, 'stopped' => false, 'close_search' => true,
        ], 'ok'));
        $mediaTableService->expects(self::once())->method('fetchCloseSuggestions')->willReturn(Result::successWithArray([
            'query' => 'frends', 'items' => [], 'shown_count' => 1,
        ], 'ok'));
        $controller = $this->buildController([
            \App\Web\Services\MediaTableService::class => $mediaTableService,
            \App\Web\Templating\ViewRenderer::class => $viewRenderer,
        ]);

        $controller->searchSuggestions(new Request('GET', '/media/search', ['q' => 'frends'], ['HX-Request' => 'true'], [], []));
        $controller->searchSuggestions(new Request('GET', '/media/search', ['q' => 'frends', 'part' => 'close'], ['HX-Request' => 'true'], [], []));

        self::assertSame([['frends', '', true, false, 0], ['frends', 'close', false, false, 1]], $seen);
    }

    /**
     * The template variables the two matched targets are given come from the payload's own
     * keys. The preset `<select>` renders from `column_presets`, and reading it from the wrong
     * key renders a dropdown that lists nothing.
     */
    public function testThePresetSelectPartialIsGivenItsOwnPayloadKeys(): void
    {
        $seen = null;
        $viewRenderer = self::createStub(\App\Web\Templating\ViewRenderer::class);
        $viewRenderer->method('render')->willReturnCallback(
            static function (string $template, array $vars) use (&$seen): string {
                if ($template === 'partials/column-preset-select.php') {
                    $seen = $vars;
                }

                return '<div></div>';
            },
        );

        $mediaTableService = self::createStub(\App\Web\Services\MediaTableService::class);
        $mediaTableService->method('fetchRows')->willReturn(Result::successWithArray([
            'rows'                     => [],
            'state'                    => ['view' => 'flat'],
            'column_presets'           => [['id' => '11', 'name' => 'Wide']],
        ], 'ok'));

        $request = new Request('GET', '/media', [], [
            'HX-Request' => 'true',
            'HX-Target'  => 'column-preset-select-wrap',
        ], [], []);

        $this->buildController([
            \App\Web\Services\MediaTableService::class   => $mediaTableService,
            \App\Web\Templating\ViewRenderer::class        => $viewRenderer,
            \App\Library\Libraries\LibraryRepository::class => self::libraryRepositoryWithNoPaths(),
        ])->index($request);

        self::assertIsArray($seen);
        self::assertSame([['id' => '11', 'name' => 'Wide']], $seen['columnPresets']);
        self::assertArrayNotHasKey('defaultColumnPresetId', $seen);
        self::assertSame(['view' => 'flat'], $seen['state']);
    }

    /**
     * A `path` naming a share on another computer outside every library is never asked
     * about, so a link that names one cannot make the server open a connection to it.
     */
    public function testAPathOutsideEveryLibraryIsNeverAsked(): void
    {
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $libraries = self::libraryRepositoryStub();
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray(['/library'], 'ok'));
        $libraries->method('listPathSources')->willReturn(Result::successWithArray([]));
        $mediaTableService = self::createStub(\App\Web\Services\MediaTableService::class);
        $mediaTableService->method('fetchRows')->willReturn(Result::successWithArray(['rows' => []], 'ok'));

        $this->buildController([
            \App\Web\Services\MediaTableService::class      => $mediaTableService,
            \App\Library\Libraries\LibraryRepository::class => $libraries,
            \App\Core\Files\UnreachableRootGuard::class     => \Tests\Support\Files\ProbeGuardFactory::silentShare('//attacker/share', $disk),
        ])->index(new Request('GET', '/media', ['path' => '//attacker/share/x.mkv'], ['Accept' => 'application/json'], [], []));

        self::assertSame([], $disk->asked);
    }

    /** A JSON request is answered with the payload under `data`, never with markup. */
    public function testAJsonRequestIsAnsweredWithThePayloadRatherThanMarkup(): void
    {
        $viewRenderer = $this->createMock(\App\Web\Templating\ViewRenderer::class);
        $viewRenderer->expects(self::never())->method('render');

        $mediaTableService = self::createStub(\App\Web\Services\MediaTableService::class);
        $mediaTableService->method('fetchRows')->willReturn(Result::successWithArray(['rows' => [['id' => 9]]], 'ok'));

        $request = new Request('GET', '/media', [], ['Accept' => 'application/json'], [], []);

        $response = $this->buildController([
            \App\Web\Services\MediaTableService::class   => $mediaTableService,
            \App\Web\Templating\ViewRenderer::class        => $viewRenderer,
            \App\Library\Libraries\LibraryRepository::class => self::libraryRepositoryWithNoPaths(),
        ])->index($request);

        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        self::assertTrue($decoded['ok'] ?? null);
        self::assertSame(['rows' => [['id' => 9]]], $decoded['data'] ?? null);
    }

    /**
     * Render one table fragment and return the variables the partial was handed.
     *
     * @param  array<string, mixed> $payload
     * @return array<array-key, mixed>
     */
    private function tableFragmentVars(array $payload): array
    {
        $seen = null;
        $viewRenderer = self::createStub(\App\Web\Templating\ViewRenderer::class);
        $viewRenderer->method('render')->willReturnCallback(
            static function (string $template, array $vars) use (&$seen): string {
                if ($template === 'partials/media-table.php') {
                    $seen = $vars;
                }

                return '<table></table>';
            },
        );

        $this->renderFragment($payload, $viewRenderer);

        self::assertIsArray($seen, 'the table partial was never rendered');

        return $seen;
    }

    public function testTheTableFragmentReceivesTaskProvenance(): void
    {
        $provenance = [
            'task_label' => 'Find Abnormal Episode Size',
            'run_at' => '2026-09-21 20:00:02',
            'options' => ['deviation_ratio' => 1.0],
        ];
        $vars = $this->tableFragmentVars([
            'rows' => [],
            'state' => ['view' => 'flat'],
            'task_result_context' => $provenance,
        ]);

        self::assertSame($provenance, $vars['task_result_context']);
    }

    /** @param array<string, mixed> $payload */
    private function tableFragmentResponse(array $payload): Response
    {
        $viewRenderer = self::createStub(\App\Web\Templating\ViewRenderer::class);
        $viewRenderer->method('render')->willReturn('<table></table>');

        return $this->renderFragment($payload, $viewRenderer);
    }

    /** @param array<string, mixed> $payload */
    private function renderFragment(array $payload, \App\Web\Templating\ViewRenderer $viewRenderer): Response
    {
        $mediaTableService = self::createStub(\App\Web\Services\MediaTableService::class);
        $mediaTableService->method('fetchRows')->willReturn(Result::successWithArray($payload, 'ok'));

        $request = new Request('GET', '/media', [], ['HX-Request' => 'true'], [], []);

        return $this->buildController([
            \App\Web\Services\MediaTableService::class   => $mediaTableService,
            \App\Web\Templating\ViewRenderer::class        => $viewRenderer,
            \App\Library\Libraries\LibraryRepository::class => self::libraryRepositoryWithNoPaths(),
        ])->index($request);
    }

    /**
     * The fragment renderer asks for every library path on its way through; `Result` is
     * final, so a bare stub cannot answer and the call fatals inside the controller.
     */
    private static function libraryRepositoryWithNoPaths(): \App\Library\Libraries\LibraryRepository
    {
        $repository = self::libraryRepositoryStub();
        $repository->method('listPathStrings')->willReturn(Result::successWithArray([], 'ok'));
        $repository->method('listPathSources')->willReturn(Result::successWithArray([]));

        return $repository;
    }
    /**
     * A library repository stub that says whether any library holds a file. `Result` is final,
     * so a bare stub cannot answer the full page's probe.
     */
    private static function libraryRepositoryStub(bool $hasFiles = true): \App\Library\Libraries\LibraryRepository&\PHPUnit\Framework\MockObject\Stub
    {
        $repository = self::createStub(\App\Library\Libraries\LibraryRepository::class);
        $repository->method('hasLibraryFiles')->willReturn(Result::successWithBool($hasFiles));

        return $repository;
    }

    /**
     * The panel waits folded while no library holds a file, and only where the preference shows
     * it. A failed probe shows the panel.
     *
     * @param Result<bool> $probe
     */
    #[DataProvider('panelAwaitingFilesCases')]
    public function testFullPageFoldsThePanelWhileNoLibraryHoldsAFile(string $headerVisibility, Result $probe, bool $visible, bool $awaits): void
    {
        $this->seedGateValue('ui.default_header_visibility', $headerVisibility);
        $libraries = self::createStub(\App\Library\Libraries\LibraryRepository::class);
        $libraries->method('hasLibraryFiles')->willReturn($probe);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([]));
        $libraries->method('listPathSources')->willReturn(Result::successWithArray([]));
        $service = self::createStub(\App\Web\Services\MediaTableService::class);
        $service->method('fetchRows')->willReturnCallback(fn(MediaQueryState $state): Result => Result::successWithArray($this->indexPayload($state)));
        $service->method('fetchPageShell')->willReturnCallback(fn(MediaQueryState $state): Result => Result::successWithArray($this->indexPayload($state, true)));
        /** @var array<string, mixed> $page */
        $page = [];
        $renderer = self::createStub(\App\Web\Templating\ViewRenderer::class);
        $renderer->method('render')->willReturnCallback(
            static function (string $template, array $vars = []) use (&$page): string {
                if ($template === 'pages/media-table.php') {
                    $page = $vars;
                }
                return '';
            },
        );

        @$this->buildController([
            \App\Web\Services\MediaTableService::class      => $service,
            \App\Library\Libraries\LibraryRepository::class => $libraries,
            \App\Web\Templating\ViewRenderer::class         => $renderer,
        ])->index($this->mockIndexRequest());

        self::assertSame(
            ['mediaDetailShellVisible' => $visible, 'mediaPanelAwaitsFiles' => $awaits],
            ['mediaDetailShellVisible' => $page['mediaDetailShellVisible'] ?? null, 'mediaPanelAwaitsFiles' => $page['mediaPanelAwaitsFiles'] ?? null],
        );
    }

    /** @return iterable<string, array{string, Result<bool>, bool, bool}> */
    public static function panelAwaitingFilesCases(): iterable
    {
        yield 'no file, shown by preference' => ['show', Result::successWithBool(false), false, true];
        yield 'a file, shown by preference' => ['show', Result::successWithBool(true), true, false];
        yield 'no file, hidden by preference' => ['hide', Result::successWithBool(false), false, false];
        yield 'failed probe' => ['show', Result::databaseFailure('locked'), true, false];
    }

    /** Full pages retain payload fields, saved controls, and subscription topics. */
    public function testFullPagePassesPayloadControlsAndMercureTopicsToItsViews(): void
    {
        $payload = [
            'rows' => [['id' => 41, 'filename' => 'Harbor.mkv']],
            'meta' => ['page' => 2, 'returned_rows' => 1],
            'state' => ['view' => 'flat', 'q' => 'needle'],
            'libraries' => [['id' => 8, 'name' => 'Main']],
            'filter_presets' => [['id' => 'filter-one']],
            'column_presets' => [['id' => 'columns-one']],
            'style_presets' => [['id' => 'style-one']],
            'active_style_preset_ids' => ['style-one'],
            'work_folder_name' => 'Review',
            'column_metadata' => [['key' => 'file.filename', 'label' => 'Filename']],
            'column_sort_keys' => ['file.filename' => 'filename'],
            'condition_labels' => [['group' => 'file', 'label' => 'File', 'multi_track' => false, 'fields' => [['field' => 'filename', 'label' => 'Filename']]]],
            'filter_lookup_data' => ['libraries' => [['id' => 8]], 'mediamanager_tags' => ['tag'], 'mediamanager_custom_formats' => ['format']],
            'visible_column_keys' => ['file.filename'],
            'visible_column_configs' => [['key' => 'file.filename']],
            'defer_initial_table_fetch' => true,
            'task_result_context' => ['job_id' => 12],
        ];
        foreach ([
            'ui.default_header_visibility' => 'hide', 'ui.folder_row_style' => 'Shaded ',
            'ui.tree_guide_lines' => '1',
            'ui.table_auto_expand_columns' => '1', 'ui.table_thin_scrollbars' => '1',
            'ui.table_grid_lines' => '0',
            'ui.table_row_checkboxes' => '0', 'ui.table_natural_sort' => '1',
            'ui.check_file' => '0',
            'ui.tree_double_click_navigate' => '0', 'ui.tree_title_pre_expand_depth' => '3',
            'path_nav.show_filter_chips' => '0', 'ui.jump_keeps_filter_preset' => '0',
            'ui.jump_keeps_search' => '1', 'ui.jump_keeps_temp_filter' => '1',
            'ui.tags_all_libraries' => '0',
        ] as $key => $value) {
            $this->seedGateValue($key, $value);
        }
        $service = self::createStub(\App\Web\Services\MediaTableService::class);
        $service->method('fetchRows')->willReturn(Result::successWithArray($payload));
        $libraries = self::libraryRepositoryStub();
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray(['/library']));
        $libraries->method('listPathSources')->willReturn(Result::successWithArray(['/library' => ['plex']]));
        $csrf = self::createStub(\App\Web\Security\CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn('page-csrf');
        /** @var array<string, array<string, mixed>> $rendered */
        $rendered = [];
        $renderer = self::createStub(\App\Web\Templating\ViewRenderer::class);
        $renderer->method('render')->willReturnCallback(
            static function (string $template, array $vars = []) use (&$rendered): string {
                $rendered[$template] = $vars;
                return $template === 'pages/media-table.php' ? '<main>media</main>' : '<html>layout</html>';
            },
        );
        $mercure = new \App\Realtime\Mercure\MercureSettings('/.well-known/mercure', null, null, true);
        $controller = $this->buildController([
            \App\Web\Services\MediaTableService::class => $service,
            \App\Library\Libraries\LibraryRepository::class => $libraries,
            \App\Web\Templating\ViewRenderer::class => $renderer,
            \App\Web\Security\CsrfService::class => $csrf,
            \App\Realtime\Mercure\MercureSettings::class => $mercure,
        ]);
        $response = $controller->index($this->mockIndexRequest(['view' => 'flat', 'q' => 'needle']));
        self::assertSame([200, '<html>layout</html>'], [$response->getStatusCode(), $response->getBody()]);
        self::assertArrayHasKey('pages/media-table.php', $rendered);
        self::assertArrayHasKey('layout.php', $rendered);
        $page = $rendered['pages/media-table.php'];
        foreach ([
            'rows' => 'rows', 'meta' => 'meta', 'state' => 'state', 'libraries' => 'libraries',
            'filterPresets' => 'filter_presets', 'columnPresets' => 'column_presets',
            'stylePresets' => 'style_presets', 'activeStylePresetIds' => 'active_style_preset_ids',
            'workFolderName' => 'work_folder_name', 'columnMetadata' => 'column_metadata',
            'columnSortKeys' => 'column_sort_keys', 'conditionLabels' => 'condition_labels',
            'filterLookupData' => 'filter_lookup_data', 'visibleColumnKeys' => 'visible_column_keys',
            'visibleColumnConfigs' => 'visible_column_configs',
            'task_result_context' => 'task_result_context',
        ] as $viewKey => $payloadKey) {
            self::assertArrayHasKey($viewKey, $page);
            self::assertSame($payload[$payloadKey], $page[$viewKey], $viewKey);
        }
        foreach ([
            'deferInitialTableFetch' => true, 'folderRowStyle' => 'shaded', 'treeGuideLines' => true, 'autoExpandColumns' => true,
            'tableThinScrollbars' => true, 'tableGridLines' => false, 'tableRowCheckboxes' => false, 'naturalSort' => true,
            'checkFilesOnDisk' => false,
            'treeDoubleClickNavigate' => false, 'treeTitlePreExpandDepth' => 3,
            'mediaDetailShellVisible' => false, 'libraryPaths' => ['/library'],
            'libraryPathSources' => ['/library' => ['plex']],
        ] as $key => $value) {
            self::assertArrayHasKey($key, $page);
            self::assertSame($value, $page[$key], $key);
        }
        $topics = [
            \App\Realtime\Mercure\MercureTopics::tasks(), \App\Realtime\Mercure\MercureTopics::mem(),
            \App\Realtime\Mercure\MercureTopics::libraryStats(),
            \App\Realtime\Mercure\MercureTopics::mediaRows(), \App\Realtime\Mercure\MercureTopics::titleTags(),
        ];
        self::assertSame($mercure->subscribeUrl($topics), $page['mercureUrl']);
        self::assertSame([
            'pageTitle' => 'Tabularr', 'contentHtml' => '<main>media</main>', 'activeNav' => 'media-table',
            'topSearchValue' => 'needle', 'csrfToken' => 'page-csrf', 'mercureUrl' => $mercure->subscribeUrl($topics),
            'showFilterChipsInPathBar' => false, 'jumpKeepsFilterPreset' => false,
            'jumpKeepsSearch' => true, 'jumpKeepsTempFilter' => true,
            'titleKeepsFilterPreset' => false, 'titleKeepsTempFilter' => false,
            'tagsAllLibraries' => false,
        ], $rendered['layout.php']);
    }


}
