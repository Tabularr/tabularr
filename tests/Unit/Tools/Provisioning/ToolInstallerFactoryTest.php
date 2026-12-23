<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Config\AppDataRoot;
use App\Core\Models\LogLevel;
use App\Tools\Provisioning\ToolDownload;
use App\Tools\Provisioning\ToolDownloadCatalog;
use App\Tools\Provisioning\ToolInstallerFactory;
use App\Tools\Provisioning\ToolPackage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Outbound\SendsRequestsOnlyToItsOwnListeners;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Tests preboot download logging without an installation's config or database. */
final class ToolInstallerFactoryTest extends TestCase
{
    use SendsRequestsOnlyToItsOwnListeners;
    use CreatesTemporaryDirectories;

    private string $dataRoot;
    private string|false $originalDataDir;

    protected function setUp(): void
    {
        $this->dataRoot = $this->createTemporaryDirectory('tool-factory');
        $this->originalDataDir = getenv('TABULARR_DATA_DIR');
        putenv('TABULARR_DATA_DIR=' . $this->dataRoot);
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        putenv($this->originalDataDir === false ? 'TABULARR_DATA_DIR' : 'TABULARR_DATA_DIR=' . $this->originalDataDir);
        AppDataRoot::resetForTests();
    }

    /** @return iterable<string, array{bool}> */
    public static function logDestinations(): iterable
    {
        yield 'data root' => [false];
        yield 'installer log' => [true];
    }

    #[DataProvider('logDestinations')]
    public function testThePrebootInstallerRetainsOneNotice(bool $explicitLog): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', flags: STREAM_SERVER_BIND);
        self::assertIsResource($socket);
        try {
            $address = stream_socket_get_name($socket, false);
            self::assertIsString($address);
            $logPath = $explicitLog ? $this->dataRoot . '/install.log' : null;
            $result = ToolInstallerFactory::default($logPath)->install(new ToolDownload(
                ToolPackage::MediaInfo,
                '1.0',
                'https://' . $address . '/tool.zip?token=secret',
                hash('sha256', 'payload'),
                7,
                '',
                ['mediainfo' => 'MediaInfo.exe'],
            ));

            self::assertTrue($result->isFailure());
            self::assertSame(LogLevel::Notice, $result->getLogLevel());
            self::assertSame('MediaInfo cannot be installed because the download server cannot be reached.', $result->getMessage());
            $files = $logPath !== null ? [$logPath] : glob($this->dataRoot . '/logs/*.log');
            self::assertIsArray($files);
            self::assertCount(1, $files);
            $detail = file_get_contents($files[0]);
            self::assertIsString($detail);
            self::assertSame(1, substr_count($detail, '[NOTICE]'));
            self::assertStringContainsString('Failed to connect', $detail);
            self::assertStringContainsString($address, $detail);
            self::assertStringContainsString('token=[redacted]', $detail);
            self::assertStringNotContainsString('token=secret', $detail);
            self::assertFileDoesNotExist($this->dataRoot . '/config.json');
            self::assertDirectoryDoesNotExist($this->dataRoot . '/databases');
        } finally {
            fclose($socket);
        }
    }

    public function testTheInstallToolEntryPointConstructsThePrebootInstaller(): void
    {
        $process = new Process([
            PHP_BINARY,
            dirname(__DIR__, 4) . '/bin/install-tool.php',
            '--list',
            '--data-root=' . $this->dataRoot,
            '--log=' . $this->dataRoot . '/install.log',
        ]);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        // The list names every package this machine can install from the catalog. Tesseract, and on
        // Linux and macOS the media tools too, come from the system's own packages.
        foreach (ToolPackage::cases() as $package) {
            if (!(new ToolDownloadCatalog())->offersOnThisHost($package)) {
                self::assertStringNotContainsString($package->value, $process->getOutput());
                continue;
            }
            self::assertStringContainsString($package->value, $process->getOutput());
        }
        self::assertFileDoesNotExist($this->dataRoot . '/config.json');
        self::assertDirectoryDoesNotExist($this->dataRoot . '/databases');
    }
}
