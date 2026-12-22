<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\SettingsStoreReader;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\ToolLocator;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\InstallExternalToolsSystemTask;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackage;
use App\Tools\Provisioning\HostPackageManager;
use App\Tools\Provisioning\InstallInstruction;
use App\Tools\Provisioning\ManagedToolPaths;
use App\Tools\Provisioning\OcrModelCatalog;
use App\Tools\Provisioning\OcrModels;
use App\Tools\Provisioning\OcrModelSet;
use App\Tools\Provisioning\ToolDownloadCatalog;
use App\Tools\Provisioning\ToolInventory;
use App\Tools\Provisioning\ToolPackage;
use App\Web\Controllers\SettingsToolsController;
use App\Web\Http\Request;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ManagedTools;
use Tests\Support\PortableExecutable;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

/** Pins managed-tool status rows and install launch feedback. */
final class SettingsToolsControllerManagedTest extends TestCase
{
    use CreatesTemporaryDirectories;
    private string|false $previousDataDir;
    private string $root;
    /** @var list<array{string, array<mixed>}> */
    private array $rendered = [];

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        $this->root = $this->createTemporaryDirectory('settings-managed-tools');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
    }

    /** @return iterable<string, array{bool}> */
    public static function installations(): iterable
    {
        yield 'all current' => [true];
        yield 'missing and outdated' => [false];
    }

    #[DataProvider('installations')]
    public function testManagedRowsDescribeMarkersAndMissingExecutables(bool $current): void
    {
        $catalog = new ToolDownloadCatalog(HostPlatform::Windows, 'x86_64');
        $paths = [];
        $expectedRows = [];
        $notRunnable = [];
        foreach (ToolPackage::cases() as $index => $package) {
            $download = $catalog->find($package);
            // Tesseract's program comes from the system everywhere, so its row is one of the OCR rows.
            if ($download === null) {
                continue;
            }
            $version = $current ? $download->version : ($index === 0 ? null : 'old');
            if ($version !== null) {
                mkdir(ManagedToolPaths::packageDir($package), 0777, true);
                file_put_contents(ManagedToolPaths::markerPath($package), json_encode(['version' => $version]));
            }
            $runnable = $current || $index === 0;
            if (!$runnable && HostPackage::forToolPackage($package) !== null) {
                $notRunnable[] = HostPackage::forToolPackage($package);
            }
            $firstPath = '';
            foreach ($package->tools() as $tool) {
                $path = $this->root . '/' . $tool->value . '.exe';
                $paths[$tool->value] = $path;
                if ($runnable) {
                    file_put_contents($path, '');
                    // Linux and macOS run only a file with its execute bit set.
                    chmod($path, 0o755);
                    $firstPath = $firstPath === '' ? $path : $firstPath;
                }
            }
            $expectedRows[] = [
                'package' => $package->value, 'label' => $package->label(),
                'state' => $current ? 'up-to-date' : ($version === null ? 'not-installed' : 'update-available'),
                'actionLabel' => $current ? 'Installed' : ($version === null ? 'Install' : 'Update'),
                'actionable' => !$current, 'installedVersion' => $version ?? '', 'availableVersion' => $download->version,
                'size' => (new ByteFormatter())->format($download->totalBytes()), 'downloaded' => '', 'runnable' => $runnable,
                'resolvedPath' => $firstPath === '' ? '' : str_replace('/', DIRECTORY_SEPARATOR, $firstPath), 'missing' => $runnable ? '' : implode(', ', array_map(static fn(\App\Core\Process\ExternalTool $tool): string => $tool->label(), $package->tools())), 'empty' => [],
                'providedBySystem' => !$current && $index === 0, 'runsManagedCopy' => false, 'version' => '', 'homepageUrl' => $package->homepageUrl(),
                'optional' => !$package->isMediaTool(), 'optionalPurpose' => $package->optionalPurpose(),
            ];
        }
        $fedora = new HostPackageManager(HostDistribution::Fedora, 'Fedora Linux 44 (Cloud Edition)');
        $response = $this->controller(paths: $paths, packageManager: $fedora)->managedToolsPartial(new Request('GET', '/managed-tools'));
        [$template, $data] = $this->rendered[0];
        self::assertEquals($current ? null : $fedora->instruction($notRunnable), $data['instruction'] ?? null);
        self::assertSame($current ? [] : [HostPackage::MediaInfo, HostPackage::MkvToolNix], $notRunnable, 'The callout names only the packages that do not run.');
        unset($data['instruction']);
        self::assertSame(['tesseract', 'tesseract-languages'], array_column(self::rows($data['ocrRows'] ?? []), 'package'));
        unset($data['ocrRows']);
        self::assertSame([
            ['partials/settings-managed-tools.php', ['supported' => DIRECTORY_SEPARATOR === '\\', 'rows' => $expectedRows,
                'anythingMissing' => !$current, 'emptyPrograms' => [], 'reinstallInstruction' => null]],
            200, 'partials/settings-managed-tools.php',
        ], [[$template, $data], $response->getStatusCode(), $response->getBody()]);
    }

    /** What an install that stopped left is counted over every file of the package, and over the models that are missing. */
    public function testTheRowsSayHowMuchIsDownloadedAlready(): void
    {
        $model = (new ToolDownloadCatalog(HostPlatform::Windows, 'x86_64'))->for(ToolPackage::SpeechLanguageModel);
        $language = (new OcrModelCatalog())->set(OcrModelSet::OtherLanguages)[0]->download();
        mkdir(ManagedToolPaths::downloadsRoot(), 0o777, true);
        file_put_contents(ManagedToolPaths::downloadsRoot() . '/speech_language_model-' . $model->files()[0]->sha256 . '.part', str_repeat('a', 2048));
        file_put_contents(ManagedToolPaths::downloadsRoot() . '/speech_language_model-' . $model->files()[1]->sha256 . '.part', str_repeat('b', 1024));
        file_put_contents(ManagedToolPaths::downloadsRoot() . '/tesseract-' . $language->sha256 . '.part', str_repeat('c', 1024));

        $this->controller()->managedToolsPartial(new Request('GET', '/managed-tools'));
        $data = $this->rendered[0][1];

        self::assertIsArray($data['rows'] ?? null);
        $downloaded = array_column($data['rows'], 'downloaded', 'package');
        self::assertSame((new ByteFormatter())->format(3072), $downloaded['speech_language_model']);
        self::assertSame('', $downloaded['ffmpeg']);
        self::assertIsArray($data['ocrRows'] ?? null);
        self::assertSame(['', (new ByteFormatter())->format(1024)], array_column($data['ocrRows'], 'downloaded'));
    }

    /**
     * A copy Tabularr installed at the pinned version whose program an antivirus removed is
     * offered for install again, and its row never says that it is up to date.
     */
    public function testAnInstalledCopyThatDoesNotRunIsOfferedForInstallAgain(): void
    {
        $download = (new ToolDownloadCatalog())->for(ToolPackage::MediaInfo);
        mkdir(ManagedToolPaths::packageDir(ToolPackage::MediaInfo), 0777, true);
        file_put_contents(ManagedToolPaths::markerPath(ToolPackage::MediaInfo), json_encode(['version' => $download->version]));

        $this->controller(paths: ['mediainfo' => $this->root . '/gone/mediainfo.exe'])->managedToolsPartial(new Request('GET', '/managed-tools'));
        $rows = $this->rendered[0][1]['rows'] ?? [];
        self::assertIsArray($rows);
        $row = array_values(array_filter($rows, static fn(mixed $row): bool => is_array($row) && ($row['package'] ?? '') === 'mediainfo'))[0] ?? [];

        self::assertSame([false, true, 'Install'], [$row['runnable'] ?? null, $row['actionable'] ?? null, $row['actionLabel'] ?? null]);
    }

    /** @return iterable<string, array{string, bool, array<string, mixed>, string, string, int}> */
    public static function launches(): iterable
    {
        yield 'one package' => [' ffmpeg ', true, ['job_id' => '42', 'status' => 'queued'], 'Installing FFmpeg is queued.', 'queued', 42];
        yield 'all packages' => ['', true, ['job_id' => 42, 'status' => 'working'], 'Downloading and installing the external tools…', 'running', 42];
        yield 'default payload' => ['mediainfo', true, [], 'Installing MediaInfo is queued.', 'queued', 0];
        yield 'launch failure' => ['mkvtoolnix', false, [], 'The install could not be queued: Busy', 'error', 0];
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('launches')]
    public function testInstallQueuesOnlyTheRequestedPackage(string $package, bool $ok, array $payload, string $message, string $state, int $job): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('The managed installer is Windows-only.');
        }
        $task = $this->createMock(TaskHandler::class);
        $task->expects(self::once())->method('launch')->with(['task_key' => TaskKeys::of(InstallExternalToolsSystemTask::class), 'trigger_source' => 'manual',
            'options' => ['package' => trim($package)]])->willReturn($ok ? Result::successWithArray($payload) : Result::commandFailure('Busy'));
        $response = $this->controller(task: $task)->installToolPartial(new Request('POST', '/install', body: ['package' => $package]));
        self::assertSame([
            ['partials/settings-tools-status.php', ['message' => $message, 'isError' => !$ok, 'state' => $state,
                'targetId' => 'managed-tools-status', 'action' => 'tool-install', 'jobId' => $job]],
            200, 'partials/settings-tools-status.php',
        ], [$this->rendered[0], $response->getStatusCode(), $response->getBody()]);
    }

    /**
     * Tesseract's row on a system where its program does not run says how to install the program,
     * because Tabularr downloads only its English model, and the other languages' row lists them.
     */
    public function testTheTesseractRowSaysHowToInstallTheProgram(): void
    {
        $this->controller(paths: ['tesseract' => $this->root . '/missing/tesseract'])->managedToolsPartial(new Request('GET', '/managed-tools'));
        [$tesseract, $languages] = $this->ocrRows();

        self::assertSame(['tesseract', 'Tesseract', 'Not installed', true], [$tesseract['package'], $tesseract['label'], $tesseract['badge'][2], $tesseract['actionable']]);
        self::assertSame(NameMark::fromStars('Optional. The four tasks that read image-based subtitles as text need it, such as *Add SRT Files from Image-Based Subtitles*.'), $tesseract['desc']);
        self::assertSame(['sudo apt install tesseract-ocr'], $tesseract['instruction']?->commands);
        self::assertSame((new ByteFormatter())->format(15_400_601), $tesseract['size']);
        self::assertSame(['tesseract-languages', 'Other Subtitle Languages', 'Not installed', true], [$languages['package'], $languages['label'], $languages['badge'][2], $languages['actionable']]);
        self::assertSame('Optional. Reads image-based subtitles in Spanish, French, German, Italian, Portuguese, Dutch, Swedish, Polish, Russian, Greek, and Korean.', $languages['desc']);
    }

    /** On Windows, whose Tesseract comes only as an installer, the row names the winget command. */
    public function testOnWindowsTheTesseractRowNamesWinget(): void
    {
        $windows = new HostPackageManager(HostDistribution::Windows, 'Windows');
        $this->controller(paths: ['tesseract' => $this->root . '/missing/tesseract'], packageManager: $windows)->managedToolsPartial(new Request('GET', '/managed-tools'));

        self::assertSame(['winget install UB-Mannheim.TesseractOCR'], $this->ocrRows()[0]['instruction']?->commands);
    }

    /** A Tesseract that runs with its English model in place is ready, and only the other languages are offered. */
    public function testATesseractThatRunsWithItsEnglishModelIsReady(): void
    {
        $program = PortableExecutable::plant($this->root, 'tesseract', PortableExecutable::SUBSYSTEM_CONSOLE);
        $catalog = new OcrModelCatalog([
            'eng' => ['English', hash('sha256', 'english'), 7, OcrModelSet::English],
            'spa' => ['Spanish', hash('sha256', 'spanish'), 7, OcrModelSet::OtherLanguages],
        ]);
        mkdir(OcrModels::directory(), 0o777, true);
        file_put_contents(OcrModels::directory() . '/eng.traineddata', 'english');

        $this->controller(paths: ['tesseract' => $program], ocrCatalog: $catalog)->managedToolsPartial(new Request('GET', '/managed-tools'));
        [$tesseract, $languages] = $this->ocrRows();

        self::assertSame(['Ready', false, '', null], [$tesseract['badge'][2], $tesseract['actionable'], $tesseract['desc'], $tesseract['instruction']]);
        self::assertSame(['Not installed', true, 'Optional. Reads image-based subtitles in Spanish.'], [$languages['badge'][2], $languages['actionable'], $languages['desc']]);
    }

    /**
     * After a download of the other languages stops partway, the line counts the models installed,
     * which the tasks already read with, says which languages they read and which ones Install
     * adds, and keeps Install with the size of the rest. With every model in place it is ready.
     */
    public function testTheOtherLanguagesLineCountsThePartlyInstalledModels(): void
    {
        $program = PortableExecutable::plant($this->root, 'tesseract', PortableExecutable::SUBSYSTEM_CONSOLE);
        $catalog = new OcrModelCatalog([
            'eng' => ['English', hash('sha256', 'english'), 7, OcrModelSet::English],
            'spa' => ['Spanish', hash('sha256', 'spanish'), 7, OcrModelSet::OtherLanguages],
            'fra' => ['French', hash('sha256', 'french'), 6, OcrModelSet::OtherLanguages],
            'ita' => ['Italian', hash('sha256', 'italian'), 3000, OcrModelSet::OtherLanguages],
        ]);
        mkdir(OcrModels::directory(), 0o777, true);
        file_put_contents(OcrModels::directory() . '/eng.traineddata', 'english');
        file_put_contents(OcrModels::directory() . '/spa.traineddata', 'spanish');
        file_put_contents(OcrModels::directory() . '/fra.traineddata', 'french');

        $this->controller(paths: ['tesseract' => $program], ocrCatalog: $catalog)->managedToolsPartial(new Request('GET', '/managed-tools'));
        $languages = $this->ocrRows()[1];

        self::assertSame(['2 of 3 installed', true], [$languages['badge'][2], $languages['actionable']]);
        self::assertSame(NameMark::fromStars('Reads image-based subtitles in Spanish and French. *Install* downloads the model of Italian.'), $languages['desc']);
        self::assertSame((new ByteFormatter())->format(3000), $languages['size']);

        $this->rendered = [];
        file_put_contents(OcrModels::directory() . '/ita.traineddata', str_repeat('i', 3000));
        $this->controller(paths: ['tesseract' => $program], ocrCatalog: $catalog)->managedToolsPartial(new Request('GET', '/managed-tools'));
        // The models' version is a field of its own, which the row shows beside up to date, so the chip holds no number.
        self::assertSame(['Ready, installed by Tabularr', false, '', OcrModelCatalog::VERSION], [$this->ocrRows()[1]['badge'][2], $this->ocrRows()[1]['actionable'], $this->ocrRows()[1]['desc'], $this->ocrRows()[1]['version']]);
    }

    /** A Tesseract that runs without its English model says what Install beside it downloads. */
    public function testATesseractWithoutItsEnglishModelSaysWhatInstallDownloads(): void
    {
        $program = PortableExecutable::plant($this->root, 'tesseract', PortableExecutable::SUBSYSTEM_CONSOLE);
        $catalog = new OcrModelCatalog(['eng' => ['English', hash('sha256', 'english'), 7, OcrModelSet::English]]);

        $this->controller(paths: ['tesseract' => $program], ocrCatalog: $catalog)->managedToolsPartial(new Request('GET', '/managed-tools'));
        [$tesseract] = $this->ocrRows();

        self::assertSame(
            ['English model not installed', true, NameMark::fromStars('Optional. *Install* downloads the model Tesseract reads English image-based subtitles with.'), null],
            [$tesseract['badge'][2], $tesseract['actionable'], $tesseract['desc'], $tesseract['instruction']],
        );
    }

    /** Each model set installs on every system, because Tabularr downloads the models itself. */
    public function testTheOtherLanguagesButtonQueuesTheirModels(): void
    {
        $task = $this->createMock(TaskHandler::class);
        $task->expects(self::once())->method('launch')->with(['task_key' => TaskKeys::of(InstallExternalToolsSystemTask::class), 'trigger_source' => 'manual',
            'options' => ['package' => 'tesseract-languages']])->willReturn(Result::successWithArray(['job_id' => 7, 'status' => 'queued']));

        $this->controller(task: $task)->installToolPartial(new Request('POST', '/install', body: ['package' => 'tesseract-languages']));

        self::assertSame('Installing the Tesseract models of other subtitle languages is queued.', $this->rendered[0][1]['message'] ?? null);
    }

    /** @return array{0: array{package: string, label: string, size: string, badge: array{0: mixed, 1: mixed, 2: string, 3: mixed}, desc: string, instruction: ?InstallInstruction, actionable: bool, version: string}, 1: array{package: string, label: string, size: string, badge: array{0: mixed, 1: mixed, 2: string, 3: mixed}, desc: string, instruction: ?InstallInstruction, actionable: bool, version: string}} */
    private function ocrRows(): array
    {
        $rows = self::rows($this->rendered[0][1]['ocrRows'] ?? []);
        self::assertCount(2, $rows);

        return [$rows[0], $rows[1]];
    }

    /**
     * The rows a view was given, each an array of its fields, so a test reads a label, a size, a
     * badge, a description, or an instruction by name.
     *
     * @return list<array{package: string, label: string, size: string, badge: array{0: mixed, 1: mixed, 2: string, 3: mixed}, desc: string, instruction: ?InstallInstruction, actionable: bool, version: string}>
     */
    private static function rows(mixed $rows): array
    {
        self::assertIsArray($rows);
        $out = [];
        foreach ($rows as $row) {
            self::assertIsArray($row);
            $badge = $row['badge'] ?? null;
            self::assertIsArray($badge);
            $instruction = $row['instruction'] ?? null;
            self::assertTrue($instruction === null || $instruction instanceof InstallInstruction);
            $out[] = [
                'package' => Cast::toString($row['package'] ?? ''),
                'label' => Cast::toString($row['label'] ?? ''),
                'size' => Cast::toString($row['size'] ?? ''),
                'badge' => [$badge[0] ?? null, $badge[1] ?? null, Cast::toString($badge[2] ?? ''), $badge[3] ?? null],
                'desc' => Cast::toString($row['desc'] ?? ''),
                'instruction' => $instruction,
                'actionable' => ($row['actionable'] ?? false) === true,
                'version' => Cast::toString($row['version'] ?? ''),
            ];
        }

        return $out;
    }

    public function testUnknownPackageDoesNotQueueAnInstall(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('The managed installer is Windows-only.');
        }
        $task = $this->createMock(TaskHandler::class);
        $task->expects(self::never())->method('launch');
        $response = $this->controller(task: $task)->installToolPartial(new Request('POST', '/install', body: ['package' => 'unknown']));
        self::assertSame([
            ['partials/settings-tools-status.php', ['message' => 'Unknown tool package: unknown', 'isError' => true, 'state' => 'error',
                'targetId' => 'managed-tools-status', 'action' => 'tool-install', 'jobId' => 0]],
            200, 'partials/settings-tools-status.php',
        ], [$this->rendered[0], $response->getStatusCode(), $response->getBody()]);
    }

    /**
     * Builds managed-tool handlers over isolated paths.
     * @param array<string, string> $paths
     */
    private function controller(?TaskHandler $task = null, array $paths = [], ?HostPackageManager $packageManager = null, ?OcrModelCatalog $ocrCatalog = null): SettingsToolsController
    {
        $renderer = self::createStub(ViewRenderer::class);
        $renderer->method('render')->willReturnCallback(/** @param array<string, mixed> $data */ function (string $template, array $data = []): string {
            $this->rendered[] = [$template, $data];
            return $template;
        });
        $handler = self::createStub(ResultHandler::class);
        $handler->method('log')->willReturnArgument(0);
        $config = self::createStub(Config::class);
        $reader = new SettingsStoreReader(
            self::createStub(\App\Config\AppSettingsRepository::class),
            new \App\Config\Loading\ConfigDocumentLoader(),
            $config,
            $handler,
        );
        $csrf = self::createStub(CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn('tools-token');
        return new SettingsToolsController(
            $renderer,
            $csrf,
            new MercureSettings('', null, null, false),
            $config,
            $reader,
            new ToolLocator(ToolPaths::settings([]), ManagedTools::none(), []),
            // The catalog of a Windows machine, where Tabularr installs every package, so the card
            // has a row for each whatever machine runs the test.
            new ToolInventory(new ToolDownloadCatalog(HostPlatform::Windows, 'x86_64'), ToolAvailabilityFactory::configured($paths), resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()), ),
            $task ?? self::createStub(TaskHandler::class),
            $handler,
            new ByteFormatter(),
            $packageManager ?? new HostPackageManager(HostDistribution::Debian, 'Debian GNU/Linux 13 (trixie)'),
            new TaskRegistry(),
            new OcrModels($ocrCatalog ?? new OcrModelCatalog()),
            $ocrCatalog ?? new OcrModelCatalog(),
        );
    }
}
