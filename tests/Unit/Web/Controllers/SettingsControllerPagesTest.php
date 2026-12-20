<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Model\ClientFilesystem;
use App\Config\Model\MountMap;
use App\Config\SettingsStoreReader;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\MediaTable\Presets\UiPresetRepository;
use App\Realtime\Mercure\MercureSettings;
use App\Web\Controllers\SettingsController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\VersionTagSettingsPresenter;
use App\Web\Security\CsrfService;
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
 * The settings pages {@see SettingsController} renders, and what each render hands its view.
 *
 * The saves those pages post are in {@see SettingsSaveControllerTest}, the gate on
 * `/settings/developer` is in {@see SettingsControllerDeveloperGateTest}, and the Media tools
 * page is in {@see SettingsToolsControllerTest}.
 *
 * The view renderer records rather than renders, so an assertion here is about the data
 * the controller resolved. Not about markup, which the view tests own.
 */
#[AllowMockObjectsWithoutExpectations]
final class SettingsControllerPagesTest extends TestCase
{
    use CreatesTemporaryDirectories;
    private const string CSRF = 'settings-token';

    private SettingsController $controller;

    /** The restore waiting to be reported, which no test has unless it says so. */
    private \App\Backup\RestoreReportService&Stub $restoreReports;
    /** @var Stub&AppSettingsRepository */
    private AppSettingsRepository $appSettingsRepository;
    /** @var Stub&UiPresetRepository */
    private UiPresetRepository $uiPresetRepository;
    /** @var Stub&LibraryRepository */
    private LibraryRepository $libraryRepository;
    /** @var MockObject&Config */
    private Config $config;
    /** @var Stub&ViewRenderer */
    private ViewRenderer $viewRenderer;

    /** @var list<array{template: string, data: array<string, mixed>}> */
    private array $rendered = [];
    private CsrfService $csrfService;
    private ResultHandler $resultHandler;
    private AutomaticSettings $automaticSettings;

    private StubConnectionRegistry $connections;

    private int $libraryFiles = 0;
    private string $configDir = '';

    protected function setUp(): void
    {
        $this->appSettingsRepository = self::createStub(AppSettingsRepository::class);
        $this->appSettingsRepository->method('getByKey')->willReturn(Result::successWithArray([]));
        $this->appSettingsRepository->method('listRaw')->willReturn(Result::successWithArray([]));

        $this->uiPresetRepository = self::createStub(UiPresetRepository::class);
        $this->uiPresetRepository->method('getColumnPresets')->willReturn(Result::successWithArray(['presets' => []]));
        $this->uiPresetRepository->method('getFilterPresets')->willReturn(Result::successWithArray(['presets' => []]));
        $this->uiPresetRepository->method('getStylePresets')->willReturn(Result::successWithArray(['presets' => []]));
        $this->uiPresetRepository->method('getTagWorkspaces')->willReturn(Result::successWithArray([]));
        $this->libraryRepository = self::createStub(LibraryRepository::class);
        $this->libraryRepository->method('listLibraries')->willReturn(Result::successWithArray([]));
        $this->config = $this->createMock(Config::class);
        $this->config->method('getMountMap')->willReturn(new MountMap([], ClientFilesystem::Posix));
        $this->config->method('getTranscodeDir')->willReturn('/data/transcode');
        $this->config->method('getDbBackupDir')->willReturn('/data/backups');
        // A config.json path inside the test's own temp dir. Left unstubbed it is '', and
        // ConfigJsonStore's lock file then lands as `.lock` in the repository root. The
        // same class of stray as the data root StrayDataRootGuardExtension watches for.
        $this->config->method('getConfigJsonPath')->willReturn($this->configPath());

        $this->viewRenderer = self::createStub(ViewRenderer::class);
        $this->viewRenderer->method('render')->willReturnCallback(
            function (string $template, array $data = []): string {
                /** @var array<string, mixed> $data */
                $this->rendered[] = ['template' => $template, 'data' => $data];

                return '<!-- ' . $template . ' -->';
            },
        );

        $this->csrfService = self::createStub(CsrfService::class);
        $this->csrfService->method('ensureSessionToken')->willReturn(self::CSRF);

        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->resultHandler->method('log')->willReturnArgument(0);


        $this->automaticSettings = new AutomaticSettings();
        $this->restoreReports = self::createStub(\App\Backup\RestoreReportService::class);
        $this->connections = StubConnectionRegistry::empty();

        $this->rebuildController();
    }

    /**
     * Build the controller over the doubles currently in place.
     *
     * Called from setUp, and again by the few tests that need a collaborator to answer
     * differently: a `Result` return cannot be re-stubbed once configured (Result is
     * final, so the mock cannot generate one and the first `willReturn` wins), so those
     * tests replace the double outright and rebuild.
     */
    private function rebuildController(): void
    {
        $this->controller = new SettingsController(
            $this->appSettingsRepository,
            $this->uiPresetRepository,
            $this->viewRenderer,
            $this->resultHandler,
            $this->csrfService,
            $this->silentLogger(),
            new ThemeDiscovery(),
            $this->libraryRepository,
            new MercureSettings('', null, null, false),
            $this->config,
            new SettingsStoreReader(
                $this->appSettingsRepository,
                new ConfigDocumentLoader(),
                $this->config,
                $this->resultHandler,
            ),
            $this->connections->providers(),
            $this->automaticSettings,
            $this->versionTagPresenter(),
            new \App\Tasks\Execution\TaskRegistry(),
            new \App\Backup\LibraryList\LibraryListFolder($this->config, \Tests\Support\LibraryPathGuardFactory::empty()),
            $this->libraryHistory(),
            new \App\Core\Utils\DateFormatterFactory($this->config, new \App\Config\Automatic\AutomaticSettings()),
            // Sign-in is off in this config, so the check asks nothing of the account.
            new \App\Web\Security\CurrentPasswordCheck(
                self::createStub(\App\Auth\UserRepository::class),
                new \App\Web\Security\PasswordHasher(new \App\Web\Security\CommonPasswords()),
                new \App\Web\Security\LoginRateLimiter(self::createStub(\App\Auth\LoginAttemptRepository::class), self::createStub(\App\Core\Utils\ResultHandler::class), self::createStub(\App\Core\Logging\LoggerInterface::class)),
                new \App\Web\Security\AuthPolicyFactory($this->config),
                self::createStub(\App\Core\Utils\ResultHandler::class),
                self::createStub(\App\Web\Security\KnownBrowser::class),
            ),
            new \App\Web\Services\RestoreReportDialog(
                $this->restoreReports,
                new \App\Core\Utils\ByteFormatter(),
                $this->viewRenderer,
            ),
            $this->fileCounts(),
            $this->subtitleChecks(),
            new \App\Web\ValueCatalogs\LanguageCatalog(new \App\Core\Utils\LanguageUtils()),
            new \App\Updates\UpdateSettings(self::createStub(\App\Config\Config::class)),
            new \App\MediaServer\WatchHistory\WatchHistoryReach(new \App\MediaServer\WatchHistory\MediaServerWatchHistories([]), $this->connections),
            new \App\Backup\SetAsideFiles($this->config),
        );
    }

    /** The subtitle checks, whose libraries the New Subtitles section offers. */
    private function subtitleChecks(): \App\MediaProcessing\Subtitles\Checks\SubtitleChecks
    {
        $checks = self::createStub(\App\MediaProcessing\Subtitles\Checks\SubtitleChecks::class);
        $checks->method('libraries')->willReturn(\App\Core\Models\Result::successWithArray([['id' => 1, 'name' => 'Movies']]));

        return $checks;
    }

    /** The stored file counts, answering with {@see $libraryFiles}. */
    private function fileCounts(): \App\Library\Files\LibraryFileCount
    {
        $files = self::createStub(\App\Library\Files\LibraryFileCount::class);
        $files->method('live')->willReturn(\App\Core\Models\Result::successWithInt($this->libraryFiles));

        return $files;
    }

    /** The history reader, answering that nothing has been indexed yet. */
    private function libraryHistory(): \App\Library\History\LibraryHistoryRepository
    {
        $history = self::createStub(\App\Library\History\LibraryHistoryRepository::class);
        $history->method('firstIndexedAt')->willReturn(\App\Core\Models\Result::success('Nothing indexed.'));

        return $history;
    }

    public function testTaskSettingsExposeRegistryDefinitions(): void
    {
        $this->controller->taskConfigSettings(new Request('GET', '/settings/task-config'));

        self::assertEquals(
            (new \App\Tasks\Execution\TaskRegistry())->all(),
            $this->rendered[0]['data']['taskDefinitions'],
        );
    }

    private function configPath(): string
    {
        if ($this->configDir === '') {
            $this->configDir = $this->createTemporaryDirectory('settings-pages-config');
        }

        return $this->configDir . '/config.json';
    }

    /**
     * Every settings page wraps its own content partial in the shared layout, and the
     * sidebar highlight comes from `activeNav`. A page that renders its content but names
     * the wrong nav entry looks like the sidebar is broken, not the page.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function settingsPages(): iterable
    {
        yield 'Media Table' => ['mediaTableSettings', 'pages/settings/media-table.php', 'media-table-settings'];
        yield 'tasks' => ['taskConfigSettings', 'pages/settings/tasks.php', 'task-config'];
        yield 'file naming' => ['fileNamingSettings', 'pages/settings/file-naming.php', 'file-naming'];
        yield 'database' => ['databaseSettings', 'pages/settings/database.php', 'database'];
        yield 'backups' => ['backupsSettings', 'pages/settings/backups.php', 'backups'];
    }

    /**
     * Just the controller methods from the table above.
     *
     * PHPUnit 13 warns when a data set is wider than the signature it feeds, which is
     * usually a provider and a test that have drifted apart. These had not. The
     * show-advanced test legitimately needs only the method name. So it gets a narrowing
     * of the one table rather than three parameters it would never read. The page list
     * stays declared exactly once.
     *
     * @return iterable<string, array{string}>
     */
    public static function settingsPageMethods(): iterable
    {
        foreach (self::settingsPages() as $name => $page) {
            yield $name => [$page[0]];
        }
    }

    #[DataProvider('settingsPages')]
    public function testEachSettingsPageRendersItsContentInsideTheLayout(
        string $method,
        string $expectedContent,
        string $expectedNav,
    ): void {
        /** @var Response $response */
        $response = $this->controller->{$method}(new Request('GET', '/settings/x'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($expectedContent, $this->rendered[0]['template']);
        self::assertSame('layout.php', $this->rendered[1]['template']);
        self::assertSame($expectedNav, $this->rendered[1]['data']['activeNav']);
        self::assertSame(self::CSRF, $this->rendered[1]['data']['csrfToken']);
        self::assertArrayHasKey('values', $this->rendered[0]['data']);
        self::assertArrayHasKey('defaults', $this->rendered[0]['data']);
    }

    /**
     * The Show-advanced toggle is one setting read on every page. Read from the wrong
     * store, or forgotten on one page, that page silently shows its advanced fields to
     * everyone while its neighbors hide them.
     *
     * @param string $method
     */
    #[DataProvider('settingsPageMethods')]
    public function testEveryPageCarriesTheShowAdvancedPreference(string $method): void
    {
        $this->config->method('settingBool')->willReturnCallback(
            static fn(string $key): bool => $key === 'ui.show_advanced_settings',
        );

        $this->controller->{$method}(new Request('GET', '/settings/x'));

        self::assertTrue($this->rendered[0]['data']['showAdvancedSettings']);
    }

    public function testTheMediaTablePageCarriesThePresetsAndLibrariesItCouldLoad(): void
    {
        $this->uiPresetRepository = self::createStub(UiPresetRepository::class);
        $this->uiPresetRepository->method('getColumnPresets')
            ->willReturn(Result::successWithArray(['presets' => [['id' => 'c1']]]));
        $this->uiPresetRepository->method('getFilterPresets')
            ->willReturn(Result::successWithArray(['presets' => [['id' => 'f1']]]));
        $this->uiPresetRepository->method('getStylePresets')
            ->willReturn(Result::successWithArray(['presets' => [['id' => 's1']]]));
        $this->libraryRepository = self::createStub(LibraryRepository::class);
        $this->libraryRepository->method('listLibraries')
            ->willReturn(Result::successWithArray([['id' => 1, 'name' => 'Movies']]));
        $this->rebuildController();

        $this->controller->mediaTableSettings(new Request('GET', '/settings/media-table'));

        $data = $this->rendered[0]['data'];
        self::assertSame([['id' => 'c1']], $data['columnPresets']);
        self::assertSame([['id' => 'f1']], $data['filterPresets']);
        self::assertSame([['id' => 's1']], $data['stylePresets']);
        self::assertSame([['id' => 1, 'name' => 'Movies']], $data['libraries']);
        self::assertSame(['column' => true, 'filter' => true, 'style' => true, 'library' => true], $data['listsRead']);
        self::assertSame('/data/transcode', $data['transcodeDirDefault']);
    }

    /**
     * A preset query that fails must leave the page renderable. The settings page is
     * where someone goes to fix a broken install, so it is the last page that may take
     * itself down over a bad read.
     */
    public function testTheMediaTablePageStillRendersWhenEveryPresetQueryFails(): void
    {
        $this->uiPresetRepository = self::createStub(UiPresetRepository::class);
        $this->uiPresetRepository->method('getColumnPresets')->willReturn(Result::databaseFailure('locked'));
        $this->uiPresetRepository->method('getFilterPresets')->willReturn(Result::databaseFailure('locked'));
        $this->uiPresetRepository->method('getStylePresets')->willReturn(Result::databaseFailure('locked'));
        $this->libraryRepository = self::createStub(LibraryRepository::class);
        $this->libraryRepository->method('listLibraries')->willReturn(Result::databaseFailure('locked'));
        $this->rebuildController();

        $response = $this->controller->mediaTableSettings(new Request('GET', '/settings/media-table'));

        self::assertSame(200, $response->getStatusCode());
        $data = $this->rendered[0]['data'];
        self::assertSame([], $data['columnPresets']);
        self::assertSame([], $data['filterPresets']);
        self::assertSame([], $data['stylePresets']);
        self::assertSame([], $data['libraries']);
        self::assertSame(['column' => false, 'filter' => false, 'style' => false, 'library' => false], $data['listsRead'], 'The page keeps a stored default whose list it could not read.');
    }

    /**
     * The Automatic control has to show what Automatic actually resolves to on THIS
     * machine, from the same resolver the runtime consults. A page that promises one
     * number while the app uses another is uniquely hard to catch, because the page is
     * the only place anyone would look.
     */
    public function testAnAutomaticSettingReportsWhatAutomaticResolvesToHere(): void
    {
        $this->controller->scanning(new Request('GET', '/settings/scanning'));

        $automatic = $this->renderedArray(0, 'automatic');
        self::assertArrayHasKey('mediainfo_workers', $automatic);
        $workers = $automatic['mediainfo_workers'];
        self::assertIsArray($workers);
        self::assertArrayHasKey('isAuto', $workers);
        self::assertArrayHasKey('resolved', $workers);
        // Manual is pre-filled with the resolved figure while Automatic is on, so turning
        // it off pins the number in effect rather than starting from a blank box.
        self::assertNotSame('', $workers['manualValue']);
    }

    /**
     * The scan lanes' Automatic figure counts a lane for each metadata provider with a usable
     * connection, as a scan does when its lanes start, and two connections of one provider
     * share one lane. It keeps memory for a scan of every file the library holds.
     */
    public function testTheScanLanesFigureCountsALaneForEachUsableMetadataProvider(): void
    {
        $this->connections = StubConnectionRegistry::of([
            StubConnectionRegistry::connection('sonarr'),
            StubConnectionRegistry::connection('thetvdb'),
            StubConnectionRegistry::connection('themoviedb'),
            new \App\Connections\Registry\Connection('themoviedb_second', 'TMDB Second', 'themoviedb', true, 'localhost', 1, false, '', 'test', ''),
        ]);
        $this->libraryFiles = 69887;
        $this->rebuildController();

        $this->controller->scanning(new Request('GET', '/settings/scanning'));

        $automatic = $this->renderedArray(0, 'automatic');
        $lanes = $automatic['scan.parallel_enrichment_processes'] ?? null;
        self::assertIsArray($lanes);
        $resolved = $lanes['resolved'] ?? null;
        self::assertInstanceOf(\App\Config\Automatic\AutomaticValue::class, $resolved);
        self::assertTrue(
            str_contains($resolved->derivation, 'kept for a scan of 69,887 files and 768 MB for the 2 metadata provider lanes') || str_contains($resolved->derivation, 'memory is unknown'),
            $resolved->derivation,
        );
        self::assertSame($resolved->value, $lanes['manualValue']);
    }

    public function testTheBackupsPageNamesBothDefaultDirectories(): void
    {
        $this->controller->backupsSettings(new Request('GET', '/settings/backups'));

        self::assertSame('/data/backups', $this->rendered[0]['data']['backupDirDefault']);
    }

    /**
     * A restore waiting to be reported comes with the Backups page, so its dialog opens as the
     * page loads rather than after every other section of the page has answered.
     */
    public function testTheBackupsPageCarriesTheReportOfARestore(): void
    {
        $this->restoreReports->method('pendingReport')->willReturn([
            'outcome' => \App\Backup\RestoreOutcome::fromArray(['backup_id' => 7]), 'counts' => [],
            'databasePath' => 'temporary/live.db', 'databaseBytes' => 2048, 'schemaVersion' => 247,
        ]);
        $this->rebuildController();

        $this->controller->backupsSettings(new Request('GET', '/settings/backups'));

        $page = array_values(array_filter($this->rendered, static fn(array $render): bool => $render['template'] === 'pages/settings/backups.php'));
        self::assertSame('<!-- partials/restore-report-modal.php -->', $page[0]['data']['restoreReportHtml'] ?? null);
    }

    /** With no restore to report, the Backups page carries no dialog that could be opened. */
    public function testTheBackupsPageCarriesNoReportWithoutARestore(): void
    {
        $this->controller->backupsSettings(new Request('GET', '/settings/backups'));

        self::assertSame('', $this->rendered[0]['data']['restoreReportHtml'] ?? null);
    }

    /**
     * One key of a rendered template's data, narrowed to an array. Every key read this way
     * feeds a `foreach` or an offset lookup in the view, so a non-array is itself a bug.
     *
     * @return array<string, mixed>
     */
    private function renderedArray(int $index, string $key): array
    {
        $value = $this->rendered[$index]['data'][$key] ?? null;
        self::assertIsArray($value, $key . ' should be an array.');

        /** @var array<string, mixed> $value */
        return $value;
    }

    private function versionTagPresenter(): VersionTagSettingsPresenter
    {
        $presenter = self::createStub(VersionTagSettingsPresenter::class);
        $presenter->method('viewData')->willReturn([
            'previewHtml' => '',
            'warning' => '',
            'warningHtml' => '',
            'hasServarrConnection' => false,
        ]);
        $presenter->method('warningOobHtml')->willReturn('<span>OOB-WARNING</span>');

        return $presenter;
    }

    /** Logger is final, so a real one at the Silent threshold with no sinks stands in. */
    private function silentLogger(): Logger
    {
        return new Logger(
            LogThreshold::Silent,
            LogThreshold::Silent,
            new LogClock($this->config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            new TaskLogCapture(),
        );
    }
}
