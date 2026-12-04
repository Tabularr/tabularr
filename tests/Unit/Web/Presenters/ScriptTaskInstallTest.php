<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Lifecycle\ContainerRuntime;
use App\Core\Lifecycle\InstallShape;
use App\Core\Platform\HostPlatform;
use App\Tools\Provisioning\AppInstall;
use App\Tools\Provisioning\HostPackageManager;
use App\Web\Presenters\ScriptTaskInstall;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which install the Script Tasks page takes the app for, and how each opens config.json. */
final class ScriptTaskInstallTest extends TestCase
{
    private const string DEBIAN = "PRETTY_NAME=\"Debian GNU/Linux 13 (trixie)\"\nID=debian\n";

    private const string WINDOWS_CONFIG = 'C:\\ProgramData\\Tabularr\\config.json';

    /** @return iterable<string, array{ScriptTaskInstall, HostPackageManager, InstallShape|null, ContainerRuntime|null, bool, bool}> */
    public static function installs(): iterable
    {
        $linux = HostPackageManager::forHost(HostPlatform::Linux, self::DEBIAN, false);
        $docker = HostPackageManager::forHost(HostPlatform::Linux, self::DEBIAN, true, AppInstall::Docker);
        $podman = HostPackageManager::forHost(HostPlatform::Linux, self::DEBIAN, true, AppInstall::Podman);
        $windows = HostPackageManager::forHost(HostPlatform::Windows, '', false);

        yield 'a Linux package' => [ScriptTaskInstall::LinuxPackage, $linux, null, null, true, true];
        yield 'a Linux package on an uncovered distribution' => [ScriptTaskInstall::LinuxPackage, HostPackageManager::forHost(HostPlatform::Linux, "ID=void\n", false), null, null, true, true];
        yield 'Docker' => [ScriptTaskInstall::Docker, $docker, null, null, true, true];
        yield 'Docker with an image built from a checkout' => [ScriptTaskInstall::Docker, $docker, null, null, false, true];
        yield 'Docker Desktop' => [ScriptTaskInstall::DockerDesktop, $docker, null, ContainerRuntime::DockerDesktop, true, true];
        yield 'Podman' => [ScriptTaskInstall::Podman, $podman, null, ContainerRuntime::Podman, true, true];
        yield 'Podman on slirp4netns' => [ScriptTaskInstall::Podman, $podman, null, ContainerRuntime::PodmanSlirp4netns, true, true];
        yield 'the Windows service' => [ScriptTaskInstall::WindowsService, $windows, InstallShape::Service, null, true, true];
        yield 'Tabularr Desktop' => [ScriptTaskInstall::TabularrDesktop, $windows, InstallShape::Desktop, null, true, true];
        yield 'Windows with no shape' => [ScriptTaskInstall::Other, $windows, null, null, true, true];
        yield 'the Mac app' => [ScriptTaskInstall::Mac, HostPackageManager::forHost(HostPlatform::MacOs, '', false, AppInstall::MacApp), null, null, true, true];
        yield 'Homebrew' => [ScriptTaskInstall::Mac, HostPackageManager::forHost(HostPlatform::MacOs, '', false), null, null, true, true];
        yield 'a supervised checkout' => [ScriptTaskInstall::Other, $linux, null, null, false, true];
        yield 'a package that nothing supervises' => [ScriptTaskInstall::Other, $linux, null, null, true, false];
        yield 'a Windows checkout' => [ScriptTaskInstall::Other, $windows, InstallShape::Desktop, null, false, false];
    }

    #[DataProvider('installs')]
    public function testEachInstallIsTold(ScriptTaskInstall $expected, HostPackageManager $host, ?InstallShape $shape, ?ContainerRuntime $runtime, bool $packaged, bool $supervised): void
    {
        self::assertSame($expected, ScriptTaskInstall::of($host, $shape, $runtime, $packaged, $supervised));
    }

    /** @return iterable<string, array{ScriptTaskInstall, string, string}> */
    public static function commands(): iterable
    {
        yield 'a Linux package' => [ScriptTaskInstall::LinuxPackage, '/var/lib/tabularr/config.json', 'sudoedit /var/lib/tabularr/config.json'];
        yield 'a Linux path with a space and a quote' => [ScriptTaskInstall::LinuxPackage, "/srv/it's here/config.json", "sudoedit '/srv/it'\\''s here/config.json'"];
        yield 'Docker' => [ScriptTaskInstall::Docker, '/data/config.json', 'nano data/config.json'];
        yield 'Docker Desktop' => [ScriptTaskInstall::DockerDesktop, '/data/config.json', 'docker cp tabularr:/data/config.json config.json'];
        yield 'Podman' => [ScriptTaskInstall::Podman, '/data/config.json', 'podman unshare nano "$(podman volume inspect tabularr-data --format \'{{.Mountpoint}}\')/config.json"'];
        yield 'the Windows service' => [ScriptTaskInstall::WindowsService, self::WINDOWS_CONFIG, 'notepad ' . self::WINDOWS_CONFIG];
        yield 'Tabularr Desktop' => [ScriptTaskInstall::TabularrDesktop, self::WINDOWS_CONFIG, 'notepad ' . self::WINDOWS_CONFIG];
        yield 'a Windows path with a space and a dollar' => [ScriptTaskInstall::WindowsService, 'D:\\My $Data\\config.json', 'notepad "D:\\My `$Data\\config.json"'];
        yield 'a Mac' => [ScriptTaskInstall::Mac, '/Users/sam/Library/Application Support/Tabularr/config.json', "open -e '/Users/sam/Library/Application Support/Tabularr/config.json'"];
        yield 'no known install' => [ScriptTaskInstall::Other, '/srv/my data/config.json', '/srv/my data/config.json'];
    }

    #[DataProvider('commands')]
    public function testEachInstallOpensTheFileItsOwnWay(ScriptTaskInstall $install, string $path, string $command): void
    {
        self::assertSame($command, $install->openCommand($path));
    }

    /** The container's restart follows the copy, because it alone gives the file back to the app's account. */
    public function testAVolumeIsCopiedBackAndTheContainerRestarted(): void
    {
        self::assertSame(
            ['docker cp config.json tabularr:/data/config.json', 'docker restart tabularr', 'rm config.json'],
            ScriptTaskInstall::copyBackCommands('/data/config.json'),
        );
    }

    public function testOnlyAContainerHasItsPathsInside(): void
    {
        $containers = array_values(array_filter(ScriptTaskInstall::cases(), static fn(ScriptTaskInstall $install): bool => $install->isContainer()));

        self::assertSame([ScriptTaskInstall::Docker, ScriptTaskInstall::DockerDesktop, ScriptTaskInstall::Podman], $containers);
    }
}
