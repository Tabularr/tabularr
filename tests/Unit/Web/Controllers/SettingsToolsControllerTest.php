<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\SettingsStoreReader;
use App\Core\Models\Result;
use App\Core\Process\ToolLocator;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackageManager;
use App\Tools\Provisioning\ToolDownloadCatalog;
use App\Tools\Provisioning\ToolInventory;
use App\Web\Controllers\SettingsToolsController;
use App\Web\Http\Request;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\ManagedTools;
use Tests\Support\PortableExecutable;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

/**
 * The Media tools page {@see SettingsToolsController} serves: the page render and the inline
 * status each external tool field shows while it is typed into.
 */
#[AllowMockObjectsWithoutExpectations]
final class SettingsToolsControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;
    private const string CSRF = 'settings-token';

    private SettingsToolsController $controller;
    /** @var MockObject&Config */
    private Config $config;

    /** @var list<array{template: string, data: array<string, mixed>}> */
    private array $rendered = [];
    private string $configDir = '';

    protected function setUp(): void
    {
        $appSettingsRepository = self::createStub(AppSettingsRepository::class);
        $appSettingsRepository->method('getByKey')->willReturn(Result::successWithArray([]));
        $appSettingsRepository->method('listRaw')->willReturn(Result::successWithArray([]));

        $this->config = $this->createMock(Config::class);
        $this->config->method('getTempDir')->willReturn('/data/temp');
        $this->config->method('getConfigJsonPath')->willReturn($this->configPath());

        $viewRenderer = self::createStub(ViewRenderer::class);
        $viewRenderer->method('render')->willReturnCallback(
            function (string $template, array $data = []): string {
                /** @var array<string, mixed> $data */
                $this->rendered[] = ['template' => $template, 'data' => $data];

                return '<!-- ' . $template . ' -->';
            },
        );

        $csrfService = self::createStub(CsrfService::class);
        $csrfService->method('ensureSessionToken')->willReturn(self::CSRF);

        $resultHandler = self::createStub(ResultHandler::class);
        $resultHandler->method('log')->willReturnArgument(0);

        $this->controllerOver = fn(\App\Core\Process\ToolAvailability $availability, ?\App\Core\Process\ManagedToolLocations $managed = null): SettingsToolsController => new SettingsToolsController(
            $viewRenderer,
            $csrfService,
            new MercureSettings('', null, null, false),
            $this->config,
            new SettingsStoreReader(
                $appSettingsRepository,
                new ConfigDocumentLoader(),
                $this->config,
                $resultHandler,
            ),
            new ToolLocator(ToolPaths::settings([]), $managed ?? ManagedTools::none(), []),
            new ToolInventory(new ToolDownloadCatalog(), $availability, resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()), ),
            self::createStub(TaskHandler::class),
            $resultHandler,
            new ByteFormatter(),
            new HostPackageManager(HostDistribution::Debian, 'Debian GNU/Linux 13 (trixie)'),
            new TaskRegistry(),
            new \App\Tools\Provisioning\OcrModels(new \App\Tools\Provisioning\OcrModelCatalog()),
            new \App\Tools\Provisioning\OcrModelCatalog(),
        );
        $this->controller = ($this->controllerOver)(ToolAvailabilityFactory::configured());
    }

    /** @var \Closure(\App\Core\Process\ToolAvailability, ?\App\Core\Process\ManagedToolLocations=): SettingsToolsController */
    private \Closure $controllerOver;

    /**
     * The page wraps its content partial in the shared layout, and the sidebar highlight
     * comes from `activeNav`.
     */
    public function testTheToolsPageRendersItsContentInsideTheLayout(): void
    {
        $response = $this->controller->toolsSettings(new Request('GET', '/settings/tools'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('pages/settings/tools.php', $this->rendered[0]['template']);
        self::assertSame('layout.php', $this->rendered[1]['template']);
        self::assertSame('tools', $this->rendered[1]['data']['activeNav']);
        self::assertSame(self::CSRF, $this->rendered[1]['data']['csrfToken']);
        self::assertArrayHasKey('values', $this->rendered[0]['data']);
        self::assertArrayHasKey('defaults', $this->rendered[0]['data']);
    }

    /** The page carries the Show-advanced preference that every settings page reads. */
    public function testTheToolsPageCarriesTheShowAdvancedPreference(): void
    {
        $this->config->method('settingBool')->willReturnCallback(
            static fn(string $key): bool => $key === 'ui.show_advanced_settings',
        );

        $this->controller->toolsSettings(new Request('GET', '/settings/tools'));

        self::assertTrue($this->rendered[0]['data']['showAdvancedSettings']);
    }

    private function configPath(): string
    {
        if ($this->configDir === '') {
            $this->configDir = $this->createTemporaryDirectory('settings-pages-config');
        }

        return $this->configDir . '/config.json';
    }

    public function testTheToolsPageListsEveryExternalToolWithItsFallback(): void
    {
        $this->controller->toolsSettings(new Request('GET', '/settings/tools'));

        $rows = $this->renderedArray(0, 'external_tools');
        self::assertArrayHasKey('tools.ffmpeg_path', $rows);
        foreach ($rows as $row) {
            self::assertIsArray($row);
            self::assertArrayHasKey('label', $row);
            self::assertArrayHasKey('desc', $row);
            // What the empty field will actually run, so the placeholder describes the
            // real fallback rather than inviting a path that is not needed.
            self::assertNotSame('', $row['resolved']);
            self::assertArrayHasKey('status', $row);
        }
    }

    /**
     * The field is identified by HX-Trigger-Name. A header naming something that is not a
     * tool key must answer with nothing rather than guessing a tool. The response is
     * swapped into whatever triggered it.
     */
    public function testValidatingAFieldThatIsNotAToolAnswersWithNothing(): void
    {
        $response = $this->controller->validateTool(new Request(
            'POST',
            '/settings/validate-tool',
            headers: ['HX-Trigger-Name' => 'db_backup_dir'],
            body: ['db_backup_dir' => '/usr/bin/ffmpeg'],
        ));

        self::assertSame('', $response->getBody());
    }

    /**
     * PHP rewrites '.' to '_' in `$_POST` keys, so the raw body carries `tools_ffmpeg_path`
     * and a direct lookup of the real key finds nothing. It failed in the worst direction:
     * an empty value reads as "no path configured", so every field reported a PATH lookup
     * while the user watched their typing have no effect.
     */
    public function testAToolFieldIsReadUnderItsRealDottedKey(): void
    {
        // The body carries `tools_ffmpeg_path`, not `tools.ffmpeg_path`: PHP rewrites '.'
        // to '_' in $_POST keys. A direct lookup of the real key finds nothing and fails
        // in the worst direction. An empty value reads as "no path configured", so every
        // field reported a PATH lookup while the user watched their typing have no effect.
        $withValue = $this->controller->validateTool(new Request(
            'POST',
            '/x',
            headers: ['HX-Trigger-Name' => 'tools.ffmpeg_path'],
            body: ['tools_ffmpeg_path' => __FILE__],
        ))->getBody();
        $withoutValue = $this->controller->validateTool(new Request(
            'POST',
            '/x',
            headers: ['HX-Trigger-Name' => 'tools.ffmpeg_path'],
            body: [],
        ))->getBody();

        self::assertNotSame('', $withValue);
        self::assertNotSame($withValue, $withoutValue, 'The typed path must change the answer.');
    }

    /**
     * The External tools status must read the field through the dot/underscore fallback.
     *
     * PHP rewrites '.' to '_' in $_POST keys, so a form field named `tools.ffmpeg_path`
     * reaches the request body as `tools_ffmpeg_path`. Reading the raw body array. Which
     * is what the neighboring directory fields do, safely, because their keys have no
     * dots. Finds nothing and reports the empty-field verdict instead. That is the
     * quietest possible failure: every field claims PATH lookup, the user's typing
     * appears to have no effect, and nothing errors.
     *
     * A real Request rather than the mock used elsewhere here: the mock answers whatever
     * key it is handed, so it would pass either implementation.
     */
    public function testToolValidationReadsTheFieldPhpRenamedOnTheWayIn(): void
    {
        $folder = $this->createTemporaryDirectory('settings-tool');
        $existingFile = $folder . '/ffmpeg' . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
        // It holds something, because an empty program is named as an empty file rather than found.
        file_put_contents($existingFile, 'stand-in');
        chmod($existingFile, 0o755);
        $originalPath = getenv('PATH');
        putenv('PATH=' . $folder);

        try {
            $response = $this->controller->validateTool(new Request(
                'POST',
                '/settings/validate-tool',
                [],
                ['HX-Trigger-Name' => 'tools.ffmpeg_path'],
                ['tools_ffmpeg_path' => $existingFile],
            ));

            self::assertStringContainsString('Found', $response->getBody());
            self::assertStringContainsString(basename($existingFile), $response->getBody());
        } finally {
            putenv($originalPath === false ? 'PATH' : 'PATH=' . $originalPath);
            @unlink($existingFile);
        }
    }

    /** The field says why a file that is there will not start, and how to allow it. */
    public function testToolValidationSaysWhyAProgramIsRefused(): void
    {
        $planted = $this->createTemporaryDirectory('settings-tool-planted') . '/ffmpeg' . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
        file_put_contents($planted, '');
        chmod($planted, 0o755);

        $response = $this->controller->validateTool(new Request(
            'POST',
            '/settings/validate-tool',
            [],
            ['HX-Trigger-Name' => 'tools.ffmpeg_path'],
            ['tools_ffmpeg_path' => $planted],
        ));

        self::assertStringContainsString('will not start', $response->getBody());
        self::assertStringContainsString('tools.trusted_folders', $response->getBody());
        self::assertStringNotContainsString('Found:', $response->getBody());
    }

    /** A field that is not one of the tool keys gets no status rather than a wrong one. */
    public function testToolValidationIgnoresAFieldItDoesNotOwn(): void
    {
        $response = $this->controller->validateTool(new Request(
            'POST',
            '/settings/validate-tool',
            [],
            ['HX-Trigger-Name' => 'trash_dir'],
            ['trash_dir' => sys_get_temp_dir()],
        ));

        self::assertSame('', $response->getBody());
    }

    public function testMissingToolStatusLinksToItsOfficialDownloadPage(): void
    {
        $missingPath = $this->createTemporaryDirectory('missing-mkvmerge') . '/missing-mkvmerge';
        $response = $this->controller->validateTool(new Request(
            'POST',
            '/settings/validate-tool',
            [],
            ['HX-Trigger-Name' => 'tools.mkvmerge_path'],
            ['tools_mkvmerge_path' => $missingPath],
        ));

        self::assertStringContainsString('No file at that path', $response->getBody());
        self::assertStringContainsString('https://mkvtoolnix.download/downloads.html', $response->getBody());
        self::assertStringContainsString('Download MKVToolNix', $response->getBody());
    }

    /**
     * An empty field for a tool that is on no folder of PATH names the tool in its sentence, in
     * a code element, so a person reads which program to give a full path to or to install.
     */
    public function testAToolThatIsNotOnThePathIsNamedInItsSentence(): void
    {
        $path = getenv('PATH');
        putenv('PATH=' . $this->createTemporaryDirectory('empty-path'));
        try {
            $response = $this->controller->validateTool(new Request(
                'POST',
                '/settings/validate-tool',
                [],
                ['HX-Trigger-Name' => 'tools.dovi_tool_path'],
                ['tools_dovi_tool_path' => ''],
            ));
        } finally {
            putenv($path === false ? 'PATH' : 'PATH=' . $path);
        }

        self::assertStringContainsString('Not on PATH. Give a full path to <code>dovi_tool</code>, or install it.', $response->getBody());
    }

    /**
     * The field's verdict on the file the search refuses: MediaInfo's desktop build.
     *
     * The desktop installer writes a `MediaInfo.exe` carrying the CLI package's exact
     * filename, so the app refuses it. Running it opens a window instead of returning
     * JSON. "No file at that path" would then be shown for a file the user is looking at
     * in Explorer, which reads as the app being broken rather than the path being the
     * wrong build. This is the branch the settings page renders instead.
     */
    public function testTheToolFieldNamesADesktopBuildRatherThanCallingItMissing(): void
    {
        $directory = $this->createTemporaryDirectory('settings-gui-tool');
        $gui = PortableExecutable::plant($directory, 'mediainfo', PortableExecutable::SUBSYSTEM_GUI);

        try {
            $response = $this->controller->validateTool(new Request(
                'POST',
                '/settings/validate-tool',
                [],
                ['HX-Trigger-Name' => 'tools.mediainfo_path'],
                ['tools_mediainfo_path' => $gui],
            ));

            self::assertStringContainsString('desktop app', $response->getBody());
            self::assertStringContainsString(htmlspecialchars($gui, ENT_QUOTES, 'UTF-8'), $response->getBody());
            self::assertStringNotContainsString('No file at that path', $response->getBody());
            // Still a route out: the link is what the CLI package is downloaded from.
            self::assertStringContainsString('https://mediaarea.net/en/MediaInfo/Download', $response->getBody());
        } finally {
            @unlink($gui);
            @rmdir($directory);
        }
    }

    /**
     * A program on the PATH that an antivirus emptied is there and cannot run. Status names it as
     * an empty file, so the field Status's Set Its Location opens says the same rather than that
     * it was found.
     */
    public function testTheFieldOfAnEmptyProgramOnThePathNamesItAsAnEmptyFile(): void
    {
        $empty = $this->emptyProgramOnThePath('mediainfo');
        try {
            $this->controller->toolsSettings(new Request('GET', '/settings/tools'));

            $row = $this->renderedArray(0, 'external_tools')['tools.mediainfo_path'];
            self::assertIsArray($row);
            self::assertSame('mediainfo', $row['resolved'], 'An empty program is not offered as the one found.');
            self::assertIsString($row['status']);
            self::assertStringContainsString('The MediaInfo program at ' . $empty . ' is an empty file, so it cannot run.', html_entity_decode(strip_tags($row['status'])));
        } finally {
            $this->restorePath();
        }
    }

    /**
     * The copy Tabularr installed that an antivirus emptied is passed by in the search, so nothing
     * is found, and the field Status's Set Its Location opens names the empty copy as Status does
     * rather than saying the program is not on the PATH.
     */
    public function testTheFieldOfAnEmptiedInstalledCopyNamesItAsAnEmptyFile(): void
    {
        $managed = $this->createTemporaryDirectory('settings-tools-emptied-copy') . DIRECTORY_SEPARATOR . 'MediaInfo.exe';
        file_put_contents($managed, '');
        $previous = getenv('PATH');
        $this->previousPath = is_string($previous) ? $previous : '';
        putenv('PATH=' . $this->createTemporaryDirectory('settings-tools-empty-path'));
        try {
            $locations = ManagedTools::at(['mediainfo' => $managed]);
            $controller = ($this->controllerOver)(ToolAvailabilityFactory::over(ToolPaths::settings([]), $locations), $locations);
            $controller->toolsSettings(new Request('GET', '/settings/tools'));

            $row = $this->renderedArray(0, 'external_tools')['tools.mediainfo_path'];
            self::assertIsArray($row);
            self::assertSame('mediainfo', $row['resolved'], 'An empty program is not offered as the one found.');
            self::assertIsString($row['status']);
            self::assertStringContainsString('The MediaInfo program at ' . $managed . ' is an empty file, so it cannot run.', html_entity_decode(strip_tags($row['status'])));
            self::assertStringContainsString('<code>' . $managed . '</code>', $row['status'], 'The path is code, which breaks anywhere rather than running past the box.');
        } finally {
            $this->restorePath();
        }
    }

    /**
     * On a platform where the system provides the tools, the callout names the programs that are
     * empty files and gives the command that installs their package again, because the command
     * that installs a package does nothing for one that is installed.
     */
    public function testThePlatformCalloutNamesAnEmptyProgramAndInstallsItsPackageAgain(): void
    {
        $this->emptyProgramOnThePath('mediainfo');
        try {
            // The version check runs the program, which an empty file cannot answer, as on a real install.
            $controller = ($this->controllerOver)(ToolAvailabilityFactory::configured([], new \App\Core\Process\VersionBannerCheck(new \Tests\Support\Clock\SettableMonotonicClock())));
            $controller->managedToolsPartial(new Request('GET', '/partials/settings/managed-tools'));

            $data = $this->rendered[0]['data'];
            self::assertSame(['MediaInfo'], $data['emptyPrograms'] ?? null);
            $instruction = $data['reinstallInstruction'] ?? null;
            self::assertInstanceOf(\App\Tools\Provisioning\InstallInstruction::class, $instruction);
            self::assertSame(['sudo apt install --reinstall mediainfo'], $instruction->commands);
            $install = $data['instruction'] ?? null;
            if ($install instanceof \App\Tools\Provisioning\InstallInstruction) {
                self::assertNotContains('sudo apt install mediainfo', $install->commands, 'Installing an installed package does nothing.');
            }
        } finally {
            $this->restorePath();
        }
    }

    private ?string $previousPath = null;

    /** An empty file standing for `$name` in a folder that is the whole PATH, as the locator finds it. */
    private function emptyProgramOnThePath(string $name): string
    {
        $directory = $this->createTemporaryDirectory('settings-tools-empty-program');
        $path = $directory . '/' . $name . (DIRECTORY_SEPARATOR === '\\' ? '.cmd' : '');
        file_put_contents($path, '');
        chmod($path, 0o755);
        $previous = getenv('PATH');
        $this->previousPath = is_string($previous) ? $previous : '';
        putenv('PATH=' . $directory);

        return DIRECTORY_SEPARATOR === '\\' ? str_replace('/', '\\', $path) : $path;
    }

    private function restorePath(): void
    {
        putenv('PATH=' . ($this->previousPath ?? ''));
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
}
