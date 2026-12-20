<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\SettingsRegistry;
use App\Config\SettingsStoreReader;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Libraries\LibraryRepository;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Statistics\LibraryStatisticsCache;
use App\MediaTable\Presets\UiPresetRepository;
use App\Realtime\Mercure\MercureSettings;
use App\Scheduling\ScheduleZoneRealigner;
use App\Web\Config\SettingsPage;
use App\Web\Controllers\SettingsController;
use App\Web\Controllers\SettingsSaveController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\CsrfService;
use App\Web\Services\RebuildTitleMetadataTaskLauncher;
use App\Web\Services\ThemeDiscovery;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The load-bearing contract of the single-owner split: a save reaches exactly ONE
 * store. A file-backed key must never touch app_settings, and a db-backed key must
 * never rewrite config.json. The pre-2026-07 design wrote both for every key, which
 * produced per-key-inconsistent read precedence and DB restores that resurrected
 * another deployment's Mercure keys.
 */
#[AllowMockObjectsWithoutExpectations]
final class SettingsSaveControllerStoreRoutingTest extends TestCase
{
    use CreatesTemporaryDirectories;
    private AppSettingsRepository&Stub $appSettingsRepository;
    /** The extension groups the Libraries save resolves `@group` references against. */
    private ExtensionGroupService&MockObject $extensionGroups;
    private SettingsSaveController $controller;
    /** @var \Closure(ViewRenderer): SettingsSaveController */
    private \Closure $build;
    /** @var \Closure(ViewRenderer): SettingsController */
    private \Closure $buildPages;
    private string $configPath;
    /** @var list<string> Every key handed to upsertRaw during a test. */
    private array $upsertedKeys = [];

    /** @var array<string, int> */
    private array $retentionDays = [];

    /** @var list<string> messages the save recorded as events, in order */
    private array $recordedEvents = [];

    /** How many times a save marked the library statistics stale. */
    private int $staleMarks = 0;

    /** The metadata merge launcher a test watches, or null for a plain stub. */
    private ?RebuildTitleMetadataTaskLauncher $mergeLauncher = null;

    /**
     * What the CSRF service answers. A property rather than a fixed stub so a test can
     * drive the same controller through its refusal. Every save handler consults the
     * service on the way in, and the refusal branch is a different response, not a
     * different controller.
     */
    private bool $csrfValid = true;

    protected function setUp(): void
    {
        $this->configPath = $this->createTemporaryDirectory('settings-routing') . '/settings-routing.json';
        file_put_contents($this->configPath, (string) json_encode([
            'schema_version' => 2,
            'global_config'  => [
                'trash_dir'         => '/old/trash',
                'minimum_log_level' => 'info',
            ],
            'connections'    => [],
            'libraries'      => [],
        ], JSON_PRETTY_PRINT));

        $this->appSettingsRepository = self::createStub(AppSettingsRepository::class);
        $this->appSettingsRepository->method('getByKey')->willReturn(Result::successWithArray([]));
        $this->appSettingsRepository->method('upsertRaw')
            ->willReturnCallback(function (string $key): Result {
                $this->upsertedKeys[] = $key;
                return Result::success('saved');
            });

        $resultHandler = self::createStub(ResultHandler::class);

        // Real groups, so a `@group` reference in an extension field can resolve. And an
        // unknown one can be told apart from it. `video`, `audio` and `disc`, because
        // `library.enrich.only_extensions` ships as `@audio, @video, @disc`: a stub that knows
        // fewer makes the registry's own default an unknown group, and the save handler
        // correctly refuses it. Which reads in this file as "the page drops the key" rather
        // than as a mock that is behind the registry.
        $this->extensionGroups = $this->createMock(ExtensionGroupService::class);
        $this->extensionGroups->method('getMergedGroups')->willReturn([
            'video' => ['mkv', 'mp4'],
            'audio' => ['flac', 'mp3'],
            'disc'  => ['img', 'iso'],
        ]);

        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);
        $config->method('settingInt')->willReturnCallback(
            fn(string $key): int => $this->retentionDays[$key] ?? SettingsRegistry::defaultInt($key),
        );

        $csrf = self::createStub(CsrfService::class);
        $csrf->method('validateRequest')->willReturnCallback(fn(): bool => $this->csrfValid);
        $csrf->method('ensureSessionToken')->willReturn('tok');

        $versionedCache = self::createStub(VersionedCache::class);
        $versionedCache->method('bump')->willReturn(Result::successWithInt(1));

        // final + zero-dependency: used for real, it just scans web/assets/css/themes.
        $themeDiscovery = new ThemeDiscovery();

        $storeReader = new SettingsStoreReader(
            $this->appSettingsRepository,
            new ConfigDocumentLoader(),
            $config,
            $resultHandler,
        );

        $zoneRealigner = self::createStub(ScheduleZoneRealigner::class);
        $zoneRealigner->method('realignFrom')->willReturn(Result::success());

        $this->build = fn(ViewRenderer $viewRenderer): SettingsSaveController => new SettingsSaveController(
            $this->appSettingsRepository,
            $viewRenderer,
            $resultHandler,
            $this->silentLogger($config),
            $themeDiscovery,
            $config,
            new ConfigJsonStore(
                new ConfigDocumentLoader(),
                new ConfigNormalizer(),
                $versionedCache,
                $resultHandler,
            ),
            self::createStub(MetadataSourcePrecedence::class),
            $this->mergeLauncher ?? self::createStub(RebuildTitleMetadataTaskLauncher::class),
            $storeReader,
            $this->versionTagPresenter(),
            $this->extensionGroups,
            $this->spyRecorder(),
            $this->statisticsCache(),
            new \App\Core\Process\ToolLocator(new \App\Core\Process\ToolPathSettings($config), \Tests\Support\ManagedTools::none(), []),
            new \App\Core\Process\ToolPathSettings($config),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            new \App\Backup\LibraryList\LibraryListFolder($config, \Tests\Support\LibraryPathGuardFactory::empty()),
            self::createStub(\App\Library\Access\LibraryRootWriteVerifier::class),
            $zoneRealigner,
            new \App\Web\Services\SettingsSearchIndex(__DIR__ . '/../../../../src/Web/Views'),
            self::createStub(\App\Library\Exclusions\AppFolderPlaces::class),
            \Tests\Support\OnlinePresetsFactory::of(self::createStub(\App\Core\Http\HttpClient::class), $config),
            new \App\Web\Services\TopbarPagesNotifier(
                self::createConfiguredStub(\App\Realtime\Mercure\MercurePublisher::class, ['publishEvent' => \App\Core\Models\Result::success()]),
                new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)),
            ),
            new \App\Web\Services\ProviderMatchesNotifier(
                self::createConfiguredStub(\App\Realtime\Mercure\MercurePublisher::class, ['publishEvent' => \App\Core\Models\Result::success()]),
                new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)),
            ),
        );

        // The page that renders what the saves above write, for the one case that holds the
        // load list and the save list in step.
        $this->buildPages = fn(ViewRenderer $viewRenderer): SettingsController => new SettingsController(
            $this->appSettingsRepository,
            self::createStub(UiPresetRepository::class),
            $viewRenderer,
            $resultHandler,
            $csrf,
            $this->silentLogger($config),
            $themeDiscovery,
            self::createStub(LibraryRepository::class),
            new MercureSettings('', null, null, false),
            $config,
            $storeReader,
            StubConnectionRegistry::empty()->providers(),
            new AutomaticSettings(),
            $this->versionTagPresenter(),
            new \App\Tasks\Execution\TaskRegistry(),
            new \App\Backup\LibraryList\LibraryListFolder($config, \Tests\Support\LibraryPathGuardFactory::empty()),
            $this->libraryHistory(),
            new \App\Core\Utils\DateFormatterFactory($config, new AutomaticSettings()),
            // Sign-in is off in this config, so the check asks nothing of the account.
            new \App\Web\Security\CurrentPasswordCheck(
                self::createStub(\App\Auth\UserRepository::class),
                new \App\Web\Security\PasswordHasher(new \App\Web\Security\CommonPasswords()),
                new \App\Web\Security\LoginRateLimiter(self::createStub(\App\Auth\LoginAttemptRepository::class), $resultHandler, self::createStub(\App\Core\Logging\LoggerInterface::class)),
                new \App\Web\Security\AuthPolicyFactory($config),
                $resultHandler,
                self::createStub(\App\Web\Security\KnownBrowser::class),
            ),
            new \App\Web\Services\RestoreReportDialog(
                self::createStub(\App\Backup\RestoreReportService::class),
                new \App\Core\Utils\ByteFormatter(),
                self::createStub(ViewRenderer::class),
            ),
            self::createStub(\App\Library\Files\LibraryFileCount::class),
            self::createStub(\App\MediaProcessing\Subtitles\Checks\SubtitleChecks::class),
            new \App\Web\ValueCatalogs\LanguageCatalog(new \App\Core\Utils\LanguageUtils()),
            new \App\Updates\UpdateSettings(self::createStub(\App\Config\Config::class)),
            new \App\MediaServer\WatchHistory\WatchHistoryReach(new \App\MediaServer\WatchHistory\MediaServerWatchHistories([]), \Tests\Support\StubConnectionRegistry::empty()),
            new \App\Backup\SetAsideFiles(self::createStub(\App\Config\Config::class)),
        );

        $this->controller = $this->controllerWithRenderer(self::createStub(ViewRenderer::class));
    }

    /**
     * Most tests here assert on the store a save reached, so the renderer is inert.
     * The render-path test needs to see what the view was handed, which is the only
     * reason the wiring is a factory rather than a single object built in setUp().
     */
    private function controllerWithRenderer(ViewRenderer $viewRenderer): SettingsSaveController
    {
        return ($this->build)($viewRenderer);
    }

    /** Counts the stale marks, so "only when an enrichment rule changed" is testable. */
    private function statisticsCache(): LibraryStatisticsCache
    {
        $cache = self::createStub(LibraryStatisticsCache::class);
        $cache->method('markAllStale')->willReturnCallback(function (): Result {
            $this->staleMarks++;
            return Result::success();
        });

        return $cache;
    }

    /** Captures the sentences a save recorded, so "only when something changed" is testable. */
    private function spyRecorder(): \App\Core\Events\EventRecorder
    {
        $recorder = self::createStub(\App\Core\Events\EventRecorder::class);
        $recorder->method('record')->willReturnCallback(
            function (\App\Core\Events\EventType $type, string $message): void {
                $this->recordedEvents[] = $message;
            },
        );

        return $recorder;
    }

    private function versionTagPresenter(): \App\Web\Presenters\VersionTagSettingsPresenter
    {
        $presenter = self::createStub(\App\Web\Presenters\VersionTagSettingsPresenter::class);
        $presenter->method('viewData')->willReturn([
            'previewHtml'          => '',
            'warning'              => '',
            'warningHtml'          => '',
            'hasServarrConnection' => false,
        ]);
        $presenter->method('warningOobHtml')->willReturn('');

        return $presenter;
    }

    /** Logger is final, so a real one at the Silent threshold with no sinks stands in. */
    private function silentLogger(Config $config): Logger
    {
        return new Logger(
            LogThreshold::Silent,
            LogThreshold::Silent,
            new LogClock($config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            new TaskLogCapture(),
        );
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    private function request(array $body, array $headers = []): Request&Stub
    {
        $request = self::createStub(Request::class);
        $request->method('getInputParam')
            ->willReturnCallback(
                static fn(string $key, mixed $default = null): mixed => $body[$key] ?? $default,
            );
        $request->method('getStringInput')
            ->willReturnCallback(
                static fn(string $key, string $default = ''): string => is_string($body[$key] ?? null)
                    ? $body[$key]
                    : $default,
            );
        $request->method('getBodyParams')->willReturn($body);
        $request->method('getHeader')
            ->willReturnCallback(
                static function (string $name, ?string $default = null) use ($headers): ?string {
                    foreach ($headers as $headerName => $value) {
                        if (strcasecmp($headerName, $name) === 0) {
                            return $value;
                        }
                    }

                    return $default;
                },
            );

        return $request;
    }

    /** @return array<string, mixed> */
    private function globalConfig(): array
    {
        $raw = (string) file_get_contents($this->configPath);
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['global_config']);

        /** @var array<string, mixed> $globalConfig */
        $globalConfig = $decoded['global_config'];

        return $globalConfig;
    }

    /**
     * The General page saves both stores (dirs + log level are file-backed; theme,
     * date format, timezone are db). The contract is not "this page never writes
     * app_settings". It is that no *file-backed* key ever does.
     */
    /**
     * A configured directory that does not exist is not a degraded setting. It stops
     * EVERY task, including the ones that never touch it.
     *
     * `DirectoryValidator` treats a missing configured directory as fatal, so a NAS
     * operator who typed a `trash_dir` that did not exist yet got a working install whose
     * every task then refused with "Trash Directory does not exist". `rename-from-mediainfo`
     * included. The field showed a live "Directory does not exist" status the whole time,
     * but the save took the value anyway. A library path is refused at save for exactly
     * this reason; these two had no business differing.
     */
    public function testSavingADirectoryThatDoesNotExistIsRefused(): void
    {
        $missing = $this->createTemporaryDirectory('settings-absent') . '/settings-absent';
        self::assertDirectoryDoesNotExist($missing);

        $response = $this->controller->saveTrashPage($this->request([
            'trash_dir' => $missing,
        ]));

        self::assertStringContainsString($missing, $response->getBody());
        self::assertStringContainsString('does not exist', $response->getBody());
        self::assertNotSame(
            $missing,
            $this->globalConfig()['trash_dir'] ?? null,
            'the refused value must not reach config.json',
        );
    }

    /** Empty stays valid: for every one of these keys it means "default" or "off". */
    public function testAnEmptyDirectorySettingIsStillAccepted(): void
    {
        $response = $this->controller->saveTrashPage($this->request([
            'trash_dir' => '',
        ]));

        self::assertStringNotContainsString('does not exist', $response->getBody());
        self::assertSame('', $this->globalConfig()['trash_dir'] ?? null);
    }

    public function testDeveloperSaveRejectsUnknownAndAppWrittenKeys(): void
    {
        foreach (['unknown.setting', 'config_sync.claimed_until'] as $key) {
            $response = $this->controller->save($this->request(['key' => $key, 'value' => '1']));
            self::assertSame(400, $response->getStatusCode());
            self::assertStringContainsString('Unknown setting key', $response->getBody());
        }

        self::assertSame([], $this->upsertedKeys);
    }

    public function testAFileBackedKeyIsWrittenToConfigJsonAndNeverToAppSettings(): void
    {
        // A real directory: since 2026-08-29 the save refuses a directory setting whose
        // folder does not exist, because a configured-but-missing one stops every task at
        // boot. This test is about which STORE the key lands in, so it uses a path that
        // gets past that check rather than exercising it.
        $trashDir = $this->createTemporaryDirectory('settings-trash');

        $this->controller->saveTrashPage($this->request([
            'trash_dir' => $trashDir,
        ]));
        $this->controller->saveTaskConfigPage($this->request([
            'task_log_level' => 'debug',
        ]));
        $this->controller->saveLogsPage($this->request([
            'minimum_log_level' => 'warning',
        ]));
        $this->controller->saveGeneralPage($this->request([
            'general.theme'     => 'dark',
        ]));

        $globalConfig = $this->globalConfig();
        self::assertSame($trashDir, $globalConfig['trash_dir']);
        self::assertSame('warning', $globalConfig['minimum_log_level']);
        self::assertSame('debug', $globalConfig['task_log_level']);

        // The db keys on the same page still reach app_settings...
        self::assertContains('general.theme', $this->upsertedKeys);
        // ...but no file-backed key ever does.
        self::assertSame([], array_intersect(SettingsRegistry::fileBackedKeys(), $this->upsertedKeys));
    }

    /** A number no bound allows is refused, and the stored one stays. */
    public function testAWebServerSizeOutOfBoundsIsNotSaved(): void
    {
        $this->controller->saveGeneralPage($this->request(['server.worker_count' => '3', 'server.php_threads' => '7']));
        foreach (['server.worker_count' => ['0', '33', '', '2.5', 'auto'], 'server.php_threads' => ['1', '65', 'x']] as $key => $refused) {
            foreach ($refused as $value) {
                $this->controller->saveGeneralPage($this->request([$key => $value]));
            }
        }

        self::assertEquals([3, 7], [$this->globalConfig()['server.worker_count'], $this->globalConfig()['server.php_threads']]);
    }

    /** A required provider decides what Needs Review counts, so its save refreshes the top bar count, and another key's does not. */
    public function testARequiredProviderSaveRefreshesTheMatchesCount(): void
    {
        $required = $this->controller->save($this->request([
            'key' => 'metadata.required_movie_providers', 'value' => 'both', 'value_type' => 'string', 'category' => 'metadata',
        ]));
        $other = $this->controller->save($this->request([
            'key' => 'ui.show_advanced_settings', 'value' => '1', 'value_type' => 'bool', 'category' => 'ui',
        ]));

        self::assertSame([200, 'provider-matches-changed'], [$required->getStatusCode(), $required->getHeaders()['HX-Trigger'] ?? null]);
        self::assertArrayNotHasKey('HX-Trigger', $other->getHeaders());
    }

    /** Every merged title follows Use Original Title, so its save queues the merge and says so, and another key's does not. */
    public function testUseOriginalTitleQueuesTheMerge(): void
    {
        $launcher = $this->createMock(RebuildTitleMetadataTaskLauncher::class);
        $launcher->expects(self::exactly(2))->method('launch')->willReturnOnConsecutiveCalls(Result::success(), Result::runtimeFailure('Busy.'));
        $this->mergeLauncher = $launcher;
        $controller = $this->controllerWithRenderer(self::createStub(ViewRenderer::class));
        $save = fn(string $key): string => $controller->save($this->request(['key' => $key, 'value' => '1', 'value_type' => 'bool', 'category' => 'metadata']))->getBody();

        self::assertStringContainsString('Setting saved. Rebuild Title Metadata is queued and applies it to every title.', $save('metadata.use_original_title'));
        self::assertStringContainsString('could not be queued', $save('metadata.use_original_title'));
        self::assertSame('<div class="table-meta">Setting saved.</div>', $save('ui.show_advanced_settings'));
    }

    /** A generic save ignores a caller's store metadata, and refuses a key config.json owns. */
    public function testGenericSaveFollowsTheRegistryDespiteMisleadingMetadata(): void
    {
        $before = file_get_contents($this->configPath);
        $fileResponse = $this->controller->save($this->request([
            'key' => 'skip_hidden', 'value' => 'off', 'value_type' => 'string', 'category' => 'ui',
        ]));
        $dbResponse = $this->controller->save($this->request([
            'key' => 'ui.show_advanced_settings', 'value' => '1', 'value_type' => 'bool', 'category' => 'library',
        ]));

        self::assertSame([400, 200, ['ui.show_advanced_settings'], $before], [
            $fileResponse->getStatusCode(), $dbResponse->getStatusCode(), $this->upsertedKeys,
            file_get_contents($this->configPath),
        ]);
    }

    /** Unknown keys and either store's invalid values cannot write either store. */
    #[DataProvider('refusedGenericValues')]
    public function testGenericSaveValidationLeavesBothStoresUntouched(string $key, string $value, int $status): void
    {
        $before = file_get_contents($this->configPath);
        $response = $this->controller->save($this->request(['key' => $key, 'value' => $value]));

        self::assertSame([$status, [], $before], [
            $response->getStatusCode(), $this->upsertedKeys, file_get_contents($this->configPath),
        ]);
    }

    /** @return array<string, array{string, string, int}> */
    public static function refusedGenericValues(): array
    {
        return [
            'unknown key' => ['unknown.setting', '1', 400],
            'file minimum' => ['mediainfo_workers', '0', 400],
            'file maximum' => ['mediainfo_workers', '33', 400],
            'preference minimum' => ['ui.bulk_rename_confirm_threshold', '0', 400],
            'preference maximum' => ['ui.bulk_rename_confirm_threshold', '10001', 400],
            'file boolean' => ['skip_hidden', 'perhaps', 400],
        ];
    }

    /**
     * The save routes and {@see SettingsPage} agree. Every key a page declares
     * really does survive a POST to that page's save handler.
     *
     * `SettingsPageTest` proves the enum matches the views; this proves the
     * save side is wired to the registry rather than to a private copy of the list. A key
     * that reaches neither fails in the worst possible way: the control renders, the form
     * posts it, the handler answers "Settings saved.", and the value is silently dropped
     * (that is how ui.mediainfo_friendly_labels shipped, 2026-08-06).
     *
     * Each key is checked against its OWN store. App_settings for db keys, config.json for
     * file-backed ones. Watching only the app_settings recorder would quietly skip whole
     * pages: both of the Libraries page's keys are file-backed, so that page would have
     * asserted nothing at all.
     *
     * @param callable(SettingsSaveController, Request): mixed $save
     */
    #[DataProvider('savePageProvider')]
    public function testEveryKeyDeclaredForAPageSurvivesThatPagesSaveHandler(SettingsPage $page, callable $save): void
    {
        $keys = $page->keys();
        self::assertNotEmpty($keys, sprintf('No keys declared for page "%s" — the enum entry drifted.', $page->value));

        $fileBacked = SettingsRegistry::fileBackedKeys();
        $dropped = [];
        foreach ($keys as $key) {
            // Read what THIS save appended rather than resetting the shared recorder, so the
            // keys already captured stay intact and each key is judged on its own save.
            $before = count($this->upsertedKeys);
            // Post the key's own registered default: always a legal value, so a key that
            // fails to persist here failed because it is not in the save list, never
            // because it tripped a min/max bound.
            $save($this->controller, $this->request([$key => SettingsRegistry::defaultFor($key)]));

            $persisted = in_array($key, $fileBacked, true)
                ? array_key_exists($key, $this->globalConfig())
                : in_array($key, array_slice($this->upsertedKeys, $before), true);
            if (!$persisted) {
                $dropped[] = $key;
            }
        }

        self::assertSame(
            [],
            $dropped,
            sprintf('Declared for the %s settings page but dropped by its save handler: %s', $page->value, implode(', ', $dropped)),
        );
    }

    /**
     * Each page with a bulk save route, paired with the handler that serves it. Written
     * out rather than derived: the point is to pin the route a page's keys actually reach,
     * and deriving the method name from the slug would just assume the wiring under test.
     *
     * @return array<string, array{SettingsPage, callable(SettingsSaveController, Request): mixed}>
     */
    public static function savePageProvider(): array
    {
        return [
            'general'       => [
                SettingsPage::General,
                static fn(SettingsSaveController $c, Request $r): mixed => $c->saveGeneralPage($r),
            ],
            'media-table' => [
                SettingsPage::MediaTable,
                static fn(SettingsSaveController $c, Request $r): mixed => $c->saveMediaTablePage($r),
            ],
            'tasks'         => [
                SettingsPage::Tasks,
                static fn(SettingsSaveController $c, Request $r): mixed => $c->saveTaskConfigPage($r),
            ],
            'database'      => [
                SettingsPage::Database,
                static fn(SettingsSaveController $c, Request $r): mixed => $c->saveDatabasePage($r),
            ],
            'scanning'      => [
                SettingsPage::Scanning,
                static fn(SettingsSaveController $c, Request $r): mixed => $c->saveScanningPage($r),
            ],
            'file-naming'   => [
                SettingsPage::FileNaming,
                static fn(SettingsSaveController $c, Request $r): mixed => $c->saveFileNamingPage($r),
            ],
            'tools'         => [
                SettingsPage::Tools,
                static fn(SettingsSaveController $c, Request $r): mixed => $c->saveToolsPage($r),
            ],
            'backups'       => [
                SettingsPage::Backups,
                static fn(SettingsSaveController $c, Request $r): mixed => $c->saveBackupsPage($r),
            ],
            'events'        => [
                SettingsPage::Events,
                static fn(SettingsSaveController $c, Request $r): mixed => $c->saveEventsPage($r),
            ],
            'logs'          => [
                SettingsPage::Logs,
                static fn(SettingsSaveController $c, Request $r): mixed => $c->saveLogsPage($r),
            ],
            'trash'         => [
                SettingsPage::Trash,
                static fn(SettingsSaveController $c, Request $r): mixed => $c->saveTrashPage($r),
            ],
        ];
    }

    /**
     * A settings save says how many values moved, not that a form was submitted.
     *
     * Every settings form posts every field on its page, so "settings were saved" is
     * true for a page someone only looked at. Which is the kind of row that made the
     * old events feed unreadable.
     */
    public function testASaveThatChangedAValueRecordsOneEventNamingThePage(): void
    {
        $this->controller->saveGeneralPage($this->request(['general.theme' => 'dark']));

        self::assertCount(1, $this->recordedEvents);
        self::assertSame('Settings updated: 1 value changed on the General page.', $this->recordedEvents[0]);
    }

    /** Re-posting what is already stored records nothing. */
    public function testASaveThatChangedNothingRecordsNothing(): void
    {
        $current = $this->globalConfig();
        $trashDir = $current['trash_dir'];
        self::assertIsString($trashDir, 'fixture precondition');
        $this->controller->saveTrashPage($this->request(['trash_dir' => $trashDir]));

        self::assertSame([], $this->recordedEvents);
    }

    /** An all-db page must leave config.json byte-identical. */
    public function testADbBackedSaveLeavesConfigJsonByteIdentical(): void
    {
        $before = (string) file_get_contents($this->configPath);

        $this->controller->saveMediaTablePage($this->request(['ui.default_view_mode' => 'table']));

        self::assertContains('ui.default_view_mode', $this->upsertedKeys);
        self::assertSame(
            $before,
            (string) file_get_contents($this->configPath),
            'config.json must not be rewritten by a db-key save',
        );
    }

    /**
     * A request that omits a key must leave that key alone.
     *
     * The save loop used to read every key on the page as `getInputParam($key, '')` and
     * persist the result, so anything the request did not carry was overwritten with an
     * empty string. The page's own form posts all its fields, which is why this stayed
     * invisible. But a one-key POST to /settings/general/save really did blank
     * trash_dir, temp_dir and transcode_dir in config.json.
     */
    public function testOmittedKeysAreLeftAloneRatherThanBlanked(): void
    {
        $before = $this->globalConfig();
        self::assertSame('/old/trash', $before['trash_dir'], 'fixture precondition');

        // Only the theme. Every other key on the General page is absent.
        $this->controller->saveGeneralPage($this->request(['general.theme' => 'dark']));

        $after = $this->globalConfig();
        self::assertSame('/old/trash', $after['trash_dir'], 'an omitted file-backed key must not be blanked');
        self::assertSame(
            $before['minimum_log_level'],
            $after['minimum_log_level'],
            'an omitted key must keep its value, not become an empty string',
        );
        self::assertContains('general.theme', $this->upsertedKeys, 'the submitted key still saves');
    }

    /**
     * The other half of the contract: a key that IS present but empty is a user
     * clearing the field, and must still be written. Distinguishing the two is the
     * whole reason the filter tests presence rather than emptiness.
     */
    public function testAnExplicitlyEmptyValueStillClearsTheSetting(): void
    {
        $this->controller->saveTrashPage($this->request([
            'trash_dir' => '',
        ]));

        self::assertSame('', $this->globalConfig()['trash_dir'], 'an explicitly empty field must still clear');
    }

    public function testPathTranslationSavesClientDrivePrefixesInWindowsStyleUppercase(): void
    {
        $response = $this->controller->savePathTranslation($this->request([
            'client_prefix' => ['z:', 'X:'],
            'server_path'   => ['/srv/media/', '/srv/downloads'],
        ]));

        self::assertStringContainsString('Saved 2 path mappings.', $response->getBody());
        $document = json_decode((string) file_get_contents($this->configPath), true);
        self::assertIsArray($document);
        self::assertIsArray($document['path_mappings']);
        self::assertSame('windows', $document['path_mappings']['client_filesystem']);
        self::assertSame([
            'Z:' => '/srv/media',
            'X:' => '/srv/downloads',
        ], $document['path_mappings']['client_mounts']);
    }

    public function testPathTranslationSavesPosixClientRootsAndFilesystem(): void
    {
        $response = $this->controller->savePathTranslation($this->request([
            'client_filesystem' => 'posix',
            'client_prefix'     => ['/mnt/media'],
            'server_path'       => ['D:\\Media\\'],
        ]));

        self::assertStringContainsString('Saved 1 path mapping.', $response->getBody());
        $document = json_decode((string) file_get_contents($this->configPath), true);
        self::assertIsArray($document);
        self::assertIsArray($document['path_mappings']);
        self::assertSame('posix', $document['path_mappings']['client_filesystem']);
        self::assertSame(['/mnt/media' => 'D:/Media'], $document['path_mappings']['client_mounts']);
    }

    /**
     * normalizeRoot() only canonicalizes the drive letter, so "Z:/Media" and
     * "z:/MEDIA" arrive as two distinct array keys. But on a Windows client they
     * are the same root, and saving both would leave mapClientToServer() resolving
     * the ambiguity by config order. The duplicate check must use the client
     * filesystem's case semantics, not raw key equality.
     */
    public function testPathTranslationRejectsCaseVariantDuplicateWindowsRoots(): void
    {
        $response = $this->controller->savePathTranslation($this->request([
            'client_prefix' => ['Z:/Media', 'z:/MEDIA'],
            'server_path'   => ['/srv/media', '/srv/other'],
        ]));

        self::assertStringContainsString('Duplicate client root', $response->getBody());
    }

    public function testPathTranslationKeepsCaseSensitivePosixRootsDistinct(): void
    {
        $response = $this->controller->savePathTranslation($this->request([
            'client_filesystem' => 'posix',
            'client_prefix'     => ['/mnt/media', '/mnt/MEDIA'],
            'server_path'       => ['/srv/media', '/srv/other'],
        ]));

        self::assertStringContainsString('Saved 2 path mappings.', $response->getBody());
    }

    /**
     * The library page cache is the app's largest per-process allocation, and it is
     * applied while OPENING the library database. Strictly before app_settings can be
     * hydrated from that database. A db-backed value would therefore resolve to its
     * default on every boot while the settings page cheerfully showed the saved one.
     */
    public function testTheLibraryCacheSizeIsWrittenToConfigJsonAsARealInt(): void
    {
        $this->controller->saveDatabasePage($this->request(['library_cache_size_mb' => '192']));

        self::assertSame(192, $this->globalConfig()['library_cache_size_mb'], 'must persist as a JSON int, not a string');
        self::assertNotContains('library_cache_size_mb', $this->upsertedKeys, 'a file-backed key must never reach app_settings');
    }

    /**
     * The load list and the save list are two separate arrays in the controller, so a
     * field can be saveable but never shown. It renders blank, and the next submit
     * writes that blank back. Pinning the render side keeps the two in step.
     */
    public function testTheDatabasePageLoadsTheCacheSizeItIsAbleToSave(): void
    {
        $renderedWith = [];
        $renderer = self::createStub(ViewRenderer::class);
        $renderer->method('render')
            ->willReturnCallback(static function (string $template, array $data = []) use (&$renderedWith): string {
                if ($template === 'pages/settings/database.php') {
                    $renderedWith = $data;
                }
                return '';
            });

        ($this->buildPages)($renderer)->databaseSettings($this->request([]));

        self::assertArrayHasKey('values', $renderedWith);
        self::assertIsArray($renderedWith['values']);
        self::assertArrayHasKey(
            'library_cache_size_mb',
            $renderedWith['values'],
            'the page must be handed the value for every field it renders',
        );
        self::assertSame(
            SettingsRegistry::defaultFor('library_cache_size_mb'),
            $renderedWith['values']['library_cache_size_mb'],
            'absent from config.json, the field falls back to the declared default',
        );
    }

    /**
     * skip_hidden is the key whose UI toggle used to write to a location nothing read
     * (global_config.skip_hidden, while the app read the defaults section). It is
     * file-backed now, and Config::isSkipHidden() reads it. So the toggle finally works.
     */
    public function testSavingSkipHiddenLandsInConfigJsonAsARealBool(): void
    {
        $this->controller->saveScanningPage($this->request([
            'skip_hidden'                   => '1',
        ]));

        $globalConfig = $this->globalConfig();
        self::assertTrue($globalConfig['skip_hidden'], 'bool setting is normalized to a real JSON bool');
        self::assertSame([], $this->upsertedKeys, 'skip_hidden is file-backed');
    }

    /**
     * An unknown `@group` is refused while the user is still looking at the field.
     *
     * The two directions fail differently, and the only-list's failure is the silent one:
     * an unknown group there resolves to an EMPTY only-list, which the policy reads as
     * "every extension". The rule would look configured and narrow nothing, with no error
     * anywhere. (The scan-side factory keeps its warn-and-carry-on backstop for values that
     * arrive by another route. It fails OPEN on purpose.)
     *
     * Mutation check performed 2026-08-27: dropping the
     * `firstUnknownExtensionGroupProblem()` call from `saveScanningPage()` fails this test
     * on both assertions.
     */
    public function testAnUnknownExtensionGroupIsRefusedBeforeTheOnlyListIsSaved(): void
    {
        $response = $this->controller->saveScanningPage($this->request([
            'library.index.only_extensions' => '@vidoe, @audio',
        ]));

        self::assertStringContainsString('Indexing Scope', $response->getBody());
        self::assertStringContainsString('Only These Extensions', $response->getBody());
        self::assertStringContainsString('@vidoe', $response->getBody());
        self::assertNotContains(
            'library.index.only_extensions',
            $this->upsertedKeys,
            'a refused save must persist nothing',
        );
    }

    /** The same refusal on an exclude field, worded for the field the user typed into. */
    public function testAnUnknownExtensionGroupIsRefusedInAnExcludeFieldToo(): void
    {
        $response = $this->controller->saveScanningPage($this->request([
            'library.exclude.no_enrich_extensions' => 'jpg, @imagess',
        ]));

        self::assertStringContainsString('MediaInfo and Matching', $response->getBody());
        self::assertStringContainsString('Exclude Extensions', $response->getBody());
        self::assertNotContains('library.exclude.no_enrich_extensions', $this->upsertedKeys);
    }

    public function testAKnownGroupAndPlainExtensionsSaveNormally(): void
    {
        $response = $this->controller->saveScanningPage($this->request([
            'library.index.only_extensions'  => '@video, .srt',
            'library.enrich.only_extensions' => '@video',
        ]));

        self::assertStringContainsString('Settings saved.', $response->getBody());
        self::assertContains('library.index.only_extensions', $this->upsertedKeys);
        self::assertContains('library.enrich.only_extensions', $this->upsertedKeys);
    }

    /**
     * A changed enrichment rule moves which files count as missing mediainfo, so the save
     * marks the stored statistics stale. It starts nothing itself: the library panel
     * recalculates on its next visit.
     */
    public function testChangingAnEnrichmentRuleMarksTheStatisticsStaleAndStartsNothing(): void
    {
        $launcher = $this->createMock(RebuildTitleMetadataTaskLauncher::class);
        $launcher->expects(self::never())->method(self::anything());
        $this->mergeLauncher = $launcher;
        $controller = $this->controllerWithRenderer(self::createStub(ViewRenderer::class));

        foreach ([
            'library.enrich.only_extensions'       => '@video, srt',
            'library.exclude.no_enrich_extensions' => 'nfo',
            'library.exclude.no_enrich_patterns'   => '*/extras/*',
        ] as $key => $value) {
            $this->staleMarks = 0;
            $response = $controller->saveScanningPage($this->request([$key => $value]));

            self::assertStringContainsString('Settings saved.', $response->getBody(), $key);
            self::assertSame(1, $this->staleMarks, $key . ' marks the statistics stale once');
        }
    }

    /** A Scanning save that leaves the enrichment rules as stored keeps the statistics fresh. */
    public function testAScanningSaveWithTheEnrichmentRulesUnchangedKeepsTheStatistics(): void
    {
        $response = $this->controller->saveScanningPage($this->request([
            'library.index.only_extensions'  => 'mkv, flac',
            'library.enrich.only_extensions' => SettingsRegistry::defaultFor('library.enrich.only_extensions'),
        ]));

        self::assertStringContainsString('Settings saved.', $response->getBody());
        self::assertSame(0, $this->staleMarks);
    }

    /** A refused save stores nothing, so it marks nothing. */
    public function testARefusedEnrichmentRuleMarksNothing(): void
    {
        $this->controller->saveScanningPage($this->request([
            'library.enrich.only_extensions' => '@no-such-group',
        ]));

        self::assertSame(0, $this->staleMarks);
    }

    /**
     * A field with no `@` in it never needs the group table. And must not read it. Same
     * configured-nothing-pays-nothing shape the policy factory keeps on the scan side.
     */
    public function testAFieldWithoutAGroupReferenceNeverReadsTheGroups(): void
    {
        $groups = $this->createMock(ExtensionGroupService::class);
        $groups->expects(self::never())->method('getMergedGroups');
        $this->extensionGroups = $groups;

        $controller = $this->controllerWithRenderer(self::createStub(ViewRenderer::class));
        $response = $controller->saveScanningPage($this->request([
            'library.index.only_extensions' => 'mkv, flac',
        ]));

        self::assertStringContainsString('Settings saved.', $response->getBody());
    }

    /**
     * …and the same handlers report a real save with the success banner and no error
     * markers, so the two are held apart from both sides.
     *
     * @param callable(SettingsSaveController, Request): mixed $save
     */
    #[DataProvider('savePageProvider')]
    public function testEverySavePageReportsARealSaveWithASuccessBanner(SettingsPage $page, callable $save): void
    {
        $response = $save($this->controller, $this->request([]));
        self::assertInstanceOf(Response::class, $response, $page->value);

        self::assertStringContainsString('inline-status--success', $response->getBody(), $page->value . ' must show a SUCCESS banner');
        self::assertStringNotContainsString('inline-status--error', $response->getBody(), $page->value);
    }

    /** Both save routes validate the resulting retention pair before writing any setting. */
    public function testTaskResultRetentionCannotExceedTaskRecordRetention(): void
    {
        $runKey = 'tasks.prune.age_days';
        $recordKey = 'jobs.prune.age_days';
        $cases = [
            [[], [$runKey => '91'], false],
            [[], [$recordKey => '29'], false],
            [[], [$runKey => '90'], true],
            [[], [$recordKey => '30'], true],
            [[$recordKey => 20], [$runKey => '21'], false],
            [[$runKey => 120], [$recordKey => '119'], false],
            [[$recordKey => 20], [$runKey => '20'], true],
            [[$runKey => 120], [$recordKey => '120'], true],
            [[], [$runKey => '150', $recordKey => '150'], true],
            [[], [$runKey => '150', $recordKey => '120'], false],
            [[], [$runKey => '200', $recordKey => '240'], true],
            [[$runKey => 200, $recordKey => 240], [$runKey => '30', $recordKey => '90'], true],
            [[$runKey => 120, $recordKey => 30], ['tasks.default_delay_seconds' => '4'], true],
        ];

        foreach ($cases as [$stored, $posted, $accepted]) {
            // A one-day no-op period keeps that order out of these cases.
            $this->retentionDays = $stored + ['tasks.prune.noop_age_days' => 1];
            foreach (['page', 'single'] as $route) {
                if ($route === 'single' && count($posted) !== 1) {
                    continue;
                }
                $before = $this->upsertedKeys;
                $eventsBefore = $this->recordedEvents;
                $response = $route === 'page'
                    ? $this->controller->saveTaskConfigPage($this->request($posted))
                    : $this->controller->save($this->request(['key' => array_key_first($posted), 'value' => array_values($posted)[0]]));
                $body = $response->getBody();
                if ($accepted) {
                    self::assertSame(array_merge($before, array_keys($posted)), $this->upsertedKeys, $body);
                    self::assertStringNotContainsString('inline-status--error', $body);
                    continue;
                }

                self::assertSame($before, $this->upsertedKeys, $body);
                self::assertSame($eventsBefore, $this->recordedEvents);
                self::assertStringContainsString('Task Result Retention', $body);
                self::assertStringContainsString('Task Record Retention', $body);
                if ($route === 'page') {
                    self::assertSame(200, $response->getStatusCode());
                    self::assertStringContainsString('inline-status--error', $body);
                    self::assertStringNotContainsString('inline-status--success', $body);
                } else {
                    self::assertSame(400, $response->getStatusCode());
                    self::assertStringContainsString('validation_error', $body);
                }
            }
        }
    }

    /** Both save routes refuse a no-op period longer than the result period before writing any setting. */
    public function testNoopRetentionCannotExceedTaskResultRetention(): void
    {
        $noopKey = 'tasks.prune.noop_age_days';
        $runKey = 'tasks.prune.age_days';
        $cases = [
            [[], [$noopKey => '31'], false],
            [[], [$noopKey => '30'], true],
            [[], [$runKey => '29'], false],
            [[$runKey => 60], [$noopKey => '60'], true],
            [[$noopKey => 10], [$runKey => '9'], false],
            [[], [$noopKey => '7', $runKey => '7'], true],
            [[], [$noopKey => '8', $runKey => '7'], false],
        ];

        foreach ($cases as [$stored, $posted, $accepted]) {
            $this->retentionDays = $stored;
            foreach (['page', 'single'] as $route) {
                if ($route === 'single' && count($posted) !== 1) {
                    continue;
                }
                $before = $this->upsertedKeys;
                $response = $route === 'page'
                    ? $this->controller->saveTaskConfigPage($this->request($posted))
                    : $this->controller->save($this->request(['key' => array_key_first($posted), 'value' => array_values($posted)[0]]));
                $body = $response->getBody();
                if ($accepted) {
                    self::assertEqualsCanonicalizing(array_keys($posted), array_slice($this->upsertedKeys, count($before)), $body);
                    continue;
                }

                self::assertSame($before, $this->upsertedKeys, $body);
                self::assertStringContainsString('Skipped and Unchanged Task Results', $body);
                self::assertStringContainsString('Task Result Retention', $body);
                self::assertSame($route === 'page' ? 200 : 400, $response->getStatusCode());
            }
        }
    }

    /**
     * A save refused for a missing directory shows the error banner too. The CSRF case
     * above is one refusal, and this is the one an operator actually hits.
     */
    public function testASaveRefusedForAMissingDirectoryShowsTheErrorBanner(): void
    {
        $missing = $this->createTemporaryDirectory('settings-absent') . '/settings-absent';
        self::assertDirectoryDoesNotExist($missing);

        $body = $this->controller->saveTrashPage($this->request(['trash_dir' => $missing]))->getBody();

        self::assertStringContainsString('inline-status--error', $body);
        self::assertStringNotContainsString('inline-status--success', $body);
    }

    /** A refused log level is an error banner, not a saved one. */
    public function testAnInvalidLogLevelShowsTheErrorBanner(): void
    {
        $body = $this->controller->saveLogsPage($this->request(['minimum_log_level' => 'chatty']))->getBody();

        self::assertStringContainsString('Invalid log level: chatty', $body);
        self::assertStringContainsString('inline-status--error', $body);
        self::assertStringNotContainsString('inline-status--success', $body);
    }

    /**
     * The banner's message is escaped. It carries a value the user typed. A directory
     * path, a log level. Straight into markup that is swapped into the page, so an
     * unescaped one is stored XSS on the settings screen.
     */
    public function testTheBannerEscapesTheValueItEchoesBack(): void
    {
        $body = $this->controller->saveLogsPage($this->request([
            'minimum_log_level' => '"><script>alert(1)</script>',
        ]))->getBody();

        self::assertStringNotContainsString('<script>', $body);
        self::assertStringContainsString('&lt;script&gt;', $body);
    }

    /**
     * A changed value reaches config.json through the page that owns the key, and that page's form
     * posts to the route under test. `/settings/save` refuses these keys, so this is the only way in.
     *
     * @param callable(SettingsSaveController, Request): mixed $save
     */
    #[DataProvider('fileKeyProvider')]
    public function testAPageSavesItsFileKeyToConfigJson(string $view, string $route, callable $save, string $key, string $posted): void
    {
        $folder = PathNormalizer::toUnix($this->createTemporaryDirectory('settings-page-folder'));
        $posted = str_replace('{folder}', $folder, $posted);
        self::assertNotSame((string) SettingsRegistry::defaultFor($key), $posted, 'A default proves nothing moved.');

        // The custom placement needs a folder, and the page refuses it without one.
        $body = $key === 'temp_placement' ? [$key => $posted, 'temp_dir' => $folder] : [$key => $posted];
        $save($this->controller, $this->request($body));

        $stored = $this->globalConfig()[$key] ?? null;
        self::assertSame($posted, is_bool($stored) ? ($stored ? '1' : '0') : (is_scalar($stored) ? (string) $stored : null));

        $root = dirname(__DIR__, 4);
        self::assertStringContainsString('hx-post="' . $route . '"', (string) file_get_contents($root . '/src/Web/Views/pages/settings/' . $view . '.php'));
        self::assertStringContainsString("'" . $route . "'", (string) file_get_contents($root . '/src/Web/Routing/SettingsRoutes.php'));
    }

    /** @return iterable<string, array{string, string, callable(SettingsSaveController, Request): mixed, string, string}> */
    public static function fileKeyProvider(): iterable
    {
        $general = static fn(SettingsSaveController $c, Request $r): mixed => $c->saveGeneralPage($r);
        $tools = static fn(SettingsSaveController $c, Request $r): mixed => $c->saveToolsPage($r);
        $tasks = static fn(SettingsSaveController $c, Request $r): mixed => $c->saveTaskConfigPage($r);

        yield 'plex_provider.host' => [
            'metadata',
            '/settings/metadata/save',
            static fn(SettingsSaveController $c, Request $r): mixed => $c->saveMetadataPage($r),
            'plex_provider.host',
            'http://192.0.2.20:7676',
        ];
        yield 'library_read_only' => ['general', '/settings/general/save', $general, 'library_read_only', '0'];
        yield 'tasks_outside_libraries' => ['general', '/settings/general/save', $general, 'tasks_outside_libraries', '1'];
        yield 'server.app_address' => ['general', '/settings/general/save', $general, 'server.app_address', 'https://media.example:7676'];
        yield 'server.worker_count' => ['general', '/settings/general/save', $general, 'server.worker_count', '3'];
        yield 'server.php_threads' => ['general', '/settings/general/save', $general, 'server.php_threads', '7'];
        yield 'transcode_dir' => [
            'media-table',
            '/settings/media-table/save',
            static fn(SettingsSaveController $c, Request $r): mixed => $c->saveMediaTablePage($r),
            'transcode_dir',
            '{folder}',
        ];
        yield 'skip_hidden' => [
            'scanning',
            '/settings/scanning/save',
            static fn(SettingsSaveController $c, Request $r): mixed => $c->saveScanningPage($r),
            'skip_hidden',
            '0',
        ];
        yield 'task_log_level' => ['tasks', '/settings/task-config/save', $tasks, 'task_log_level', 'debug'];
        yield 'mediainfo_workers' => [
            'scanning',
            '/settings/scanning/save',
            static fn(SettingsSaveController $c, Request $r): mixed => $c->saveScanningPage($r),
            'mediainfo_workers',
            '7',
        ];
        yield 'tasks.max_parallel_workers' => ['tasks', '/settings/task-config/save', $tasks, 'tasks.max_parallel_workers', '3'];
        yield 'temp_placement' => ['tasks', '/settings/task-config/save', $tasks, 'temp_placement', 'custom'];
        yield 'temp_dir' => ['tasks', '/settings/task-config/save', $tasks, 'temp_dir', '{folder}'];
        foreach (ExternalTool::cases() as $tool) {
            yield $tool->settingKey() => ['tools', '/settings/tools/save', $tools, $tool->settingKey(), '{folder}/' . $tool->value];
        }
        yield 'library_cache_size_mb' => [
            'database',
            '/settings/database/save',
            static fn(SettingsSaveController $c, Request $r): mixed => $c->saveDatabasePage($r),
            'library_cache_size_mb',
            '256',
        ];
        yield 'scan.parallel_enrichment_processes' => [
            'scanning',
            '/settings/scanning/save',
            static fn(SettingsSaveController $c, Request $r): mixed => $c->saveScanningPage($r),
            'scan.parallel_enrichment_processes',
            '3',
        ];
        yield 'db_backup_dir' => [
            'backups',
            '/settings/backups/save',
            static fn(SettingsSaveController $c, Request $r): mixed => $c->saveBackupsPage($r),
            'db_backup_dir',
            '{folder}',
        ];
        yield 'library_list_dir' => [
            'backups',
            '/settings/backups/save',
            static fn(SettingsSaveController $c, Request $r): mixed => $c->saveBackupsPage($r),
            'library_list_dir',
            '{folder}',
        ];
        yield 'trash_dir' => [
            'trash',
            '/settings/trash/save',
            static fn(SettingsSaveController $c, Request $r): mixed => $c->saveTrashPage($r),
            'trash_dir',
            '{folder}',
        ];
        yield 'minimum_log_level' => [
            'logs',
            '/settings/logs/save',
            static fn(SettingsSaveController $c, Request $r): mixed => $c->saveLogsPage($r),
            'minimum_log_level',
            'debug',
        ];
    }

    /**
     * Every file key is saved by a page above, by the Security page, or by nothing on the web. A new
     * file key has to be placed here, so a page cannot lose its save by nobody noticing.
     */
    /** The history reader, answering that nothing has been indexed yet. */
    private function libraryHistory(): \App\Library\History\LibraryHistoryRepository
    {
        $history = self::createStub(\App\Library\History\LibraryHistoryRepository::class);
        $history->method('firstIndexedAt')->willReturn(\App\Core\Models\Result::success('Nothing indexed.'));

        return $history;
    }

    public function testEveryFileKeyIsWrittenByAPageOrHasNoWebWriter(): void
    {
        $byPage = array_map(static fn(array $row): string => $row[3], iterator_to_array(self::fileKeyProvider(), false));
        // SecurityControllerTest reads these back from config.json.
        $security = [
            'security_authentication_method',
            'security_authentication_required',
            'security_trusted_proxies',
            'security_network_access',
            'security_allowed_networks',
            'security_api_allowed_origins',
            'security_allowed_host_names',
            'security_certificate_validation',
            'server.listen',
        ];
        // PlexProviderSettingsControllerTest reads this one back.
        $connections = ['plex_provider.enabled'];

        $accounted = [...$byPage, ...$security, ...$connections, ...self::KEYS_WITH_NO_WEB_WRITER];
        sort($accounted);
        $fileBacked = SettingsRegistry::fileBackedKeys();
        sort($fileBacked);

        self::assertSame($fileBacked, $accounted);
    }

    /**
     * A key only the file may set stays out of reach of every page, however the request is built.
     * `script_tasks_enabled` and `tools.trusted_folders` are what these saves exist to protect.
     *
     * @param callable(SettingsSaveController, Request): mixed $save
     */
    #[DataProvider('savePageProvider')]
    public function testNoPageWritesAKeyWithNoWebWriter(SettingsPage $page, callable $save): void
    {
        $before = $this->globalConfig();

        $save($this->controller, $this->request(array_fill_keys(self::KEYS_WITH_NO_WEB_WRITER, '1')));

        $landed = array_intersect(self::KEYS_WITH_NO_WEB_WRITER, array_keys($this->globalConfig()));
        self::assertSame([], array_values(array_diff($landed, array_keys($before))), 'Written by the ' . $page->value . ' page.');
    }

    /** The shared route refuses file keys, so a screen that posted one there would silently stop saving. */
    public function testNoCallerOfTheSharedSaveRouteNamesAFileKey(): void
    {
        $root = dirname(__DIR__, 4);
        $callers = 0;
        foreach (['web/assets/js/app', 'src/Web/Views'] as $tree) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $tree, \FilesystemIterator::SKIP_DOTS));
            /** @var \SplFileInfo $file */
            foreach ($files as $file) {
                $text = (string) file_get_contents($file->getPathname());
                if (preg_match('#["\']/settings/save["\']#', $text) !== 1) {
                    continue;
                }

                $callers++;
                foreach (SettingsRegistry::fileBackedKeys() as $key) {
                    self::assertDoesNotMatchRegularExpression('#["\']' . preg_quote($key, '#') . '["\']#', $text, $file->getPathname() . ' posts a config.json key to /settings/save.');
                }
            }
        }

        self::assertGreaterThan(0, $callers, 'The search found no caller, so it proved nothing.');
    }

    /** @var list<string> Set in config.json by hand, by the installer, or by provisioning. No web route writes these. */
    private const array KEYS_WITH_NO_WEB_WRITER = [
        'main_log_filename',
        'security_claim_code',
        'tdarr_cache_ttl',
        'server.worker_mode',
        'server.memory_limit_mb',
        'server.max_execution_time',
        'server.port',
        'server.worker_watch',
        'tools.trusted_folders',
        'development_mode',
        'skip_update_backup',
        'development.tmdb_base_url',
        'script_tasks_enabled',
        'updates.feed_url',
    ];
}
