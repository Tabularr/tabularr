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
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\InstallExternalToolsSystemTask;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackage;
use App\Tools\Provisioning\HostPackageManager;
use App\Tools\Provisioning\ManagedToolPaths;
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
            $download = $catalog->for($package);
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
                'size' => (new ByteFormatter())->format($download->totalBytes()), 'runnable' => $runnable,
                'resolvedPath' => $firstPath === '' ? '' : str_replace('/', DIRECTORY_SEPARATOR, $firstPath), 'missing' => $runnable ? '' : implode(', ', array_map(static fn(\App\Core\Process\ExternalTool $tool): string => $tool->label(), $package->tools())), 'empty' => [],
                'providedBySystem' => !$current && $index === 0, 'runsManagedCopy' => false, 'runningVersion' => '', 'homepageUrl' => $package->homepageUrl(),
                'optional' => !$package->isMediaTool(), 'optionalPurpose' => $package->optionalPurpose(),
            ];
        }
        $fedora = new HostPackageManager(HostDistribution::Fedora, 'Fedora Linux 44 (Cloud Edition)');
        $response = $this->controller(paths: $paths, packageManager: $fedora)->managedToolsPartial(new Request('GET', '/managed-tools'));
        [$template, $data] = $this->rendered[0];
        self::assertEquals($current ? null : $fedora->instruction($notRunnable), $data['instruction'] ?? null);
        self::assertSame($current ? [] : [HostPackage::MediaInfo, HostPackage::MkvToolNix], $notRunnable, 'The callout names only the packages that do not run.');
        unset($data['instruction']);
        self::assertSame([
            ['partials/settings-managed-tools.php', ['supported' => DIRECTORY_SEPARATOR === '\\', 'rows' => $expectedRows,
                'anythingMissing' => !$current, 'emptyPrograms' => [], 'reinstallInstruction' => null]],
            200, 'partials/settings-managed-tools.php',
        ], [[$template, $data], $response->getStatusCode(), $response->getBody()]);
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
    private function controller(?TaskHandler $task = null, array $paths = [], ?HostPackageManager $packageManager = null): SettingsToolsController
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
        );
    }
}
