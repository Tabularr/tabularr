<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Auth\RecoveryAccount;
use App\Auth\RecoveryAccountInstaller;
use App\Auth\UserRepository;
use App\Config\AppSettingsRepository;
use App\Config\Automatic\AutomaticSettings;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\ClientFilesystem;
use App\Config\Model\MountMap;
use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Diagnostics\AppMemoryProbe;
use App\Core\Diagnostics\AppProcessTableCache;
use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Diagnostics\HostResources;
use App\Core\Diagnostics\ProcessMemoryReader;
use App\Core\Diagnostics\WindowsProcessTable;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Files\WritePolicy;
use App\Core\Health\SystemHealthService;
use App\Core\Http\HttpClient;
use App\Core\Lifecycle\InstallShape;
use App\Core\Lifecycle\LaunchId;
use App\Core\Lifecycle\LaunchLatch;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LogThreshold;
use App\Core\Models\Result;
use App\Core\Net\ThisMachineNames;
use App\Core\Platform\HostPlatform;
use App\Core\Process\DesktopOpener;
use App\Core\Process\XdgMimeTypeLookup;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\ResultHandler;
use App\ImageCache\IconCacheStore;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Files\TrashLedgerCopies;
use App\Library\Paths\TitlePathResolver;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\MediaTable\Presets\UiPresetRepository;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Execution\TaskCatalogTable;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskPresetBuiltInSync;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Naming\GeneratedNameSync;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\System\FetchOtherOrdersOwed;
use App\Tasks\System\FindTrashFoldersLauncher;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackageManager;
use App\Updates\UpdateFeed;
use App\Updates\UpdateFeedVerifier;
use App\Updates\UpdateInstaller;
use App\Updates\UpdateManifestParser;
use App\Updates\UpdateService;
use App\Updates\UpdateSettings;
use App\Updates\UpdateSigningKeys;
use App\Updates\UpdateStateRepository;
use App\Web\Help\HelpPages;
use App\Web\Help\HelpTopics;
use App\Web\Http\Request;
use App\Web\Presenters\HelpTipCallout;
use App\Web\Presenters\MediaRowPresenterFactory;
use App\Web\Presenters\PathDisplay;
use App\Web\Presenters\TaskKeyRoles;
use App\Web\Repositories\PresetTemplateRepository;
use App\Web\Repositories\StarterRuleRepository;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\CsrfService;
use App\Web\Security\LoopbackRelay;
use App\Web\Security\SessionAuthenticator;
use App\Web\Services\IconAvailability;
use App\Web\Services\KeyboardShortcuts\KeyboardShortcutBindings;
use App\Web\Services\StarterPresetSeeder;
use App\Web\Services\StarterRuleCopyFollow;
use App\Web\Services\TemplateCopyFollow;
use App\Web\Services\ThemeDiscovery;
use App\Web\Services\TopbarCounts;
use App\Web\Services\TrackEditor\TrackPresetTemplates;
use App\Web\Services\TrackEditor\TrackTemplateCopyFollow;
use App\Web\Services\WebRuntimeBootstrapper;
use App\Web\Templating\ViewRenderer;
use App\Web\ValueCatalogs\LanguageCatalog;
use Closure;
use Override;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\InMemoryNoticeRepository;
use Tests\Support\Process\RecordingDesktopSpawner;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins request state refreshed by a bootstrapper that serves multiple requests. */
final class WebRuntimeBootstrapperTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private Config $config;
    private Logger $logger;
    private ConsoleSink $console;
    private WebRuntimeBootstrapper $bootstrapper;

    /** The runtime folder the recovery account and the known-browser key live in. */
    private string $runtimeDir;

    /** A browser on this computer, asking for the served port by name. */
    private Request $request;

    private TopbarCounts $topbarCounts;
    private int $catalogSyncs = 0;

    private int $builtInSyncs = 0;
    private TaskJobLifecycleRepository&MockObject $jobs;
    private CsrfService&MockObject $csrf;
    private bool $developmentMode = false;
    private string $persistedThreshold = 'warning';
    private string $captureThreshold = 'debug';
    private bool $authenticated = true;
    private bool $readOnly = true;
    private MountMap $mountMap;

    /** @var array<string, bool> */
    private array $booleans = [];

    /** @var array<string, int> */
    private array $integers = ['ui.player_default_volume' => 37];

    /** @var list<mixed> */
    private array $bootCalls = [];

    /** @var list<array{EventType, string}> */
    private array $events = [];

    /** @var Result<array<mixed>>|null */
    private ?Result $versionRead = null;

    /** @var Result<bool>|null */
    private ?Result $versionClaim = null;

    /** @var array<string, string|false> */
    private array $originalMercure = [];

    /** @var array<string, string> */
    private array $strings = [
        'general.theme' => 'light',
        'general.date_format' => 'iso',
        'general.timezone' => 'UTC',
        'ui.player_video_transcode' => 'never',
        'ui.player_transcode_resolution' => '720p',
        'ui.player_bitmap_subtitle_mode' => 'ocr',
        'ui.top_search_types' => 'video,audio',
    ];

    /** @var array<string, mixed> */
    private array $globals = [];

    /** @var array<string, object> */
    private array $serviceGlobals = [];

    /** @var array<string, string> */
    private array $originalIni = [];

    /** @var array<mixed> */
    private array $originalServer = [];

    /** @var array<string, string|false> */
    private array $originalSession = [];
    private string|false $originalInstallShape;
    private int $originalErrorReporting;

    /** Builds lightweight services and isolates request environment and PHP error settings. */
    protected function setUp(): void
    {
        foreach ([...XdgMimeTypeLookup::SESSION_VARIABLES, 'XDG_CURRENT_DESKTOP', 'DESKTOP_SESSION'] as $variable) {
            $this->originalSession[$variable] = getenv($variable);
            putenv($variable);
        }
        putenv('DISPLAY=:0');
        $this->originalServer = $_SERVER;
        $_SERVER = ['REMOTE_ADDR' => '127.0.0.1'];
        $this->originalInstallShape = getenv(InstallShape::ENV);
        putenv(InstallShape::ENV . '=desktop');
        $this->originalErrorReporting = error_reporting();
        $this->originalMercure['MERCURE_HUB_URL'] = getenv()['MERCURE_HUB_URL'] ?? false;
        foreach (['log_errors', 'display_errors', 'display_startup_errors', 'html_errors'] as $key) {
            $value = ini_get($key);
            self::assertIsString($value);
            $this->originalIni[$key] = $value;
        }

        $this->config = self::createStub(Config::class);
        $this->config->method('settingString')->willReturnCallback(
            fn(string $key): string => $this->strings[$key] ?? SettingsRegistry::defaultFor($key),
        );
        $this->config->method('settingBool')->willReturnCallback(fn(string $key): bool => $this->booleans[$key] ?? true);
        $this->config->method('settingInt')->willReturnCallback(
            fn(string $key): int => $this->integers[$key] ?? SettingsRegistry::defaultInt($key),
        );
        $this->config->method('fileSettingBool')->willReturnCallback(
            fn(string $key): bool => $key === 'development_mode' && $this->developmentMode,
        );
        $this->config->method('fileSettingInt')->willReturnCallback(static fn(string $key): int => $key === 'server.port' ? 7676 : 0);
        $this->config->method('getMinimumLogLevel')->willReturnCallback(fn(): string => $this->persistedThreshold);
        $this->config->method('getTaskLogLevel')->willReturnCallback(fn(): string => $this->captureThreshold);
        $this->config->method('getSecurityAuthenticationMethod')->willReturn('forms');
        $this->config->method('getSecurityAuthenticationRequired')->willReturn('enabled');
        $this->config->method('getSecurityTrustedProxies')->willReturn('');
        $this->mountMap = new MountMap(['M:' => '/srv/media'], ClientFilesystem::Windows);
        $this->config->method('getMountMap')->willReturnCallback(fn(): MountMap => $this->mountMap);

        $this->console = new ConsoleSink(self::createStub(RunOptions::class), true);
        $this->logger = new Logger(
            LogThreshold::Info,
            LogThreshold::Info,
            new LogClock($this->config),
            'web-runtime-test',
            1,
            $this->console,
        );
        $resultHandler = new ResultHandler($this->logger);
        $views = new class (function (string $key, mixed $value): void {
            $this->globals[$key] = $value;
        }) extends ViewRenderer {
            /** @param Closure(string, mixed): void $record Records each published global. */
            public function __construct(private readonly Closure $record) {}

            #[Override]
            public function setGlobal(string $key, mixed $value): void
            {
                ($this->record)($key, $value);
            }
        };

        $this->csrf = $this->createMock(CsrfService::class);
        $this->jobs = $this->createMock(TaskJobLifecycleRepository::class);
        $pathDisplay = new PathDisplay($this->config, new MountMapResolver($this->config, $this->logger));
        $byteFormatter = new ByteFormatter();
        $memoryProbe = new AppMemoryProbe(
            new ProcessMemoryReader(),
            $this->config,
            self::createStub(MonotonicClock::class),
            new WindowsProcessTable(new CommandOutputReader()),
            new HostResources(),
            new AppProcessTableCache($this->createTemporaryDirectory('web-runtime') . '/process-table.json'),
            new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)),
            self::createStub(\App\Core\Diagnostics\TaskWorkerRuns::class),
        );
        $health = new SystemHealthService([], new InMemoryNoticeRepository(), $resultHandler);
        $presenterFactory = new MediaRowPresenterFactory(
            new LanguageUtils(),
            $byteFormatter,
            $pathDisplay,
            $this->config,
            new IconAvailability(new IconCacheStore($this->config, $this->logger)),
        );
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $storageProbe = self::createStub(UnreachableRootGuard::class);
        $writePolicy = self::createStub(WritePolicy::class);
        $writePolicy->method('isReadOnly')->willReturnCallback(fn(): bool => $this->readOnly);
        $sessionAuthenticator = self::createStub(SessionAuthenticator::class);
        $sessionAuthenticator->method('isAuthenticated')->willReturnCallback(fn(): bool => $this->authenticated);
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturnCallback(function (string $key): Result {
            $this->bootCalls[] = ['read', $key];
            return $this->versionRead ?? Result::successWithArray(['value' => AppVersion::full()]);
        });
        $settings->method('compareAndSetString')->willReturnCallback(function (string $key, string $expected, string $value): Result {
            $this->bootCalls[] = ['claim', $key, $expected, $value];
            return $this->versionClaim ?? Result::successWithBool(true);
        });
        $settings->method('upsertRaw')->willReturnCallback(function (string $key, string $value): Result {
            $this->bootCalls[] = ['write', $key, $value];
            return Result::successWithBool(true);
        });
        // An existing install has no starter presets marker.
        $starterMarker = self::createStub(AppSettingsRepository::class);
        $starterMarker->method('getByKey')->willReturn(Result::successWithArray([]));
        // No Edit Tracks preset is a copy of a track template, so the boot follows none.
        $taskPresets = self::createStub(TaskPresetRepository::class);
        $taskPresets->method('templateCopies')->willReturn(Result::successWithArray([]));
        $trackCopies = new TrackTemplateCopyFollow(
            $taskPresets,
            new TaskRegistry(),
            new PresetTemplateRepository($this->config, $this->logger),
            new TrackRecipeV2Parser(new TrackLanguageNormalizer(new LanguageUtils()), new TrackCustomRuleParser()),
            new LanguageCatalog(new LanguageUtils()),
            self::createStub(MediaWriteTransaction::class),
            $resultHandler,
            $this->logger,
        );
        $presets = self::createStub(UiPresetRepository::class);
        $presets->method('listTemplateCopies')->willReturn(Result::successWithArray([]));
        $presets->method('seedSystemPresetsIfMissing')->willReturnCallback(function (string $type): void {
            $this->bootCalls[] = ['preset', $type];
        });
        $events = self::createStub(EventRecorder::class);
        $events->method('record')->willReturnCallback(function (EventType $type, string $message): void {
            $this->events[] = [$type, $message];
        });
        $updateSettings = new UpdateSettings($this->config);
        $updates = new UpdateService(
            new UpdateFeed(
                self::createStub(HttpClient::class),
                new UpdateManifestParser(),
                new UpdateFeedVerifier(new UpdateSigningKeys([])),
                new UpdateStateRepository($settings, $resultHandler),
                $updateSettings,
                $this->logger,
                $resultHandler,
            ),
            new UpdateStateRepository($settings, $resultHandler),
            $updateSettings,
            self::createStub(UpdateInstaller::class),
            $this->logger,
            $resultHandler,
            new \App\Notifications\NotificationOutbox(self::createStub(\App\Notifications\NotificationTargetRepository::class)),
            new HostPackageManager(HostDistribution::Windows, 'Windows'),
        );

        $taskKeyRoles = new TaskKeyRoles(new TaskRegistry());
        $keyboardShortcutBindings = new KeyboardShortcutBindings($settings, $resultHandler);
        $this->serviceGlobals = [
            'titlePathResolver' => $titlePathResolver,
            'mediaRowPresenterFactory' => $presenterFactory,
            'byteFormatter' => $byteFormatter,
            'appMemoryProbe' => $memoryProbe,
            'systemHealth' => $health,
            'writePolicy' => $writePolicy,
            'pathDisplay' => $pathDisplay,
            'storageProbe' => $storageProbe,
            'taskKeyRoles' => $taskKeyRoles,
            'keyboardShortcutBindings' => $keyboardShortcutBindings,
        ];
        $catalog = self::createStub(TaskCatalogTable::class);
        $catalog->method('sync')->willReturnCallback(function (): Result {
            $this->catalogSyncs++;

            return Result::successWithInt(0);
        });
        $generatedNames = self::createStub(GeneratedNameSync::class);
        $generatedNames->method('sync')->willReturn(Result::successWithInt(0));
        $builtIns = self::createStub(TaskPresetBuiltInSync::class);
        $builtIns->method('sync')->willReturnCallback(function (): Result {
            $this->builtInSyncs++;

            return Result::successWithInt(0);
        });

        $this->topbarCounts = new TopbarCounts(self::createStub(StagedOutputRepository::class), self::createStub(TaskJobRepository::class), self::createStub(\App\Web\Services\MatchesOverview::class), self::createStub(\App\Web\Services\NewSubtitlesPage::class), new \App\Web\Services\FeatureSwitches(self::createStub(\App\Config\Config::class)), $resultHandler);
        $trashLedger = self::createStub(TrashLedgerCopies::class);
        $trashLedger->method('withoutVolume')->willReturn(Result::successWithArray([['kind' => 'file', 'row_id' => 1, 'trash_path' => '/t/.trash/a.mkv']]));
        $taskHandler = self::createStub(TaskHandler::class);
        $taskHandler->method('launch')->willReturnCallback(function (array $launch): Result {
            $this->bootCalls[] = ['launch', $launch['task_key'] ?? ''];

            return Result::successWithArray(['job_id' => 1]);
        });
        $this->runtimeDir = sys_get_temp_dir() . '/boot-runtime-' . bin2hex(random_bytes(4));
        $users = self::createStub(UserRepository::class);
        $users->method('countAll')->willReturn(Result::successWithInt(0));
        $users->method('upsertCredential')->willReturn(Result::successWithInt(1));
        $this->bootstrapper = new WebRuntimeBootstrapper(
            $resultHandler,
            $this->logger,
            $this->csrf,
            $presets,
            $views,
            $this->jobs,
            new ThemeDiscovery(),
            new MercureSettings('https://hub.test/.well-known/mercure', null, null, false),
            new DateFormatterFactory($this->config, new AutomaticSettings()),
            $titlePathResolver,
            $presenterFactory,
            $byteFormatter,
            $memoryProbe,
            new AuthPolicyFactory($this->config),
            $sessionAuthenticator,
            $pathDisplay,
            $health,
            $updates,
            $events,
            $settings,
            $storageProbe,
            $writePolicy,
            new InMemoryNoticeRepository(),
            $catalog,
            $taskKeyRoles,
            $builtIns,
            $generatedNames,
            $keyboardShortcutBindings,
            new HelpPages(sys_get_temp_dir() . '/no-help-pages-' . bin2hex(random_bytes(4))),
            $this->topbarCounts,
            new FindTrashFoldersLauncher($trashLedger, $taskHandler, new TaskRegistry(), $resultHandler),
            new FetchOtherOrdersOwed($settings),
            new RecoveryAccountInstaller(RecoveryAccount::in($this->runtimeDir), $users),
            new LoopbackRelay(new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => ['bootbox']), $this->config, false),
            new StarterPresetSeeder(
                $starterMarker,
                new PresetTemplateRepository($this->config, $this->logger),
                $presets,
                new TrackPresetTemplates(
                    new PresetTemplateRepository($this->config, $this->logger),
                    self::createStub(TaskPresetRepository::class),
                    new TaskRegistry(),
                    new TrackRecipeV2Parser(new TrackLanguageNormalizer(new LanguageUtils()), new TrackCustomRuleParser()),
                    new LanguageCatalog(new LanguageUtils()),
                    $trackCopies,
                    $resultHandler,
                ),
                new TemplateCopyFollow($presets, new PresetTemplateRepository($this->config, $this->logger), $resultHandler),
                $resultHandler,
            ),
            new TemplateCopyFollow($presets, new PresetTemplateRepository($this->config, $this->logger), $resultHandler),
            $trackCopies,
            new StarterRuleCopyFollow(
                new TitleTagRuleRepository(self::starterRuleDatabase(), $this->logger, new SqliteRunnerFactory(), $resultHandler),
                new StarterRuleRepository(new IncludedTagSets($this->config, $this->logger)),
                self::createStub(MediaWriteTransaction::class),
                $resultHandler,
                $this->logger,
            ),
            new DesktopOpener(new RecordingDesktopSpawner(), platform: HostPlatform::Linux),
            launches: new LaunchLatch($this->runtimeDir),
        );
        $this->request = new Request('GET', '/', [], ['host' => 'bootbox:7676']);
    }

    /**
     * A database that holds no saved copy of a starter rule, so the boot's starter rules follow
     * nothing and finish, as on an install that has none.
     */
    private static function starterRuleDatabase(): MainDatabase
    {
        $db = new \App\Core\Database\SqliteConnection(':memory:');
        $db->exec('CREATE TABLE tag_definitions (id INTEGER PRIMARY KEY, kind TEXT NOT NULL, template_json TEXT NOT NULL DEFAULT \'\')');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $main->method('getDatabasePath')->willReturn(':memory:');

        return $main;
    }

    protected function tearDown(): void
    {
        foreach ($this->originalSession as $variable => $value) {
            putenv($value === false ? $variable : $variable . '=' . $value);
        }
        foreach (glob($this->runtimeDir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->runtimeDir)) {
            rmdir($this->runtimeDir);
        }
        $_SERVER = $this->originalServer;
        putenv(InstallShape::ENV . ($this->originalInstallShape === false ? '' : '=' . $this->originalInstallShape));
        foreach ($this->originalMercure as $key => $value) {
            putenv($key . ($value === false ? '' : '=' . $value));
        }
        foreach ($this->originalIni as $key => $value) {
            ini_set($key, $value);
        }
        error_reporting($this->originalErrorReporting);
    }

    /** The account chosen on the database recovery page is installed at boot. */
    #[AllowMockObjectsWithoutExpectations]
    public function testARecoveryAccountIsInstalledAtBoot(): void
    {
        self::assertTrue(RecoveryAccount::in($this->runtimeDir)->store('owner', password_hash('new-password', PASSWORD_DEFAULT)));

        $this->bootstrapper->bootstrap();

        self::assertFalse(RecoveryAccount::in($this->runtimeDir)->exists());
    }

    /** Boot work stays separate from the two requests a worker serves afterward. */
    public function testBootstrapRunsStartupWorkWithoutRepeatingItOnRequests(): void
    {
        self::assertSame(0, $this->catalogSyncs);
        $this->expectRequests(2);
        $this->console->setEnabled(false);
        putenv('MERCURE_HUB_URL=https://before.test/hub');
        $this->bootstrapper->bootstrap();
        self::assertSame('https://hub.test/.well-known/mercure', getenv()['MERCURE_HUB_URL'] ?? false);
        self::assertSame([], $this->globals);

        putenv('MERCURE_HUB_URL=https://request.test/hub');
        $this->bootstrapper->beginRequest($this->config, 'first', $this->request);
        $_SERVER['REMOTE_ADDR'] = '203.0.113.8';
        $this->bootstrapper->beginRequest($this->config, 'second', $this->request);

        self::assertSame('https://request.test/hub', getenv()['MERCURE_HUB_URL'] ?? false);
        self::assertSame([
            ['preset', 'rename'], ['read', 'app.last_seen_version'],
        ], $this->bootCalls);
        self::assertSame([[EventType::AppStarted, sprintf('Tabularr started (version %s).', AppVersion::full())]], $this->events);
        self::assertSame(1, $this->catalogSyncs, 'The task catalog table syncs once at boot, not per request.');
        self::assertSame(1, $this->builtInSyncs, 'The built-in task presets sync once at boot, not per request.');
    }

    /**
     * The idle release restarts a web worker to give its memory back, and the restarted worker
     * boots again inside the same launch, so it must not write a second "Tabularr started" row on
     * the Events page for a start that did not happen. A new launch writes one, and a run with no
     * launch id, such as `php -S`, writes one for each boot as before.
     */
    public function testAWorkerThatRestartsInTheSameLaunchRecordsNoSecondStart(): void
    {
        $this->csrf->expects(self::never())->method('ensureSessionToken');
        $this->jobs->expects(self::never())->method('reconcileOrphanedActiveJobs');
        $this->console->setEnabled(false);
        $started = [EventType::AppStarted, sprintf('Tabularr started (version %s).', AppVersion::full())];
        try {
            LaunchId::overrideForTests('launch-one');
            $this->bootstrapper->bootstrap();
            $this->bootstrapper->bootstrap();
            self::assertSame([$started], $this->events, 'A worker restarted in the same launch records no second start.');

            LaunchId::overrideForTests('launch-two');
            $this->bootstrapper->bootstrap();
            self::assertSame([$started, $started], $this->events, 'A new launch records its start.');

            LaunchId::overrideForTests('');
            $this->bootstrapper->bootstrap();
            $this->bootstrapper->bootstrap();
            self::assertCount(4, $this->events, 'A run with no launch id records every boot, as before.');
        } finally {
            LaunchId::overrideForTests(null);
        }
    }

    /**
     * The launch work writes to the database, and a worker restarted by Release Idle Memory or a
     * thread FrankenPHP adds boots again inside the same launch, so only the first boot of a launch
     * seeds the presets and syncs the task catalog and the built-in task presets. A new launch, which
     * every start of the service, every update, and every restore is, does it all again, and a run
     * with no launch id, such as `php -S`, does it at every boot as before.
     */
    public function testAWorkerThatRestartsInTheSameLaunchRepeatsNoLaunchWork(): void
    {
        $this->csrf->expects(self::never())->method('ensureSessionToken');
        $this->jobs->expects(self::never())->method('reconcileOrphanedActiveJobs');
        $this->console->setEnabled(false);
        $seeds = fn(): int => count(array_filter($this->bootCalls, static fn(mixed $call): bool => $call === ['preset', 'rename']));
        try {
            LaunchId::overrideForTests('launch-one');
            $this->bootstrapper->bootstrap();
            $this->bootstrapper->bootstrap();
            self::assertSame(1, $seeds(), 'A worker restarted in the same launch seeds nothing.');
            self::assertSame(1, $this->catalogSyncs, 'A worker restarted in the same launch syncs no task catalog.');
            self::assertSame(1, $this->builtInSyncs, 'A worker restarted in the same launch syncs no built-in task presets.');

            LaunchId::overrideForTests('launch-two');
            $this->bootstrapper->bootstrap();
            self::assertSame(2, $seeds(), 'A new launch seeds again.');
            self::assertSame(2, $this->catalogSyncs);
            self::assertSame(2, $this->builtInSyncs);

            LaunchId::overrideForTests('');
            $this->bootstrapper->bootstrap();
            $this->bootstrapper->bootstrap();
            self::assertSame(4, $this->catalogSyncs, 'A run with no launch id syncs at every boot, as before.');
        } finally {
            LaunchId::overrideForTests(null);
        }
    }

    /** @return iterable<string, array{string, bool, bool, bool, bool}> */
    public static function startupVersions(): iterable
    {
        yield 'first install' => ['', false, false, true, false];
        yield 'version unchanged' => ['current', false, false, true, false];
        yield 'upgrade won' => ['0.0.1-beta', false, false, true, true];
        yield 'upgrade from a version whose scans fetched every order' => [FetchOtherOrdersOwed::FIRST_FULL_SCAN_VERSION, false, false, true, true];
        yield 'upgrade claimed by another worker' => ['0.0.1-beta', false, false, false, false];
        yield 'version read fails' => ['0.0.1-beta', true, false, true, false];
        yield 'version claim fails' => ['0.0.1-beta', false, true, true, false];
    }

    #[DataProvider('startupVersions')]
    public function testStartupVersionEventsRequireAClaimedTransition(string $lastSeen, bool $readFails, bool $claimFails, bool $claimed, bool $updated): void
    {
        $this->csrf->expects(self::never())->method('ensureSessionToken');
        $this->jobs->expects(self::never())->method('reconcileOrphanedActiveJobs');
        $lastSeen = $lastSeen === 'current' ? AppVersion::full() : $lastSeen;
        $this->versionRead = $readFails ? Result::databaseFailure('Version read failed') : Result::successWithArray(['value' => $lastSeen]);
        $this->versionClaim = $claimFails
            ? Result::databaseFailure('Version claim failed')
            : Result::successWithBool($claimed);
        $this->console->setEnabled(false);

        $this->bootstrapper->bootstrap();

        $calls = [['preset', 'rename'], ['read', 'app.last_seen_version']];
        if (!$readFails && $lastSeen !== AppVersion::full()) {
            $calls[] = ['claim', 'app.last_seen_version', $lastSeen, AppVersion::full()];
        }
        if ($updated) {
            // The first start after an upgrade records the volume of each trash copy that has none.
            $calls[] = ['launch', (new TaskRegistry())->keyFor(\App\Tasks\System\FindTrashFoldersSystemTask::class)];
            // m496a: an update from a version whose scans did not fetch every episode order owes one run of Fetch Other Orders.
            if (FetchOtherOrdersOwed::owedAfter($lastSeen)) {
                $calls[] = ['write', FetchOtherOrdersOwed::KEY, '1'];
            }
        }
        self::assertSame($calls, $this->bootCalls);
        $events = [[EventType::AppStarted, sprintf('Tabularr started (version %s).', AppVersion::full())]];
        if ($updated) {
            $events[] = [EventType::AppUpdated, sprintf('Updated to version %s.', AppVersion::full())];
        }
        self::assertSame($events, $this->events);
    }

    /** A second visitor and a settings save replace the previous request's template values. */
    public function testRefreshesVisitorAndDisplaySettingsOnConsecutiveRequests(): void
    {
        $this->developmentMode = true;
        $this->expectRequests(2);
        $this->bootstrapper->beginRequest($this->config, 'first', $this->request);
        self::assertSame([['enabled' => true, 'username' => ''], true, ['M:' => '/srv/media'], 'windows', true, true, 'video,audio'], [
            $this->globals['authState'], $this->globals['localClient'], $this->globals['clientMounts'],
            $this->globals['clientFilesystem'], $this->globals['libraryReadOnly'], $this->globals['storageProbeEnabled'], $this->globals['topSearchTypesStored'],
        ]);

        $_SERVER['REMOTE_ADDR'] = '203.0.113.8';
        $this->authenticated = false;
        $this->readOnly = false;
        $this->mountMap = new MountMap(['/Volumes/media' => '/srv/media'], ClientFilesystem::Posix);
        $this->booleans = ['ui.check_file' => false, 'ui.thin_scrollbars' => false, 'ui.illustrations' => false, 'ui.table_pinned_columns' => false, 'ui.top_search_all_libraries' => false, 'ui.jump_keeps_filter_preset' => false];
        $this->strings['ui.top_search_types'] = 'audio';
        $this->bootstrapper->beginRequest($this->config, 'second', $this->request);

        self::assertSame([['enabled' => false, 'username' => ''], false, ['/Volumes/media' => '/srv/media'], 'posix', false, false, 'audio'], [
            $this->globals['authState'], $this->globals['localClient'], $this->globals['clientMounts'],
            $this->globals['clientFilesystem'], $this->globals['libraryReadOnly'], $this->globals['storageProbeEnabled'], $this->globals['topSearchTypesStored'],
        ]);
        self::assertSame(true, $this->globals['servedInClear'], 'An outside visitor over plain HTTP is told so on every page.');
        self::assertSame(false, $this->globals['thinScrollbars']);
        self::assertSame(false, $this->globals['showIllustrations']);
        self::assertSame(false, $this->globals['topSearchAllLibraries']);
        self::assertSame(false, $this->globals['jumpKeepsFilterPreset']);
        self::assertSame(false, $this->globals['tablePinnedColumns']);
    }

    /** A relay on this computer is not offered the desktop menu items, and neither is a call with no request. */
    public function testTheDesktopItemsAreOfferedOnlyToABrowserOnThisComputer(): void
    {
        $this->expectRequests(3);
        $this->bootstrapper->beginRequest($this->config, 'browser', $this->request);
        self::assertTrue($this->globals['localClient']);

        $this->bootstrapper->beginRequest($this->config, 'relay', new Request('GET', '/', [], ['host' => 'bootbox:8090']));
        self::assertFalse($this->globals['localClient']);

        $this->bootstrapper->beginRequest($this->config, 'none');
        self::assertFalse($this->globals['localClient']);
    }

    /** A Linux server outside a desktop session can show nothing, so its pages offer none of the items. */
    public function testTheDesktopItemsAreNotOfferedOutsideADesktopSession(): void
    {
        $this->expectRequests(3);
        $this->bootstrapper->beginRequest($this->config, 'session', $this->request);
        self::assertTrue($this->globals['localClient']);

        putenv('DISPLAY');
        $this->bootstrapper->beginRequest($this->config, 'no session', $this->request);
        self::assertFalse($this->globals['localClient']);

        putenv('WAYLAND_DISPLAY=wayland-0');
        $this->bootstrapper->beginRequest($this->config, 'another session', $this->request);
        self::assertTrue($this->globals['localClient']);
    }

    /** @return iterable<string, array{int, int|float}> */
    public static function playerVolumes(): iterable
    {
        yield 'lower bound' => [-20, 0];
        yield 'percentage' => [65, 0.65];
        yield 'upper bound' => [150, 1];
    }

    #[DataProvider('playerVolumes')]
    public function testRefreshesPlayerPreferencesOnTheNextRequest(int $volume, int|float $gain): void
    {
        $this->expectRequests(2);
        $this->bootstrapper->beginRequest($this->config, 'first', $this->request);
        $this->strings['ui.player_video_transcode'] = 'unrecognized';
        $this->strings['ui.player_transcode_resolution'] = '1080p';
        $this->strings['ui.player_bitmap_subtitle_mode'] = 'overlay';
        $this->integers['ui.player_default_volume'] = $volume;
        $this->bootstrapper->beginRequest($this->config, 'second', $this->request);
        self::assertSame([
            'videoTranscode' => 'ask', 'defaultVolume' => $gain,
            'transcodeResolution' => '1080p', 'bitmapSubtitleMode' => 'overlay',
        ], $this->globals['playerPreferences']);
    }

    /** Pins the complete global contract and its values on every call. */
    public function testPublishesEveryNamedGlobalOnEveryRequest(): void
    {
        $this->expectRequests(2);
        $expected = $this->serviceGlobals + [
            'cspNonce' => 'request-nonce',
            'theme' => 'light',
            'dateFormatter' => new DateFormatter('iso', 'UTC'),
            'authState' => ['enabled' => true, 'username' => ''],
            'localClient' => true,
            'servedInClear' => false,
            'clientMounts' => ['M:' => '/srv/media'],
            'clientFilesystem' => 'windows',
            'developmentMode' => false,
            'libraryReadOnly' => true,
            'installShape' => InstallShape::Desktop,
            'updateAvailable' => false,
            'storageProbeEnabled' => true,
            'playerPreferences' => [
                'videoTranscode' => 'never',
                'defaultVolume' => 0.37,
                'transcodeResolution' => '720p',
                'bitmapSubtitleMode' => 'ocr',
            ],
            'tablePinnedColumns' => true,
            'thinScrollbars' => true,
            'showIllustrations' => true,
            'titleTagStyle' => 'simple',
            'topSearchTypesStored' => 'video,audio',
            'topSearchAllLibraries' => true,
            'topbarCounts' => $this->topbarCounts,
            'jumpKeepsFilterPreset' => true,
            'titleKeepsFilterPreset' => true,
            'helpPanelPinned' => true,
            'presetMenuDescriptions' => 'automatic',
        ];

        $helpTipCallouts = [];
        for ($request = 0; $request < 2; $request++) {
            $this->clearGlobals();
            $this->bootstrapper->beginRequest($this->config, 'request-nonce', $this->request);
            self::assertEqualsCanonicalizing([...array_keys($expected), 'helpTipCallout', 'helpTopics'], array_keys($this->globals));
            self::assertInstanceOf(HelpTipCallout::class, $this->globals['helpTipCallout']);
            // No help folder is built for the test, so no topic draws a button.
            self::assertEquals(HelpTopics::none(), $this->globals['helpTopics']);
            $helpTipCallouts[] = $this->globals['helpTipCallout'];
            foreach ($expected as $name => $value) {
                if ($value instanceof DateFormatter) {
                    self::assertEquals($value, $this->globals[$name], $name);
                    continue;
                }
                self::assertSame($value, $this->globals[$name], $name);
            }
        }
        self::assertNotSame(
            $helpTipCallouts[0],
            $helpTipCallouts[1],
            'Each request gets its own help tip presenter, so no dismissal outlives the request that read it.',
        );
    }

    public function testReplacesTheCspNonceBetweenRequests(): void
    {
        $this->expectRequests(2);
        $this->bootstrapper->beginRequest($this->config, 'first-visitor-nonce', $this->request);
        self::assertSame('first-visitor-nonce', $this->globals['cspNonce']);

        $this->bootstrapper->beginRequest($this->config, 'second-visitor-nonce', $this->request);
        self::assertSame('second-visitor-nonce', $this->globals['cspNonce']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function tagStyles(): iterable
    {
        yield 'colorful' => ['colorful', 'colorful'];
        yield 'simple' => ['simple', 'simple'];
        yield 'a value no option names' => ['loud', 'simple'];
    }

    /** The layout writes the global into an attribute, so only a known style reaches it. */
    #[DataProvider('tagStyles')]
    public function testPublishesTheTagChipStyle(string $stored, string $expected): void
    {
        $this->expectRequests(1);
        $this->strings['ui.title_tag_style'] = $stored;
        $this->bootstrapper->beginRequest($this->config, 'nonce', $this->request);
        self::assertSame($expected, $this->globals['titleTagStyle']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function themes(): iterable
    {
        yield 'invalid' => ['missing-theme', 'dark'];
        yield 'empty' => ['', 'dark'];
        yield 'light' => ['light', 'light'];
        yield 'dark' => ['dark', 'dark'];
        yield 'auto' => ['auto', 'auto'];
    }

    #[DataProvider('themes')]
    public function testValidatesTheConfiguredTheme(string $configured, string $expected): void
    {
        $this->expectRequests(1);
        $this->strings['general.theme'] = $configured;
        $this->bootstrapper->beginRequest($this->config, 'nonce', $this->request);
        self::assertSame($expected, $this->globals['theme']);
    }

    public function testReadsAThemeChangeOnTheNextRequest(): void
    {
        $this->expectRequests(2);
        $this->bootstrapper->beginRequest($this->config, 'nonce', $this->request);
        self::assertSame('light', $this->globals['theme']);

        $this->strings['general.theme'] = 'auto';
        $this->bootstrapper->beginRequest($this->config, 'nonce', $this->request);
        self::assertSame('auto', $this->globals['theme']);
    }

    public function testReadsDevelopmentModeFromFileConfigOnEveryRequest(): void
    {
        $this->expectRequests(3);
        foreach ([false, true, false] as $developmentMode) {
            $this->developmentMode = $developmentMode;
            $this->bootstrapper->beginRequest($this->config, 'nonce', $this->request);
            self::assertSame($developmentMode, $this->globals['developmentMode']);
        }
    }

    public function testRefreshesBothLoggerThresholdsAndDisablesDirectOutput(): void
    {
        $this->expectRequests(2);
        $this->bootstrapper->beginRequest($this->config, 'nonce', $this->request);
        self::assertSame(LogThreshold::Warning, $this->logger->getPersistedThreshold());
        self::assertSame(LogThreshold::Debug, $this->logger->getCaptureThreshold());
        self::assertFalse($this->console->isEnabled());

        $this->persistedThreshold = 'debug';
        $this->captureThreshold = 'error';
        $this->console->setEnabled(true);
        $this->bootstrapper->beginRequest($this->config, 'nonce', $this->request);
        self::assertSame(LogThreshold::Debug, $this->logger->getPersistedThreshold());
        self::assertSame(LogThreshold::Error, $this->logger->getCaptureThreshold());
        self::assertFalse($this->console->isEnabled());
    }

    public function testRebuildsTheDateFormatterFromFreshConfig(): void
    {
        $this->expectRequests(2);
        $this->bootstrapper->beginRequest($this->config, 'nonce', $this->request);
        $first = $this->globals['dateFormatter'];
        self::assertInstanceOf(DateFormatter::class, $first);
        self::assertSame('2026-01-15 12:00:00', $first->event('2026-01-15 12:00:00'));

        $this->strings['general.timezone'] = 'America/Los_Angeles';
        $this->bootstrapper->beginRequest($this->config, 'nonce', $this->request);
        $second = $this->globals['dateFormatter'];
        self::assertInstanceOf(DateFormatter::class, $second);
        self::assertNotSame($first, $second);
        self::assertSame('2026-01-15 04:00:00', $second->event('2026-01-15 12:00:00'));
    }

    public function testRefreshesCsrfAndReconcilesOrphanedJobsOnEveryRequest(): void
    {
        $this->expectRequests(3);
        for ($request = 0; $request < 3; $request++) {
            $this->bootstrapper->beginRequest($this->config, 'nonce', $this->request);
        }
    }

    /** Requires each request to refresh CSRF state and reconcile orphaned jobs. */
    private function expectRequests(int $count): void
    {
        $this->csrf->expects(self::exactly($count))->method('ensureSessionToken');
        $this->jobs->expects(self::exactly($count))->method('reconcileOrphanedActiveJobs')
            ->willReturnCallback(static fn(): Result => Result::successWithInt(0));
    }

    private function clearGlobals(): void
    {
        $this->globals = [];
    }
}
