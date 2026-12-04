<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\SettingsStoreReader;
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
use App\Web\Security\CsrfService;
use App\Web\Services\ThemeDiscovery;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\StubConnectionRegistry;

/**
 * `/settings/developer` and its JSON twin `/ui/settings` exist only on an install
 * whose config.json says `development_mode`.
 *
 * Hiding the sidebar link is not the gate. The route is registered unconditionally
 * (so {@see \Tests\Unit\Web\Security\RouteAuthCoverageTest} keeps seeing it, and it
 * stays behind AuthGuard like every other route), and the handler itself decides
 * whether the feature exists here. These pin the three things that can go wrong:
 * the flag is read from the RIGHT store, the gate runs BEFORE the work, and both
 * response shapes are a clean 404 rather than a half-rendered page.
 */
#[AllowMockObjectsWithoutExpectations]
final class SettingsControllerDeveloperGateTest extends TestCase
{
    private AppSettingsRepository&MockObject $appSettingsRepository;
    private Config&MockObject $config;
    private SettingsController $controller;

    protected function setUp(): void
    {
        $this->appSettingsRepository = $this->createMock(AppSettingsRepository::class);
        $this->appSettingsRepository->method('getByKey')->willReturn(Result::successWithArray([]));
        $this->config = $this->createMock(Config::class);

        $resultHandler = self::createStub(ResultHandler::class);
        $resultHandler->method('log')->willReturnArgument(0);

        $viewRenderer = self::createStub(ViewRenderer::class);
        $viewRenderer->method('render')->willReturn('<html></html>');

        $this->controller = new SettingsController(
            $this->appSettingsRepository,
            self::createStub(UiPresetRepository::class),
            $viewRenderer,
            $resultHandler,
            self::createStub(CsrfService::class),
            $this->silentLogger($this->config),
            new ThemeDiscovery(),
            self::createStub(LibraryRepository::class),
            new MercureSettings('', null, null, false),
            $this->config,
            new SettingsStoreReader(
                $this->appSettingsRepository,
                new ConfigDocumentLoader(),
                $this->config,
                $resultHandler,
            ),
            // The real service over an empty connection set: it is final by design, and
            // neither suite renders the page that reads it.
            StubConnectionRegistry::empty()->providers(),
            new AutomaticSettings(),
            $this->versionTagPresenter(),
            new \App\Tasks\Execution\TaskRegistry(),
            new \App\Backup\LibraryList\LibraryListFolder($this->config, \Tests\Support\LibraryPathGuardFactory::empty()),
            $this->libraryHistory(),
            new \App\Core\Utils\DateFormatterFactory($this->config, new \App\Config\Automatic\AutomaticSettings()),
            (new \ReflectionClass(\App\Web\Security\CurrentPasswordCheck::class))->newInstanceWithoutConstructor(),
            new \App\Web\Services\RestoreReportDialog(
                self::createStub(\App\Backup\RestoreReportService::class),
                new \App\Core\Utils\ByteFormatter(),
                self::createStub(\App\Web\Services\HeldLibrariesAnswers::class),
                self::createStub(ViewRenderer::class),
            ),
            self::createStub(\App\Library\Files\MediaFileScopeRepository::class),
            self::createStub(\App\MediaProcessing\Subtitles\Checks\SubtitleChecks::class),
            new \App\Web\ValueCatalogs\LanguageCatalog(new \App\Core\Utils\LanguageUtils()),
            new \App\Updates\UpdateSettings(self::createStub(\App\Config\Config::class)),
            new \App\MediaServer\WatchHistory\WatchHistoryReach(new \App\MediaServer\WatchHistory\MediaServerWatchHistories([]), \Tests\Support\StubConnectionRegistry::empty()),
        );
    }

    /** The history reader, answering that nothing has been indexed yet. */
    private function libraryHistory(): \App\Library\History\LibraryHistoryRepository
    {
        $history = self::createStub(\App\Library\History\LibraryHistoryRepository::class);
        $history->method('firstIndexedAt')->willReturn(\App\Core\Models\Result::success('Nothing indexed.'));

        return $history;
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

    private function request(bool $wantsJson, string $path = '/settings/developer'): Request&Stub
    {
        $request = self::createStub(Request::class);
        $request->method('wantsJson')->willReturn($wantsJson);
        $request->method('getPath')->willReturn($path);
        $request->method('getBoolQuery')->willReturn(false);

        return $request;
    }

    /**
     * The flag must be read with fileSetting*(). settingBool() on a store=file key
     * returns the registry default. Off. No matter what config.json says, so the
     * page would be unreachable on a box that had switched it on. Expecting the file
     * reader by name is what makes that substitution fail here instead of on the box.
     */
    public function testTheFlagIsReadFromConfigJsonNotAppSettings(): void
    {
        $this->config->expects(self::once())
            ->method('fileSettingBool')
            ->with('development_mode')
            ->willReturn(false);
        $this->config->expects(self::never())->method('settingBool');

        $this->controller->developerSettings($this->request(wantsJson: false));
    }

    public function testTheHtmlPageIs404WhenDevelopmentModeIsOff(): void
    {
        $this->config->method('fileSettingBool')->willReturn(false);
        // The gate runs before any work: an install that does not have this feature
        // must not pay a settings query to find that out.
        $this->appSettingsRepository->expects(self::never())->method('listRaw');

        $response = $this->controller->developerSettings($this->request(wantsJson: false));

        self::assertSame(404, $response->getStatusCode());
        // A rendered page, not a blank body or a stack trace. The same shape
        // WebKernel serves for a path that does not exist.
        self::assertNotSame('', $response->getBody());
    }

    /**
     * `/ui/settings` shares this handler. A JSON caller must get JSON: handing it an
     * HTML body is the failure mode that makes a 404 look like a broken deployment.
     */
    public function testTheJsonTwinIs404WithAJsonBodyWhenDevelopmentModeIsOff(): void
    {
        $this->config->method('fileSettingBool')->willReturn(false);
        $this->appSettingsRepository->expects(self::never())->method('listRaw');

        $response = $this->controller->developerSettings($this->request(wantsJson: true, path: '/ui/settings'));

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('application/json', implode(' ', $response->getHeaders()));

        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        self::assertFalse($decoded['ok']);
    }

    /** The mirror: with the flag on, the page is served exactly as before. */
    public function testThePageIsServedWhenDevelopmentModeIsOn(): void
    {
        $this->config->method('fileSettingBool')->willReturn(true);
        $this->appSettingsRepository->expects(self::once())
            ->method('listRaw')
            ->willReturn(Result::successWithArray([]));

        $response = $this->controller->developerSettings($this->request(wantsJson: false));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testTheJsonTwinIsServedWhenDevelopmentModeIsOn(): void
    {
        $this->config->method('fileSettingBool')->willReturn(true);
        $this->appSettingsRepository->method('listRaw')->willReturn(Result::successWithArray([
            ['key' => 'general.theme', 'value' => 'dark', 'category' => 'general', 'value_type' => 'string'],
        ]));

        $response = $this->controller->developerSettings($this->request(wantsJson: true, path: '/ui/settings'));

        self::assertSame(200, $response->getStatusCode());
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        self::assertTrue($decoded['ok']);
    }
}
