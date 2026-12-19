<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Core\Platform\HostPlatform;
use App\Tools\Provisioning\ToolDownloadCatalog;
use App\Tools\Provisioning\ToolPackage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `bin/install-tool.php` installs a package only where this machine installs it from the catalog,
 * because the catalog's FFmpeg, MediaInfo, and MKVToolNix are Windows downloads, which a Linux or
 * macOS machine cannot run, and those systems install the three tools with their own packages. On
 * Ubuntu 24.04 `--package=mediainfo` downloaded MediaInfo's Windows zip and failed to unpack it,
 * because the command took the catalog's download without asking whether the machine installs it.
 */
final class InstallToolAsksTheHostTest extends TestCase
{
    /** @return iterable<string, array{HostPlatform, string}> */
    public static function systemsWithTheirOwnPackages(): iterable
    {
        yield 'Linux x86_64' => [HostPlatform::Linux, 'x86_64'];
        yield 'Linux arm64' => [HostPlatform::Linux, 'aarch64'];
        yield 'macOS' => [HostPlatform::MacOs, 'arm64'];
    }

    #[DataProvider('systemsWithTheirOwnPackages')]
    public function testAMachineWithItsOwnPackagesIsOfferedNoMediaToolDownload(HostPlatform $platform, string $machine): void
    {
        $catalog = new ToolDownloadCatalog($platform, $machine);

        foreach ([ToolPackage::Ffmpeg, ToolPackage::MediaInfo, ToolPackage::MkvToolNix, ToolPackage::Tesseract] as $package) {
            self::assertNull($catalog->downloadOnThisHost($package), $package->value . ' is installed with the system\'s own packages.');
        }
        self::assertEquals($catalog->find(ToolPackage::DoviTool), $catalog->downloadOnThisHost(ToolPackage::DoviTool));
        self::assertNotNull($catalog->downloadOnThisHost(ToolPackage::DoviTool));
    }

    public function testWindowsIsOfferedEveryDownloadTheCatalogPins(): void
    {
        $catalog = new ToolDownloadCatalog(HostPlatform::Windows, 'AMD64');

        foreach (ToolPackage::cases() as $package) {
            self::assertEquals($catalog->find($package), $catalog->downloadOnThisHost($package), $package->value);
        }
    }

    /**
     * The command takes each download through {@see ToolDownloadCatalog::downloadOnThisHost()},
     * never {@see ToolDownloadCatalog::find()}, which answers the Windows download on every system.
     */
    public function testTheCommandTakesOnlyADownloadThisMachineInstalls(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/bin/install-tool.php');

        self::assertStringNotContainsString('->find(', $source);
        self::assertStringContainsString('->downloadOnThisHost(', $source);
        self::assertStringContainsString("install it with this system's own packages", $source);
    }
}
