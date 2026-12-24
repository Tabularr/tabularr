<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppDataRoot;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Deployment\StartedWebServerSize;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Model\MetadataSource;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Config\SettingsStoreReader;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Cache\VersionedCache;
use App\Core\Events\EventRecorder;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryRootWriteVerifier;
use App\Library\EpisodeGuard\EpisodeGuard;
use App\Library\Exclusions\AppFolderPlaces;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Statistics\LibraryStatisticsCache;
use App\Web\Config\SettingsPage;
use App\Web\Controllers\ProviderMatchController;
use App\Web\Controllers\SettingsSaveController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\VersionTagSettingsPresenter;
use App\Web\Services\RebuildTitleMetadataTaskLauncher;
use App\Web\Services\ThemeDiscovery;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The save every scalar settings page posts to: what the shared save refuses, what each
 * page's save adds and the generic single-key save.
 *
 * Which store each key reaches is in {@see SettingsSaveControllerStoreRoutingTest}.
 */
#[AllowMockObjectsWithoutExpectations]
final class SettingsSaveControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;
    private const string CSRF = 'settings-token';

    private SettingsSaveController $controller;
    /** @var Stub&AppSettingsRepository */
    private AppSettingsRepository $appSettingsRepository;
    /** @var MockObject&Config */
    private Config $config;
    /** @var Stub&ViewRenderer */
    private ViewRenderer $viewRenderer;

    /** @var list<array{template: string, data: array<string, mixed>}> */
    private array $rendered = [];
    /** @var list<array{key: string, value: string}> */
    private array $written = [];
    /** @var Result<mixed>|null Overrides what the settings write answers, for the failure paths. */
    private ?Result $upsertResult = null;
    private ResultHandler $resultHandler;
    private VersionedCache $versionedCache;
    /** @var Stub&MetadataSourcePrecedence */
    private MetadataSourcePrecedence $metadataPrecedence;
    /** @var Stub&RebuildTitleMetadataTaskLauncher */
    private RebuildTitleMetadataTaskLauncher $metadataLauncher;
    private string $tempDir = '';
    private string $configDir = '';
    /** @var MockObject&LibraryRootWriteVerifier */
    private LibraryRootWriteVerifier $rootWriteVerifier;
    /** @var list<string> The type of each Mercure event the controller published. */
    private array $published = [];

    protected function setUp(): void
    {
        $this->appSettingsRepository = self::createStub(AppSettingsRepository::class);
        $this->appSettingsRepository->method('getByKey')->willReturn(Result::successWithArray([]));
        $this->appSettingsRepository->method('listRaw')->willReturn(Result::successWithArray([]));
        $this->appSettingsRepository->method('upsertRaw')->willReturnCallback(
            function (string $key, string $value): Result {
                $this->written[] = ['key' => $key, 'value' => $value];

                return $this->upsertResult ?? Result::successWithBool(true, 'saved');
            },
        );

        $this->metadataPrecedence = self::createStub(MetadataSourcePrecedence::class);
        $this->metadataLauncher = self::createStub(RebuildTitleMetadataTaskLauncher::class);

        $this->config = $this->createMock(Config::class);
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

        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->resultHandler->method('log')->willReturnArgument(0);
        $this->versionedCache = self::createStub(VersionedCache::class);
        $this->versionedCache->method('bump')->willReturn(Result::successWithInt(1));
        $this->rootWriteVerifier = $this->createMock(LibraryRootWriteVerifier::class);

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
    /** @param list<string> $libraryRoots */
    private function rebuildController(?\App\Core\Files\UnreachableRootGuard $rootGuard = null, array $libraryRoots = []): void
    {
        $this->controller = new SettingsSaveController(
            $this->appSettingsRepository,
            $this->viewRenderer,
            $this->resultHandler,
            $this->silentLogger(),
            new ThemeDiscovery(),
            $this->config,
            new ConfigJsonStore(
                new ConfigDocumentLoader(),
                new ConfigNormalizer(),
                $this->versionedCache,
                $this->resultHandler,
            ),
            $this->metadataPrecedence,
            $this->metadataLauncher,
            new SettingsStoreReader(
                $this->appSettingsRepository,
                new ConfigDocumentLoader(),
                $this->config,
                $this->resultHandler,
            ),
            $this->versionTagPresenter(),
            self::createStub(ExtensionGroupService::class),
            self::createStub(EventRecorder::class),
            self::createStub(LibraryStatisticsCache::class),
            new \App\Core\Process\ToolLocator(new \App\Core\Process\ToolPathSettings($this->config), \Tests\Support\ManagedTools::none(), []),
            new \App\Core\Process\ToolPathSettings($this->config),
            $rootGuard ?? \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            new \App\Backup\LibraryList\LibraryListFolder($this->config, \Tests\Support\LibraryPathGuardFactory::withRoots($libraryRoots)),
            $this->rootWriteVerifier,
            self::createStub(\App\Scheduling\ScheduleZoneRealigner::class),
            new \App\Web\Services\SettingsSearchIndex(__DIR__ . '/../../../../src/Web/Views'),
            $this->appFolderPlaces($this->config, $libraryRoots),
            \Tests\Support\OnlinePresetsFactory::of(self::createStub(\App\Core\Http\HttpClient::class), $this->config),
            new \App\Web\Services\TopbarPagesNotifier($this->topbarPublisher(), new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class))),
            new \App\Web\Services\ProviderMatchesNotifier($this->topbarPublisher(), new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class))),
        );
    }

    /** A Mercure publisher that keeps the type of each event it is asked to publish in {@see self::$published}. */
    private function topbarPublisher(): \App\Realtime\Mercure\MercurePublisher
    {
        $publisher = self::createStub(\App\Realtime\Mercure\MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(function (string $topic, \App\Realtime\Mercure\MercureEvent $event): Result {
            $this->published[] = $event->eventType();

            return Result::success();
        });

        return $publisher;
    }

    /** @param list<string> $libraryRoots */
    private function appFolderPlaces(Config $config, array $libraryRoots): AppFolderPlaces
    {
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getLibrariesAndWorkFolders')->willReturn([new Library('films', 'Films', '', array_map(
            static fn(string $root): LibraryPath => new LibraryPath($root, 'movie', 1, null, false),
            $libraryRoots,
        ))]);

        return new AppFolderPlaces($config, $registry, ProbeGuardFactory::probesEverything(), self::createStub(VersionedCache::class));
    }

    /** @return iterable<string, array{string}> */
    public static function appFolderSaves(): iterable
    {
        yield 'temp' => ['temp_dir'];
        yield 'trash' => ['trash_dir'];
        yield 'transcode' => ['transcode_dir'];
    }

    private function saveAppFolder(string $key, string $path): string
    {
        $request = new Request('POST', '/settings/save', body: [$key => $path]);

        return (match ($key) {
            'temp_dir' => $this->controller->saveTaskConfigPage($request),
            'trash_dir' => $this->controller->saveTrashPage($request),
            default => $this->controller->saveMediaTablePage($request),
        })->getBody();
    }

    #[DataProvider('appFolderSaves')]
    public function testAnAppFolderThatIsOrHoldsALibraryIsRefusedAndOneInsideIsSaved(string $key): void
    {
        $media = PathNormalizer::normalize($this->createTemporaryDirectory('app-folder'));
        file_put_contents($this->configPath(), '{"schema_version":3,"global_config":{},"connections":{},"libraries":[]}');
        mkdir($media . '/Films/Streams', 0777, true);
        $this->rebuildController(libraryRoots: [$media . '/Films']);

        $same = $this->saveAppFolder($key, $media . '/Films');
        $holds = $this->saveAppFolder($key, $media);
        $inside = $this->saveAppFolder($key, $media . '/Films/Streams');

        self::assertStringContainsString('that is the folder of a library', $same);
        self::assertStringContainsString('because it holds', $holds);
        self::assertStringContainsString('Settings saved.', $inside);
    }

    /** One already set that way keeps running, so a save that posts it again is not refused. */
    #[DataProvider('appFolderSaves')]
    public function testAnAppFolderThatIsAlreadyALibrarysFolderDoesNotBlockASave(string $key): void
    {
        $films = PathNormalizer::normalize($this->createTemporaryDirectory('app-folder'));
        file_put_contents($this->configPath(), '{"schema_version":3,"global_config":{},"connections":{},"libraries":[]}');
        $this->config->method('fileSettingString')->willReturnCallback(static fn(string $asked): string => $asked === $key ? $films : '');
        $this->rebuildController(libraryRoots: [$films]);

        self::assertStringContainsString('Settings saved.', $this->saveAppFolder($key, $films));
    }

    private function configPath(): string
    {
        if ($this->configDir === '') {
            $this->configDir = $this->createTemporaryDirectory('settings-pages-config');
        }

        return $this->configDir . '/config.json';
    }

    /**
     * A save route used to persist every key on its page, reading each as
     * `getInputParam($key, '')`. So a request that omitted a field wrote an empty string
     * over it. A single-key POST to a settings save blanked three directory keys in
     * config.json, and that is reachable from the API and from any partial form.
     */
    public function testOnlyThePostedKeysAreWritten(): void
    {
        $this->controller->saveLogsPage(new Request('POST', '/settings/logs/save', body: [
            '_csrf' => self::CSRF,
            'logging.retention_days' => '30',
        ]));

        self::assertSame(['logging.retention_days'], array_column($this->written, 'key'));
    }

    /**
     * Present-but-empty is a user clearing a field, and must not be confused with absent:
     * the absent key is skipped entirely, the cleared one is written through.
     */
    public function testAFieldPostedEmptyIsStillWritten(): void
    {
        $this->controller->saveBackupsPage(new Request('POST', '/settings/backups/save', body: [
            '_csrf' => self::CSRF,
            'backups.compress' => '',
        ]));

        self::assertSame(
            [['key' => 'backups.compress', 'value' => '']],
            $this->written,
        );
    }

    /**
     * An int field cleared to empty is a different case: the bound check runs before the
     * write and an empty string is not an integer, so it is refused rather than stored as
     * ''. Kept beside the case above because the two look identical in a form post.
     */
    public function testAnIntegerFieldClearedToEmptyIsRefusedRatherThanStored(): void
    {
        $response = $this->controller->saveLogsPage(new Request('POST', '/settings/logs/save', body: [
            '_csrf' => self::CSRF,
            'logging.retention_days' => '',
        ]));

        self::assertStringContainsString('must be a whole number', $response->getBody());
        self::assertSame([], $this->written);
    }

    public function testAnOutOfBoundsIntegerIsRefusedByNameAndBound(): void
    {
        $response = $this->controller->saveLogsPage(new Request('POST', '/settings/logs/save', body: [
            '_csrf' => self::CSRF,
            'logging.retention_days' => '-5',
        ]));

        self::assertStringContainsString('inline-status--error', $response->getBody());
        self::assertStringContainsString('Log Retention must be', $response->getBody());
        self::assertStringContainsString('at least', $response->getBody());
        self::assertSame([], $this->written);
    }

    public function testSomethingThatIsNotAnIntegerAtAllIsRefused(): void
    {
        $response = $this->controller->saveLogsPage(new Request('POST', '/settings/logs/save', body: [
            '_csrf' => self::CSRF,
            'logging.retention_days' => 'thirty',
        ]));

        self::assertStringContainsString('must be a whole number', $response->getBody());
    }

    public function testAnUnknownLogLevelIsRefusedRatherThanStored(): void
    {
        $response = $this->controller->saveLogsPage(new Request('POST', '/settings/logs/save', body: [
            '_csrf' => self::CSRF,
            'minimum_log_level' => 'chatty',
        ]));

        self::assertStringContainsString('Invalid log level: chatty', $response->getBody());
        self::assertSame([], $this->written);
    }

    /**
     * A configured directory that does not exist stops every task at boot, not just the
     * ones that use it. So the save refuses rather than storing a path that will break
     * the next launch.
     */
    public function testADirectoryThatDoesNotExistIsRefusedWithASuggestion(): void
    {
        $response = $this->controller->saveBackupsPage(new Request('POST', '/settings/backups/save', body: [
            '_csrf' => self::CSRF,
            'db_backup_dir' => sys_get_temp_dir() . '/definitely-not-here-' . uniqid('', true),
        ]));

        self::assertStringContainsString('That folder does not exist', $response->getBody());
        self::assertStringContainsString('Create it', $response->getBody());
    }

    /** A directory on a share that gives no answer refuses the save at once, saying why. */
    public function testADirectoryOnASilentShareIsRefusedWithoutWaiting(): void
    {
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $this->rebuildController(\Tests\Support\Files\ProbeGuardFactory::silentShare('//nas/backups', $disk));

        $response = $this->controller->saveBackupsPage(new Request('POST', '/settings/backups/save', body: [
            '_csrf' => self::CSRF,
            'db_backup_dir' => '//nas/backups/tabularr',
        ]));

        self::assertStringContainsString('The drive that holds //nas/backups/tabularr is not answering', $response->getBody());
        self::assertSame(['//nas/backups'], $disk->asked, 'The share is asked from a child, never in this process.');
    }

    /** A Library List Folder inside a library is refused, because a scan would list the exports. */
    public function testALibraryListFolderInsideALibraryIsRefused(): void
    {
        $library = $this->createTemporaryDirectory('settings-library-list-library');
        mkdir($library . '/lists');
        $this->rebuildController(null, [$library]);

        $response = $this->controller->saveBackupsPage(new Request('POST', '/settings/backups/save', body: [
            '_csrf' => self::CSRF,
            'library_list_dir' => $library . '/lists',
        ]));

        self::assertStringContainsString('The Library List Folder is inside a library', $response->getBody());
    }

    public function testADirectoryThatExistsPassesTheGuard(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('settings-pages-dir');

        $response = $this->controller->saveBackupsPage(new Request('POST', '/settings/backups/save', body: [
            '_csrf' => self::CSRF,
            'db_backup_dir' => $this->tempDir,
        ]));

        // `db_backup_dir` is a config.json key and this suite has no config file, so the
        // write itself fails afterwards. What is being pinned is that it got that far:
        // the folder check passed rather than refusing a directory that exists.
        self::assertStringNotContainsString('does not exist', $response->getBody());
    }

    /** An empty directory setting means "use the default", which always exists. */
    public function testClearingADirectorySettingIsNotTreatedAsAMissingFolder(): void
    {
        $response = $this->controller->saveBackupsPage(new Request('POST', '/settings/backups/save', body: [
            '_csrf' => self::CSRF,
            'db_backup_dir' => '',
        ]));

        self::assertStringNotContainsString('does not exist', $response->getBody());
    }

    /** Custom Directory with no folder leaves every task that writes a file nowhere to write. */
    public function testTheTasksSaveRefusesCustomDirectoryWithNoTempDirectory(): void
    {
        $response = $this->controller->saveTaskConfigPage(new Request('POST', '/settings/task-config/save', body: [
            '_csrf' => self::CSRF,
            'temp_placement' => 'custom',
            'temp_dir' => '  ',
        ]));

        self::assertStringContainsString('Custom Folder needs a Temp Folder', strip_tags($response->getBody()));
        self::assertSame([], $this->written);
    }

    /** Beside the File needs no folder, so a blank Temp Directory passes the check. */
    public function testTheTasksSaveLetsBesideTheFileKeepABlankTempDirectory(): void
    {
        $response = $this->controller->saveTaskConfigPage(new Request('POST', '/settings/task-config/save', body: [
            '_csrf' => self::CSRF,
            'temp_placement' => 'beside',
            'temp_dir' => '',
        ]));

        self::assertStringNotContainsString('needs a Temp Folder', $response->getBody());
    }

    /**
     * The single-key route writes no config.json key. Each one belongs to the page that validates
     * it, and a hand-edited one to no page at all, so this is how a web login is kept from the
     * script task master switch, the update feed and the login settings.
     */
    #[DataProvider('fileBackedKeys')]
    public function testTheGenericSaveRefusesEveryConfigJsonKey(string $key): void
    {
        $response = $this->controller->save(new Request('POST', '/settings/save', body: [
            '_csrf' => self::CSRF,
            'key'   => $key,
            'value' => '1',
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame([], $this->written);
    }

    /** @return iterable<string, array{string}> */
    public static function fileBackedKeys(): iterable
    {
        foreach (SettingsRegistry::fileBackedKeys() as $key) {
            yield $key => [$key];
        }
    }

    /** A settings directory never lands in the tasks folder, where a file it writes would be listed. */
    public function testADirectoryInTheTasksFolderIsRefused(): void
    {
        $response = $this->controller->saveBackupsPage(new Request('POST', '/settings/backups/save', body: [
            '_csrf' => self::CSRF,
            'db_backup_dir' => AppDataRoot::tasksDir(),
        ]));

        self::assertStringContainsString('only a person at the server may change it', $response->getBody());
        self::assertSame([], $this->written);
    }

    /** A web save names no program the app's account could have written, wherever it sits. */
    public function testAToolPathToAPlantedProgramIsRefused(): void
    {
        $planted = $this->createTemporaryDirectory('planted-tool') . '/ffmpeg' . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
        file_put_contents($planted, "#!/bin/sh\n");
        chmod($planted, 0o755);

        $response = $this->controller->saveToolsPage(new Request('POST', '/settings/tools/save', body: [
            '_csrf' => self::CSRF,
            'tools.ffmpeg_path' => $planted,
        ]));

        self::assertStringContainsString('will not start', $response->getBody());
        self::assertSame([], $this->written);
    }

    /** A value nobody changed is not asked, or a stale tool path would block the page's other fields. */
    public function testAToolPathTheSaveDoesNotChangeIsNotAsked(): void
    {
        $response = $this->controller->saveToolsPage(new Request('POST', '/settings/tools/save', body: [
            '_csrf' => self::CSRF,
            'tools.ffmpeg_path' => '',
            'tools.mkvmerge_path' => '',
        ]));

        self::assertStringNotContainsString('will not start', $response->getBody());
    }

    /** A path to no file is left for the field's own status line, and nothing can start it. */
    public function testAToolPathToNoFileIsSaved(): void
    {
        $response = $this->controller->saveToolsPage(new Request('POST', '/settings/tools/save', body: [
            '_csrf' => self::CSRF,
            'tools.ffmpeg_path' => $this->createTemporaryDirectory('no-tool') . '/ffmpeg',
        ]));

        self::assertStringNotContainsString('will not start', $response->getBody());
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function badVersionTagFields(): iterable
    {
        yield 'prefix with punctuation' => [['tasks.version_tag.prefix' => 'v-1'], 'Version tag prefix'];
        yield 'prefix with a digit' => [['tasks.version_tag.prefix' => 'MB2'], 'Version tag prefix'];
        yield 'prefix too long' => [['tasks.version_tag.prefix' => 'abcdefghij'], 'Version tag prefix'];
        yield 'empty prefix' => [['tasks.version_tag.prefix' => ''], 'Version tag prefix'];
        yield 'unknown wrap' => [['tasks.version_tag.wrap' => 'curly'], 'Version tag wrap'];
        yield 'unknown placement' => [['tasks.version_tag.placement' => 'sideways'], 'Version tag placement'];
    }

    /**
     * The version tag is written into real filenames, so a prefix with punctuation or an
     * unrecognized wrap has to be refused at the form rather than discovered by a rename.
     *
     * @param array<string, string> $body
     */
    #[DataProvider('badVersionTagFields')]
    public function testAnUnusableVersionTagFieldIsRefused(array $body, string $expected): void
    {
        $response = $this->controller->saveFileNamingPage(
            new Request('POST', '/settings/file-naming/save', body: ['_csrf' => self::CSRF] + $body),
        );

        self::assertStringContainsString('inline-status--error', $response->getBody());
        self::assertStringContainsString($expected, $response->getBody());
        self::assertSame([], $this->written);
    }

    public function testAValidVersionTagPrefixIsAcceptedAndCarriesTheOutOfBandWarning(): void
    {
        $response = $this->controller->saveFileNamingPage(new Request('POST', '/settings/file-naming/save', body: [
            '_csrf' => self::CSRF,
            'tasks.version_tag.prefix' => 'MB',
        ]));

        self::assertStringContainsString('Settings saved.', $response->getBody());
        self::assertStringContainsString('OOB-WARNING', $response->getBody());
    }

    /** Only the File Naming page pays for the version-tag warning refresh. */
    public function testAnotherPagesSaveDoesNotCarryTheVersionTagWarning(): void
    {
        $response = $this->controller->saveLogsPage(new Request('POST', '/settings/logs/save', body: [
            '_csrf' => self::CSRF,
            'logging.retention_days' => '30',
        ]));

        self::assertStringContainsString('Settings saved.', $response->getBody());
        self::assertStringNotContainsString('OOB-WARNING', $response->getBody());
    }

    /**
     * A Web Workers save says at once what the running server keeps until it restarts, from the
     * number it was started with and the number config.json holds after the write.
     */
    public function testAWebWorkersSaveSaysWhatTheRunningServerKeepsUntilItRestarts(): void
    {
        file_put_contents($this->configPath(), "{
    \"global_config\": {
        \"server.worker_count\": 2,
        \"server.php_threads\": 4
    }
}
");
        $_SERVER[StartedWebServerSize::WORKERS_VARIABLE] = '2';
        $_SERVER[StartedWebServerSize::THREADS_VARIABLE] = '4';
        try {
            $this->controller->saveGeneralPage(new Request('POST', '/settings/general/save', body: [
                '_csrf' => self::CSRF,
                'server.worker_count' => '16',
            ]));
        } finally {
            unset($_SERVER[StartedWebServerSize::WORKERS_VARIABLE], $_SERVER[StartedWebServerSize::THREADS_VARIABLE]);
        }

        self::assertSame([
            'web-server-workers-running' => ['Tabularr is running 2 web workers now, and runs 16 after it restarts.', true],
            'web-server-threads-running' => [null, true],
        ], $this->runningSentences());
    }

    /** A save of another General setting leaves the sentences as the page shows them. */
    public function testAGeneralSaveOfAnotherSettingSendsNoRunningSentence(): void
    {
        $_SERVER[StartedWebServerSize::WORKERS_VARIABLE] = '2';
        try {
            $this->controller->saveGeneralPage(new Request('POST', '/settings/general/save', body: [
                '_csrf' => self::CSRF,
                'general.theme' => 'dark',
            ]));
        } finally {
            unset($_SERVER[StartedWebServerSize::WORKERS_VARIABLE]);
        }

        self::assertSame([], $this->runningSentences());
    }

    /** @return array<string, array{mixed, mixed}> Each rendered running sentence by its element id, with whether it went out of band. */
    private function runningSentences(): array
    {
        $sentences = [];
        foreach ($this->rendered as $render) {
            $id = $render['data']['runningId'] ?? null;
            if ($render['template'] === 'partials/settings/general/web-server-running.php' && is_string($id)) {
                $sentences[$id] = [$render['data']['sentence'] ?? null, $render['data']['oob'] ?? null];
            }
        }

        return $sentences;
    }

    public function testAFailedWriteIsReportedInsteadOfClaimingSuccess(): void
    {
        $this->upsertResult = Result::databaseFailure('database is locked');

        $response = $this->controller->saveLogsPage(new Request('POST', '/settings/logs/save', body: [
            '_csrf' => self::CSRF,
            'logging.retention_days' => '30',
        ]));

        self::assertStringContainsString('inline-status--error', $response->getBody());
        self::assertStringContainsString(ReaderMessage::DATABASE_BUSY, $response->getBody());
    }

    public function testTheMediaTableSaveWritesOnlyWhatWasPostedAndBoundsItsIntegers(): void
    {
        $this->controller->saveMediaTablePage(new Request('POST', '/settings/media-table/save', body: [
            '_csrf' => self::CSRF,
            'ui.bulk_rename_confirm_threshold' => '250',
        ]));

        self::assertSame(
            [['key' => 'ui.bulk_rename_confirm_threshold', 'value' => '250']],
            $this->written,
        );
    }

    public function testTheMediaTableSaveRefusesAnOutOfBoundsCount(): void
    {
        $response = $this->controller->saveMediaTablePage(new Request('POST', '/settings/media-table/save', body: [
            '_csrf' => self::CSRF,
            'ui.bulk_rename_confirm_threshold' => '999999',
        ]));

        self::assertStringContainsString('inline-status--error', $response->getBody());
        self::assertStringContainsString('Bulk Rename Confirmation Threshold must be', $response->getBody());
        self::assertSame([], $this->written);
    }

    /**
     * A settings tab left open sends only the setting edited in it, so a key saved elsewhere
     * since that tab loaded keeps its newer value. The generic single-key save stands in for
     * the other writer.
     */
    public function testAPageSaveLeavesAnUntouchedSettingWithTheValueSavedElsewhere(): void
    {
        $this->controller->save(new Request('POST', '/settings/save', body: [
            '_csrf' => self::CSRF,
            'key'   => 'ui.table_auto_expand_columns',
            'value' => '0',
        ]));

        $this->controller->saveMediaTablePage(new Request('POST', '/settings/media-table/save', body: [
            '_csrf'                            => self::CSRF,
            'ui.bulk_rename_confirm_threshold' => '300',
        ]));

        self::assertSame(
            [
                ['key' => 'ui.table_auto_expand_columns', 'value' => '0'],
                ['key' => 'ui.bulk_rename_confirm_threshold', 'value' => '300'],
            ],
            $this->written,
        );
    }

    public function testAPageSaveWritesTheSettingThatChanged(): void
    {
        $response = $this->controller->saveMediaTablePage(new Request('POST', '/settings/media-table/save', body: [
            '_csrf'                         => self::CSRF,
            'ui.tree_double_click_navigate' => '0',
        ]));

        self::assertStringContainsString('inline-status--success', $response->getBody());
        self::assertSame(
            [['key' => 'ui.tree_double_click_navigate', 'value' => '0']],
            $this->written,
        );
    }

    /** An advanced row is hidden by CSS alone, so a change to it arrives and is written. */
    public function testAPageSaveWritesAChangedAdvancedSetting(): void
    {
        self::assertTrue(SettingsRegistry::isAdvanced('ui.table_pinned_columns'), 'fixture precondition');

        $this->controller->saveMediaTablePage(new Request('POST', '/settings/media-table/save', body: [
            '_csrf'                   => self::CSRF,
            'ui.table_pinned_columns' => '0',
        ]));

        self::assertSame(
            [['key' => 'ui.table_pinned_columns', 'value' => '0']],
            $this->written,
        );
    }

    /**
     * Reset sends every setting on the page, including one already at its default, and the
     * save writes each of them to its own store.
     */
    public function testAResetPageSaveWritesEverySettingItReset(): void
    {
        $page = SettingsPage::MediaTable;
        $body = ['_csrf' => self::CSRF];
        $databaseKeys = [];
        $fileKeys = [];
        foreach ($page->keys() as $key) {
            $body[$key] = SettingsRegistry::defaultFor($key);
            if ((SettingsRegistry::definitions()[$key]['store'] ?? '') === 'file') {
                $fileKeys[] = $key;
            } else {
                $databaseKeys[] = $key;
            }
        }
        self::assertNotSame([], $fileKeys, 'fixture precondition: the page owns a config.json key');
        file_put_contents($this->configPath(), '{"global_config": {}}');

        $response = $this->controller->saveMediaTablePage(new Request('POST', '/settings/media-table/save', body: $body));

        self::assertStringContainsString('inline-status--success', $response->getBody());
        self::assertSame($databaseKeys, array_column($this->written, 'key'));
        $document = json_decode((string) file_get_contents($this->configPath()), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertIsArray($document['global_config'] ?? null);
        foreach ($fileKeys as $key) {
            self::assertArrayHasKey($key, $document['global_config'], $key . ' reaches config.json');
        }
    }

    /**
     * "Automatic" is checked before the bounds, never against them: running the sentinel
     * through the integer filter would reject the app's own default with "must be a valid
     * integer". `library_cache_size_mb` lives in config.json, so the write fails after
     * that in this suite. The point is that it got past the bound check at all, which a
     * rejected sentinel never does.
     */
    public function testTheDatabaseSaveAcceptsTheAutomaticSentinelWithoutBoundsChecking(): void
    {
        $accepted = $this->controller->saveDatabasePage(new Request('POST', '/settings/database/save', body: [
            '_csrf' => self::CSRF,
            'library_cache_size_mb' => 'auto',
        ]))->getBody();
        $rejected = $this->controller->saveDatabasePage(new Request('POST', '/settings/database/save', body: [
            '_csrf' => self::CSRF,
            'library_cache_size_mb' => 'plenty',
        ]))->getBody();

        self::assertStringNotContainsString('must be a whole number', $accepted);
        self::assertStringContainsString('must be a whole number', $rejected);
    }

    public function testTheTaskSaveRefusesAnUnknownTaskLogLevel(): void
    {
        $response = $this->controller->saveTaskConfigPage(new Request('POST', '/settings/tasks/save', body: [
            '_csrf' => self::CSRF,
            'task_log_level' => 'chatty',
        ]));

        self::assertStringContainsString('Invalid log level: chatty', $response->getBody());
        self::assertSame([], $this->written);
    }

    public function testTheTaskSaveRefusesAnInvalidEncoderPrefix(): void
    {
        $response = $this->controller->saveTaskConfigPage(new Request('POST', '/settings/tasks/save', body: [
            '_csrf' => self::CSRF,
            'tasks.file_use.encoder_sibling_prefix' => '../',
        ]));

        self::assertStringContainsString('one valid filename character', $response->getBody());
        self::assertSame([], $this->written);
    }

    public function testTheTaskSaveAcceptsAnEncoderPrefix(): void
    {
        $response = $this->controller->saveTaskConfigPage(new Request('POST', '/settings/tasks/save', body: [
            '_csrf' => self::CSRF,
            'tasks.file_use.encoder_sibling_prefix' => '_',
        ]));

        self::assertStringContainsString('Settings saved.', $response->getBody());
        self::assertSame('_', $this->written[0]['value']);
    }

    /** Safety stands on General, so General stores Finished Output and refuses a value no choice has. */
    public function testTheGeneralSaveStoresAKnownFinishedOutputOnly(): void
    {
        $save = fn(string $value): string => strip_tags($this->controller->saveGeneralPage(new Request('POST', '/settings/general/save', body: [
            '_csrf' => self::CSRF,
            'tasks.default_finished_output' => $value,
        ]))->getBody());

        self::assertStringContainsString('Finished Output is not a recognized option.', $save('sometimes'));
        self::assertSame([], $this->written);
        self::assertStringContainsString('Settings saved.', $save('always-wait'));
        self::assertSame(['tasks.default_finished_output', 'always-wait'], [$this->written[0]['key'], $this->written[0]['value']]);
    }

    public function testTheTaskSaveStoresAKnownDismissAction(): void
    {
        $response = $this->controller->saveTaskConfigPage(new Request('POST', '/settings/tasks/save', body: [
            '_csrf' => self::CSRF,
            'tasks.health_dismiss_review' => 'review',
        ]));

        self::assertStringContainsString('Settings saved.', $response->getBody());
        self::assertSame('review', $this->written[0]['value']);
    }

    public function testTheScanningSaveRefusesASpeechCheckOptionTheMenuDoesNotOffer(): void
    {
        $response = $this->controller->saveScanningPage(new Request('POST', '/settings/scanning/save', body: [
            '_csrf' => self::CSRF,
            'speech_sync.new_subtitles' => 'sometimes',
        ]));

        self::assertStringContainsString('Check New Subtitles Against the Audio is not a recognized option.', strip_tags($response->getBody()));
        self::assertSame([], $this->written);
    }

    public function testTheScanningSaveStoresASpeechCheckOption(): void
    {
        $response = $this->controller->saveScanningPage(new Request('POST', '/settings/scanning/save', body: [
            '_csrf' => self::CSRF,
            'speech_sync.new_subtitles' => 'asked',
        ]));

        self::assertStringContainsString('Settings saved.', $response->getBody());
        self::assertSame('asked', $this->written[0]['value']);
    }

    public function testTheTaskSaveRefusesAnUnknownDismissAction(): void
    {
        $response = $this->controller->saveTaskConfigPage(new Request('POST', '/settings/tasks/save', body: [
            '_csrf' => self::CSRF,
            'tasks.health_dismiss_review' => 'always',
        ]));

        self::assertStringContainsString('Dismiss Action is not a recognized option.', strip_tags($response->getBody()));
        self::assertSame([], $this->written);
    }

    /**
     * The level is lower-cased and trimmed before it is recognized, so a select that posts
     * "DEBUG" is not refused as unknown. (`task_log_level` is a config.json key, so the
     * write itself fails here; what is pinned is that it was accepted.)
     */
    public function testTheTaskSaveNormalizesAKnownLogLevelBeforeRecognizingIt(): void
    {
        $response = $this->controller->saveTaskConfigPage(new Request('POST', '/settings/tasks/save', body: [
            '_csrf' => self::CSRF,
            'task_log_level' => '  DEBUG  ',
        ]));

        self::assertStringNotContainsString('Invalid log level', $response->getBody());
    }

    /**
     * An unclosed bracket is refused while the user is still looking at the field rather
     * than being discovered mid-scan hours later. The scan itself stays failure-safe
     * either way, but that backstop is for a hand-edited row, not for how anyone should
     * learn they mistyped a glob.
     */
    public function testTheScanningSaveRefusesAnUnusableExclusionPattern(): void
    {
        $response = $this->controller->saveScanningPage(new Request('POST', '/settings/scanning/save', body: [
            '_csrf' => self::CSRF,
            'library.exclude.ignore_patterns' => '[unclosed',
        ]));

        self::assertStringContainsString('inline-status--error', $response->getBody());
        self::assertSame([], $this->written);
    }

    public function testTheScanningSaveAcceptsAWellFormedPattern(): void
    {
        $this->controller->saveScanningPage(new Request('POST', '/settings/scanning/save', body: [
            '_csrf' => self::CSRF,
            'library.exclude.ignore_patterns' => '*.partial',
        ]));

        self::assertSame(['library.exclude.ignore_patterns'], array_column($this->written, 'key'));
    }

    /**
     * A `@group` that names nothing matters most in an "Only These Extensions" field,
     * where an unknown group resolves to an EMPTY only-list. The rule reads as configured
     * and narrows nothing at all.
     */
    public function testTheScanningSaveRefusesAnExtensionGroupThatNamesNothing(): void
    {
        $response = $this->controller->saveScanningPage(new Request('POST', '/settings/scanning/save', body: [
            '_csrf' => self::CSRF,
            'library.index.only_extensions' => '@no-such-group',
        ]));

        self::assertStringContainsString('inline-status--error', $response->getBody());
        self::assertSame([], $this->written);
    }

    /**
     * List New Subtitles is a switch on the Scanning page, which saves the whole page at once,
     * so the page save tells every open top bar and the tab that saved when the switch moved.
     */
    public function testAScanningSaveThatTurnsListNewSubtitlesOffRefreshesEveryTopBar(): void
    {
        $response = $this->controller->saveScanningPage(new Request('POST', '/settings/scanning/save', body: [
            '_csrf' => self::CSRF,
            'new_subtitles.enabled' => '0',
        ]));

        self::assertStringNotContainsString('inline-status--error', $response->getBody());
        self::assertSame([\App\Realtime\Mercure\MercureEvents::TOPBAR_PAGES_CHANGED], $this->published);
        self::assertSame(\App\Web\Services\TopbarPagesNotifier::EVENT, $response->getHeaders()['HX-Trigger'] ?? '');
    }

    public function testAScanningSaveThatLeavesTheSwitchesAloneRefreshesNoTopBar(): void
    {
        $response = $this->controller->saveScanningPage(new Request('POST', '/settings/scanning/save', body: [
            '_csrf' => self::CSRF,
            'library.exclude.ignore_patterns' => '*.partial',
        ]));

        self::assertSame([], $this->published);
        self::assertArrayNotHasKey('HX-Trigger', $response->getHeaders());
    }

    /**
     * The Metadata page's Save writes its settings and a new order in one request, and queues
     * Rebuild Title Metadata once, because an order changed.
     */
    public function testTheMetadataSaveStoresTheSettingsAndANewOrderTogether(): void
    {
        $saved = [];
        $launched = 0;
        $this->metadataPrecedence = $this->precedenceThatStores($saved, ['servarr', 'plex'], ['plex', 'servarr']);
        $this->metadataLauncher = $this->launcherCounting($launched);
        $this->rebuildController();

        $html = $this->controller->saveMetadataPage(new Request('POST', '/settings/metadata/save', body: [
            '_csrf' => self::CSRF,
            'metadata.provider_language' => 'de-DE',
            'precedence' => 'plex,servarr',
        ]))->getBody();

        self::assertStringContainsString('inline-status--success', $html);
        self::assertStringContainsString('Settings saved. Rebuild Title Metadata is queued and applies it to every title.', strip_tags($html));
        self::assertSame([['key' => 'metadata.provider_language', 'value' => 'de-DE']], $this->written);
        self::assertSame([['main', ['plex', 'servarr']]], $saved);
        self::assertSame(1, $launched);
    }

    /** A save of settings that touch no order and not the titles queues no rebuild. */
    public function testTheMetadataSaveQueuesNoRebuildWhenNoOrderChanged(): void
    {
        $launched = 0;
        $this->metadataLauncher = $this->launcherCounting($launched);
        $this->rebuildController();

        $html = $this->controller->saveMetadataPage(new Request('POST', '/settings/metadata/save', body: [
            '_csrf' => self::CSRF,
            'metadata.certification_country' => 'DE',
            'episode_guard.not_matched' => '0',
        ]))->getBody();

        self::assertStringContainsString('Settings saved.', $html);
        self::assertStringNotContainsString('Rebuild Title Metadata', $html);
        self::assertSame(['metadata.certification_country', 'episode_guard.not_matched'], array_column($this->written, 'key'));
        self::assertSame(0, $launched);
    }

    /** An order the store already holds is no change, so it queues nothing. */
    public function testAnOrderTheStoreAlreadyHoldsQueuesNoRebuild(): void
    {
        $saved = [];
        $launched = 0;
        $this->metadataPrecedence = $this->precedenceThatStores($saved, ['servarr', 'plex'], ['servarr', 'plex']);
        $this->metadataLauncher = $this->launcherCounting($launched);
        $this->rebuildController();

        $html = $this->controller->saveMetadataPage(new Request('POST', '/settings/metadata/save', body: ['_csrf' => self::CSRF, 'precedence' => 'servarr,plex']))->getBody();

        self::assertStringNotContainsString('Rebuild Title Metadata', $html);
        self::assertSame(0, $launched);
    }

    /** The main order and two field orders in one Save queue the rebuild once, not three times. */
    public function testTheRebuildIsQueuedOncePerSave(): void
    {
        $saved = [];
        $launched = 0;
        $this->metadataPrecedence = $this->precedenceThatStores($saved, ['servarr', 'plex'], ['plex', 'servarr']);
        $this->metadataLauncher = $this->launcherCounting($launched);
        $this->rebuildController();

        $this->controller->saveMetadataPage(new Request('POST', '/settings/metadata/save', body: [
            '_csrf' => self::CSRF,
            'precedence' => 'plex,servarr',
            'field_order' => ['original_language' => 'themoviedb,servarr,-,plex', 'release_date' => ''],
        ]));

        self::assertSame([
            ['main', ['plex', 'servarr']],
            ['field', 'original_language', ['themoviedb', 'servarr'], ['plex']],
            ['reset', 'release_date'],
        ], $saved, 'Metadata Priority is stored first, because a field order equal to it is dropped.');
        self::assertSame(1, $launched);
    }

    /** Use Original Title renames the merged titles, so a saved change to it queues the rebuild too. */
    public function testAChangeToUseOriginalTitleQueuesTheRebuild(): void
    {
        $launched = 0;
        $this->metadataLauncher = $this->launcherCounting($launched);
        $this->rebuildController();

        $this->controller->saveMetadataPage(new Request('POST', '/settings/metadata/save', body: ['_csrf' => self::CSRF, 'metadata.use_original_title' => '1']));

        self::assertSame(1, $launched);
    }

    /**
     * A change of Specials Shown as Another Episode judges the series with specials again in the
     * background, so the setting does what it says without waiting for the next scan, and a save
     * that leaves it as it was judges nothing.
     */
    public function testAChangeToJudgingSpecialsJudgesTheirSeriesAgain(): void
    {
        $judged = 0;
        $this->metadataLauncher = self::createStub(RebuildTitleMetadataTaskLauncher::class);
        $this->metadataLauncher->method('launchForSpecialsJudgedAgain')->willReturnCallback(static function () use (&$judged): Result {
            $judged++;

            return Result::successWithArray(['job_id' => 7, 'status' => 'queued']);
        });
        $this->rebuildController();

        $html = $this->controller->saveMetadataPage(new Request('POST', '/settings/metadata/save', body: ['_csrf' => self::CSRF, EpisodeGuard::SPECIALS_SETTING => '1']))->getBody();
        self::assertSame(1, $judged);
        self::assertStringContainsString('Tabularr checks the specials of each series again in the background.', $html);

        $this->controller->saveMetadataPage(new Request('POST', '/settings/metadata/save', body: ['_csrf' => self::CSRF, 'metadata.use_original_title' => '0']));
        self::assertSame(1, $judged);
    }

    /** The settings are saved either way, so a refused rebuild is said rather than called queued. */
    public function testTheMetadataSaveSaysWhenTheRebuildWasRefused(): void
    {
        $saved = [];
        $this->metadataPrecedence = $this->precedenceThatStores($saved, ['servarr', 'plex'], ['plex', 'servarr']);
        $this->metadataLauncher = self::createStub(RebuildTitleMetadataTaskLauncher::class);
        $this->metadataLauncher->method('launch')->willReturn(Result::commandFailure('The queue is closed.'));
        $this->rebuildController();

        $html = $this->controller->saveMetadataPage(new Request('POST', '/x', body: ['_csrf' => self::CSRF, 'precedence' => 'plex,servarr']))->getBody();

        self::assertStringContainsString('Settings saved. Rebuild Title Metadata could not be queued, so titles keep their values for now. The queue is closed.', strip_tags($html));
    }

    /** A field that would use no source is refused before anything is written, the settings included. */
    public function testAFieldThatWouldUseNoSourceIsRefusedBeforeAnythingIsStored(): void
    {
        $saved = [];
        $this->metadataPrecedence = $this->precedenceThatStores($saved, [], []);
        $this->rebuildController();

        $html = $this->controller->saveMetadataPage(new Request('POST', '/x', body: [
            '_csrf' => self::CSRF,
            'metadata.provider_language' => 'de-DE',
            'field_order' => ['collection' => '-,plex'],
        ]))->getBody();

        self::assertStringContainsString('inline-status--error', $html);
        self::assertStringContainsString('Collection needs at least one source above Not Used.', $html);
        self::assertSame([], $this->written);
        self::assertSame([], $saved);
    }

    public function testAnUnknownFieldIsRefused(): void
    {
        $html = $this->controller->saveMetadataPage(new Request('POST', '/x', body: ['_csrf' => self::CSRF, 'field_order' => ['nope' => 'servarr']]))->getBody();

        self::assertStringContainsString('No metadata field is called nope.', $html);
        self::assertSame([], $this->written);
    }

    public function testAFailedOrderSaveIsAnErrorStrip(): void
    {
        $this->metadataPrecedence->method('save')->willReturn(Result::databaseFailure('locked'));
        $this->rebuildController();

        $html = $this->controller->saveMetadataPage(new Request('POST', '/x', body: ['_csrf' => self::CSRF, 'precedence' => 'servarr']))->getBody();

        self::assertStringContainsString('inline-status--error', $html);
        self::assertStringContainsString('Metadata Priority could not be saved.', strip_tags($html));
    }

    /**
     * A required provider decides what Metadata Matches asks about, so its saved change tells that
     * page in the tab that saved and, through Mercure, in every other open tab.
     */
    public function testARequiredProviderChangeTellsReviewMatches(): void
    {
        $response = $this->controller->saveMetadataPage(new Request('POST', '/x', body: ['_csrf' => self::CSRF, 'metadata.required_movie_providers' => 'both']));

        self::assertStringContainsString(ProviderMatchController::CHANGED_EVENT, $response->getHeaders()['HX-Trigger'] ?? '');
        self::assertContains(\App\Realtime\Mercure\MercureEvents::PROVIDER_MATCHES_CHANGED, $this->published);
    }

    /** @return iterable<string, array{string}> */
    public static function badPlexHosts(): iterable
    {
        yield 'no scheme' => ['192.168.1.10:7676'];
        yield 'a path' => ['http://192.168.1.10:7676/tabularr'];
        yield 'another scheme' => ['ftp://192.168.1.10'];
    }

    /** Plex is given the saved address with the secret part after it, so an address it cannot use is refused. */
    #[DataProvider('badPlexHosts')]
    public function testTheMetadataSaveRefusesAPlexHostPlexCannotUse(string $host): void
    {
        file_put_contents($this->configPath(), '{"global_config": {}}');

        $html = $this->controller->saveMetadataPage(new Request('POST', '/x', body: ['_csrf' => self::CSRF, 'plex_provider.host' => $host]))->getBody();

        self::assertStringContainsString('inline-status--error', $html);
        self::assertStringContainsString('Address for Plex', $html);
        self::assertSame('{"global_config": {}}', file_get_contents($this->configPath()));
    }

    /** The host Plex reaches Tabularr at names this install, so it goes to config.json, and an empty one is allowed. */
    public function testTheMetadataSaveWritesThePlexHostToTheConfigFile(): void
    {
        file_put_contents($this->configPath(), '{"global_config": {}}');

        foreach (['http://192.168.1.10:7676/', ''] as $host) {
            $html = $this->controller->saveMetadataPage(new Request('POST', '/x', body: ['_csrf' => self::CSRF, 'plex_provider.host' => $host]))->getBody();

            self::assertStringContainsString('inline-status--success', $html, $host);
            $document = json_decode((string) file_get_contents($this->configPath()), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($document);
            self::assertIsArray($document['global_config'] ?? null);
            self::assertSame($host, $document['global_config']['plex_provider.host'] ?? null);
        }
    }

    /**
     * A precedence store that keeps each call in `$saved` and answers `$before` for the main order
     * until the first write and `$after` from then on.
     *
     * @param list<array<mixed>> $saved
     * @param list<string> $before
     * @param list<string> $after
     * @return Stub&MetadataSourcePrecedence
     */
    private function precedenceThatStores(array &$saved, array $before, array $after): MetadataSourcePrecedence
    {
        $precedence = self::createStub(MetadataSourcePrecedence::class);
        $precedence->method('resolveValues')->willReturnCallback(static function () use (&$saved, $before, $after): array {
            return $saved === [] ? $before : $after;
        });
        $precedence->method('resolveFieldValues')->willReturn([]);
        $precedence->method('resolveUnused')->willReturn([]);
        $precedence->method('save')->willReturnCallback(static function (array $order) use (&$saved): Result {
            $saved[] = ['main', self::sourceValues($order)];

            return Result::successWithBool(true);
        });
        $precedence->method('saveField')->willReturnCallback(static function (string $field, array $used, array $unused) use (&$saved): Result {
            $saved[] = ['field', $field, self::sourceValues($used), self::sourceValues($unused)];

            return Result::successWithBool(true);
        });
        $precedence->method('resetField')->willReturnCallback(static function (string $field) use (&$saved): Result {
            $saved[] = ['reset', $field];

            return Result::successWithBool(true);
        });

        return $precedence;
    }

    /**
     * The values of the sources a stub was given, in order.
     *
     * @param array<mixed> $sources
     * @return list<string>
     */
    private static function sourceValues(array $sources): array
    {
        return array_values(array_map(static fn(mixed $source): string => $source instanceof MetadataSource ? $source->value : '?', $sources));
    }

    /**
     * A Rebuild Title Metadata launcher that counts its launches in `$launched`.
     *
     * @return Stub&RebuildTitleMetadataTaskLauncher
     */
    private function launcherCounting(int &$launched): RebuildTitleMetadataTaskLauncher
    {
        $launcher = self::createStub(RebuildTitleMetadataTaskLauncher::class);
        $launcher->method('launch')->willReturnCallback(static function () use (&$launched): Result {
            $launched++;

            return Result::successWithArray(['job_id' => 7, 'status' => 'queued']);
        });

        return $launcher;
    }

    /**
     * Every page's save enforces the registry's min/max, because every page's save is the
     * same save.
     *
     * General is the row this test was written for. It never called the bound check at
     * all, so `memory.auto_release_idle_minutes` (declared 5-480) was stored at whatever
     * arrived. The browser's `min`/`max` attribute was the only guard on a route that is
     * reachable from the API and posted by the topbar memory widget. The other four rows
     * are here so the next hand-rolled copy of the loop cannot reintroduce the same gap on
     * a different page.
     *
     * The file-backed keys (`tasks.max_parallel_workers` is db, `library_cache_size_mb` and
     * the rest vary) all fail their WRITE in this suite, which is exactly why the assertion
     * is on the refusal text: a bound that was never checked answers "Settings saved.", and
     * one that was answers by naming the key and the limit.
     *
     * @param non-empty-string $method
     */
    #[DataProvider('outOfBoundsPageSaves')]
    public function testEveryMigratedPageSaveEnforcesTheRegistryBound(
        string $method,
        string $key,
        string $value,
        string $expected,
    ): void {
        /** @var Response $response */
        $response = $this->controller->{$method}(new Request('POST', '/settings/x/save', body: [
            '_csrf' => self::CSRF,
            $key    => $value,
        ]));

        self::assertStringContainsString('inline-status--error', $response->getBody());
        self::assertStringContainsString((new \App\Web\Services\SettingsSearchIndex(__DIR__ . '/../../../../src/Web/Views'))->labelOf($key) . ' must be ' . $expected, $response->getBody());
        self::assertStringNotContainsString($key, $response->getBody());
        self::assertSame([], $this->written);
    }

    /**
     * One out-of-bounds int per page that was folded into the shared handler, each a key
     * that page really declares.
     *
     * @return \Generator<string, array{string, string, string, string}>
     */
    public static function outOfBoundsPageSaves(): \Generator
    {
        yield 'general' => ['saveGeneralPage', 'memory.auto_release_idle_minutes', '1', 'at least 5'];
        yield 'Media Table' => ['saveMediaTablePage', 'ui.bulk_rename_confirm_threshold', '999999', 'at most 10000'];
        yield 'tasks' => ['saveTaskConfigPage', 'tasks.max_parallel_workers', '99', 'at most 64'];
        yield 'database' => ['saveDatabasePage', 'library_cache_size_mb', '2', 'at least 8'];
        yield 'scanning' => ['saveScanningPage', 'library.watch_debounce_seconds', '999', 'at most 300'];
    }

    /** @return iterable<string, array{string}> */
    public static function badAppAddresses(): iterable
    {
        yield 'no scheme' => ['tabularr.example.test'];
        yield 'another scheme' => ['ftp://tabularr.example.test'];
        yield 'a query' => ['https://tabularr.example.test/?x=1'];
        yield 'credentials' => ['https://user:pw@tabularr.example.test'];
    }

    /** A notification link built on an address the browser cannot open would be dead, so the field refuses it. */
    #[DataProvider('badAppAddresses')]
    public function testTheGeneralSaveRefusesAnAppAddressNoLinkCanUse(string $address): void
    {
        $response = $this->controller->saveGeneralPage(new Request('POST', '/settings/general/save', body: [
            '_csrf' => self::CSRF,
            'server.app_address' => $address,
        ]));

        self::assertStringContainsString('inline-status--error', $response->getBody());
        self::assertStringContainsString('Tabularr Address', $response->getBody());
        self::assertSame([], $this->written);
    }

    public function testTheGeneralSaveLetsABlankOrHttpAppAddressThrough(): void
    {
        foreach (['', 'https://tabularr.example.test:8443/media/'] as $address) {
            $response = $this->controller->saveGeneralPage(new Request('POST', '/settings/general/save', body: [
                '_csrf' => self::CSRF,
                'server.app_address' => $address,
            ]));

            // `server.app_address` is a config.json key and this suite has no config file,
            // so the write itself fails afterwards. What is pinned is that the check passed.
            self::assertStringNotContainsString('Tabularr Address', $response->getBody(), $address);
        }
    }

    /** The in-range value the bound test's counterpart still stores. */
    public function testTheGeneralSaveStillStoresAnIdleMinutesValueInsideTheBound(): void
    {
        $response = $this->controller->saveGeneralPage(new Request('POST', '/settings/general/save', body: [
            '_csrf' => self::CSRF,
            'memory.auto_release_idle_minutes' => '45',
        ]));

        self::assertStringContainsString('Settings saved.', $response->getBody());
        self::assertSame(
            [['key' => 'memory.auto_release_idle_minutes', 'value' => '45']],
            $this->written,
        );
    }

    /**
     * The one thing the General save adds to the shared response for the theme: the theme
     * it stored, on an element HTMX swaps out of band, which `app/theme-switch` reads and
     * writes onto `<html>`.
     *
     * It sent a `<script>` that set the attribute itself, and that script ran on no install.
     * The Content Security Policy refuses an inline script in a swapped response, and no
     * nonce fixes it, because the one the policy names belongs to the document rather than
     * to the response that arrives later. The assertion is therefore on both halves: the
     * partial is rendered with the theme, and nothing in the response is a script.
     */
    public function testTheGeneralSavePublishesTheStoredThemeWithoutAScript(): void
    {
        $body = $this->controller->saveGeneralPage(new Request('POST', '/settings/general/save', body: [
            '_csrf' => self::CSRF,
            'general.theme' => 'dark',
        ]))->getBody();

        self::assertStringNotContainsString('<script', $body);
        self::assertSame(
            [['template' => 'partials/settings/general/applied-theme.php', 'data' => ['appliedTheme' => 'dark', 'oob' => true]]],
            array_values(array_filter(
                $this->rendered,
                static fn(array $call): bool => $call['template'] === 'partials/settings/general/applied-theme.php',
            )),
        );
    }

    /**
     * Turning Library Access to Read and Write probes every library root once, so Status is
     * current from that moment. Saving it as read only, or saving Read and Write again,
     * probes nothing.
     */
    public function testTurningLibraryAccessToReadAndWriteProbesEveryRootOnce(): void
    {
        file_put_contents($this->configPath(), '{"global_config": {}}');
        $this->rootWriteVerifier->expects(self::once())->method('verifyEveryRoot');
        $save = fn(string $value): Response => $this->controller->saveGeneralPage(new Request('POST', '/settings/general/save', body: [
            '_csrf' => self::CSRF,
            'library_read_only' => $value,
        ]));

        $save('1');
        $save('0');
        $save('0');
    }

    /**
     * A theme name the discovery does not know publishes nothing, so the page stays on the
     * theme it was served with rather than on one no stylesheet defines.
     */
    public function testTheGeneralSavePublishesNothingForAThemeTheDiscoveryRefuses(): void
    {
        $body = $this->controller->saveGeneralPage(new Request('POST', '/settings/general/save', body: [
            '_csrf' => self::CSRF,
            'general.theme' => 'not-a-theme',
        ]))->getBody();

        self::assertStringNotContainsString('<script', $body);
        self::assertSame([], array_values(array_filter(
            $this->rendered,
            static fn(array $call): bool => $call['template'] === 'partials/settings/general/applied-theme.php',
        )));
    }

    /**
     * `POST /settings/save` is the endpoint behind the controls that have no page form.
     * the Show-advanced switch and the Schedules startup toggle. It accepted ANY key and
     * stored it under whatever `value_type`/`category` the client posted, which made it a
     * way to write arbitrary rows into `app_settings` under a type nothing reads back.
     */
    public function testTheGenericSaveRefusesAKeyTheRegistryDoesNotDeclare(): void
    {
        $response = $this->controller->save(new Request('POST', '/settings/save', body: [
            '_csrf'      => self::CSRF,
            'key'        => 'not.a.registered.key',
            'value'      => 'anything',
            'value_type' => 'string',
            'category'   => 'general',
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('validation_error', $this->errorField($response, 'code'));
        self::assertSame([], $this->written);
    }

    /**
     * The posted `value_type` and `category` are still accepted and ignored. The form
     * partial and the JS both send them. The registry supplies both when the row is read,
     * so the write stores the key and the value alone.
     */
    public function testTheGenericSaveIgnoresATypeAndCategoryInTheRequest(): void
    {
        $this->controller->save(new Request('POST', '/settings/save', body: [
            '_csrf'      => self::CSRF,
            'key'        => 'ui.show_advanced_settings',
            'value'      => '1',
            'value_type' => 'string',
            'category'   => 'nonsense',
        ]));

        self::assertSame(
            [['key' => 'ui.show_advanced_settings', 'value' => '1']],
            $this->written,
        );
    }

    /** The bounds every page form enforces now apply here too. */
    public function testTheGenericSaveEnforcesTheRegistryBound(): void
    {
        $response = $this->controller->save(new Request('POST', '/settings/save', body: [
            '_csrf' => self::CSRF,
            'key'   => 'ui.bulk_rename_confirm_threshold',
            'value' => '0',
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('at least 1', $this->errorField($response, 'message'));
        self::assertSame([], $this->written);
    }

    /**
     * Both live callers post a registered key, so hardening the endpoint changed nothing
     * for either: `settings-advanced.js` posts `ui.show_advanced_settings`, and the
     * Schedules page's startup partial posts `schedules.run_missed_on_startup`.
     */
    #[DataProvider('genericSaveCallerKeys')]
    public function testTheKeysTheLiveCallersPostAreStillAccepted(string $key, string $value): void
    {
        $response = $this->controller->save(new Request('POST', '/settings/save', body: [
            '_csrf' => self::CSRF,
            'key'   => $key,
            'value' => $value,
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([$key], array_column($this->written, 'key'));
    }

    /** @return \Generator<string, array{string, string}> */
    public static function genericSaveCallerKeys(): \Generator
    {
        yield 'show-advanced switch' => ['ui.show_advanced_settings', '1'];
        yield 'schedules startup toggle' => ['schedules.run_missed_on_startup', '0'];
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * One string field of an {@see \App\Web\Http\ApiResponder::error()} body. A response
     * that is not shaped that way is itself the failure, so the narrowing is assertions
     * rather than a cast.
     */
    private function errorField(Response $response, string $field): string
    {
        $error = $this->decode($response)['error'] ?? null;
        self::assertIsArray($error, 'The response should carry an error object.');

        $value = $error[$field] ?? null;
        self::assertIsString($value, sprintf('The error should carry a string "%s".', $field));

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
