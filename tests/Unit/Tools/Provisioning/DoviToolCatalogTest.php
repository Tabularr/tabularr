<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Core\Platform\HostPlatform;
use App\Tools\Provisioning\ToolDownloadCatalog;
use App\Tools\Provisioning\ToolPackage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * dovi_tool is installed from its own release on every system Tabularr runs on, because no package
 * manager carries it, and the three media tools only on Windows. Each pin is the size and the
 * SHA-256 the GitHub release's `digest` field gave on 2026-12-17, which lab guest 1396 measured
 * again on the downloaded files.
 */
final class DoviToolCatalogTest extends TestCase
{
    /** @return iterable<string, array{HostPlatform, string, string, string, int, string}> */
    public static function hosts(): iterable
    {
        yield 'Windows' => [HostPlatform::Windows, 'AMD64', 'dovi_tool-2.3.4-x86_64-pc-windows-msvc.zip', '0d9733d311dfe49f9dca0c350f7e6d978182673d333c6f07f7365daf9e6c81eb', 1_346_827, 'dovi_tool.exe'];
        yield 'Linux x86_64' => [HostPlatform::Linux, 'x86_64', 'dovi_tool-2.3.4-x86_64-unknown-linux-musl.tar.gz', '1844258e13c26607b32224bf1fa82b595d3b35949f5467405fda560daad32b3f', 1_815_749, 'dovi_tool'];
        yield 'Linux arm64' => [HostPlatform::Linux, 'aarch64', 'dovi_tool-2.3.4-aarch64-unknown-linux-musl.tar.gz', 'b4f22a7db56954efe4ed8d02276d0f991799e84602f3584711be6c9df950cb15', 1_695_673, 'dovi_tool'];
        yield 'macOS' => [HostPlatform::MacOs, 'arm64', 'dovi_tool-2.3.4-universal-macOS.zip', '30d4f512eb67b7f1632cd28be5c62989bedad23f4710578aafc20c384b48ece6', 2_784_236, 'dovi_tool'];
    }

    #[DataProvider('hosts')]
    public function testEveryHostGetsItsOwnPinnedBuild(HostPlatform $platform, string $machine, string $asset, string $sha256, int $bytes, string $program): void
    {
        $catalog = new ToolDownloadCatalog($platform, $machine);
        $download = $catalog->for(ToolPackage::DoviTool);

        self::assertTrue($catalog->offersOnThisHost(ToolPackage::DoviTool));
        self::assertSame(
            ['https://github.com/quietvoid/dovi_tool/releases/download/2.3.4/' . $asset, $sha256, $bytes, ['dovi_tool' => $program], '', '2.3.4'],
            [$download->url, $download->sha256, $download->bytes, $download->executables, $download->stripPrefix, $download->version],
        );
    }

    public function testTheMediaToolsAreOfferedOnlyOnWindows(): void
    {
        $offered = static fn(HostPlatform $platform, string $machine): array => array_map(
            static fn(ToolPackage $package): string => $package->value,
            (new ToolDownloadCatalog($platform, $machine))->packagesOfferedOnThisHost(),
        );

        self::assertSame(['ffmpeg', 'mediainfo', 'mkvtoolnix', 'dovi_tool', 'speech_language_model'], $offered(HostPlatform::Windows, 'AMD64'));
        self::assertSame(['dovi_tool', 'speech_language_model'], $offered(HostPlatform::Linux, 'x86_64'));
        self::assertSame(['dovi_tool', 'speech_language_model'], $offered(HostPlatform::MacOs, 'x86_64'));
    }

    public function testAMachineWithNoBuildIsOfferedNothing(): void
    {
        self::assertSame([], (new ToolDownloadCatalog(HostPlatform::Linux, 'riscv64'))->packagesOfferedOnThisHost());
        self::assertSame([], (new ToolDownloadCatalog(HostPlatform::Other, 'x86_64'))->packagesOfferedOnThisHost());
    }
}
