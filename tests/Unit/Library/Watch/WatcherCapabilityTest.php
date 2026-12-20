<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Watch;

use App\Core\Platform\HostPlatform;
use App\Library\Watch\WatcherCapability;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackage;
use App\Tools\Provisioning\HostPackageManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;

final class WatcherCapabilityTest extends TestCase
{
    /** A host other than Linux, macOS or Windows: never supported, and the reason names it. */
    public function testAHostOtherThanLinuxOrWindowsIsUnsupportedRegardlessOfProbes(): void
    {
        $cap = new WatcherCapability(HostPlatform::Other, static fn(): bool => true, null, static fn(): bool => true, static fn(): bool => true);
        self::assertFalse($cap->isSupported());
        self::assertStringStartsWith('Tabularr cannot monitor folders for changes on ', $cap->unsupportedReason());
        self::assertNull($cap->maxUserWatches(), 'max_user_watches is only meaningful on Linux.');
        self::assertFalse($cap->isMissingInotifyTools());
        self::assertNull($cap->missingWatcherPackage());
    }

    /** macOS watches through fswatch, whatever the inotifywait and Windows probes say. */
    public function testMacOsWithFswatchIsSupported(): void
    {
        $cap = new WatcherCapability(HostPlatform::MacOs, static fn(): bool => false, null, static fn(): bool => false, static fn(): bool => true);
        self::assertTrue($cap->isSupported());
        self::assertSame('', $cap->unsupportedReason());
        self::assertNull($cap->maxUserWatches(), 'FSEvents has no watch limit to read.');
        self::assertNull($cap->missingWatcherPackage());
    }

    /** macOS without fswatch names the Homebrew command, with no sudo. */
    public function testMacOsWithoutFswatchNamesBrewInstall(): void
    {
        $cap = new WatcherCapability(HostPlatform::MacOs, static fn(): bool => true, HostPackageManager::forHost(HostPlatform::MacOs, '', false), null, static fn(): bool => false);
        self::assertFalse($cap->isSupported());
        self::assertStringContainsString('brew install fswatch', $cap->unsupportedReason());
        self::assertStringNotContainsString('sudo', $cap->unsupportedReason());
        self::assertFalse($cap->isMissingInotifyTools());
        self::assertSame(HostPackage::Fswatch, $cap->missingWatcherPackage());
    }

    /** Windows with FFI: supported, whatever PATH holds. */
    public function testWindowsWithTheKernel32BindingIsSupported(): void
    {
        $cap = new WatcherCapability(HostPlatform::Windows, static fn(): bool => false, null, static fn(): bool => true);
        self::assertTrue($cap->isSupported());
        self::assertSame('', $cap->unsupportedReason());
        self::assertNull($cap->maxUserWatches(), 'Windows has no watch limit to read.');
        self::assertFalse($cap->isMissingInotifyTools(), 'inotify-tools is never missing on Windows.');
    }

    /** Windows without FFI, whose reason names FFI and the runtime's php.ini. */
    public function testWindowsWithoutTheKernel32BindingNamesTheFfiExtensionAndThePhpIni(): void
    {
        $cap = new WatcherCapability(HostPlatform::Windows, static fn(): bool => true, null, static fn(): bool => false);
        self::assertFalse($cap->isSupported());
        self::assertSame(
            "the FFI extension cannot reach kernel32. Check that the runtime's php.ini loads php_ffi.dll and sets ffi.enable=1",
            $cap->unsupportedReason(),
        );
        self::assertFalse($cap->isMissingInotifyTools());
    }

    public function testTheWindowsBindingProbeIsMemoized(): void
    {
        $calls = 0;
        $cap = new WatcherCapability(HostPlatform::Windows, null, null, static function () use (&$calls): bool {
            $calls++;
            return true;
        });
        $cap->isSupported();
        $cap->unsupportedReason();
        self::assertSame(1, $calls, 'Whether FFI reaches kernel32 is fixed for the process.');
    }

    /**
     * The reason a host cannot watch asks the person to install a tool, so a missing tool is looked
     * for again, while one that was found is not.
     */
    public function testAToolInstalledWhileTabularrRunsIsFound(): void
    {
        $clock = new SettableMonotonicClock();
        $installed = false;
        $looks = 0;
        $probe = static function () use (&$installed, &$looks): bool {
            $looks++;

            return $installed;
        };
        foreach ([new WatcherCapability(HostPlatform::Linux, $probe, clock: $clock), new WatcherCapability(HostPlatform::MacOs, fswatchProbe: $probe, clock: $clock)] as $cap) {
            $installed = false;
            $looks = 0;
            self::assertFalse($cap->isSupported());
            self::assertNotSame('', $cap->unsupportedReason());
            self::assertSame(1, $looks, 'One page that asks twice looks once.');

            $installed = true;
            $clock->advance(WatcherCapability::MISSING_TOOL_SECONDS);
            self::assertTrue($cap->isSupported());
            self::assertSame('', $cap->unsupportedReason());
            $clock->advance(WatcherCapability::MISSING_TOOL_SECONDS * 10);
            self::assertTrue($cap->isSupported());
            self::assertSame(2, $looks);
        }
    }

    /** Linux never asks for the Windows binding. */
    public function testLinuxNeverProbesTheWindowsBinding(): void
    {
        $cap = new WatcherCapability(HostPlatform::Linux, static fn(): bool => true, null, static function (): bool {
            self::fail('The Windows binding was probed on Linux.');
        });
        self::assertTrue($cap->isSupported());
        self::assertSame('', $cap->unsupportedReason());
    }

    /** @return iterable<string, array{HostDistribution, string}> */
    public static function distributions(): iterable
    {
        yield 'Debian' => [HostDistribution::Debian, 'Install it with sudo apt install inotify-tools'];
        yield 'Fedora' => [HostDistribution::Fedora, 'Install it with sudo dnf install inotify-tools'];
        yield 'EL8' => [HostDistribution::El8, 'Install it with sudo dnf install epel-release, then sudo dnf install inotify-tools'];
        yield 'EL9' => [HostDistribution::El9, 'Install it with sudo dnf install epel-release, then sudo dnf install inotify-tools'];
        yield 'the container image' => [
            HostDistribution::Container,
            'The published image includes inotify-tools, so pull it again or add it to your own image',
        ];
        yield 'EL10, not covered' => [
            HostDistribution::Uncovered,
            "Install inotify-tools with your system's package manager. Tabularr has no commands for Rocky Linux 10.0 (Red Quartz)",
        ];
    }

    /** The one reason the Libraries notice, the supervisor log and the Status warning all show. */
    #[DataProvider('distributions')]
    public function testLinuxWithoutInotifyWaitNamesThisHostsInstallCommand(HostDistribution $distribution, string $instruction): void
    {
        $cap = new WatcherCapability(
            HostPlatform::Linux,
            static fn(): bool => false,
            new HostPackageManager($distribution, 'Rocky Linux 10.0 (Red Quartz)'),
        );

        self::assertFalse($cap->isSupported());
        self::assertSame('the inotifywait binary is not on PATH. ' . $instruction, $cap->unsupportedReason());
    }

    public function testLinuxWithInotifyWaitIsSupportedAndReasonIsEmpty(): void
    {
        $cap = new WatcherCapability(HostPlatform::Linux, static fn(): bool => true);
        self::assertTrue($cap->isSupported());
        self::assertSame('', $cap->unsupportedReason());
    }

    public function testInotifyWaitProbeIsMemoized(): void
    {
        $calls = 0;
        $cap = new WatcherCapability(HostPlatform::Linux, static function () use (&$calls): bool {
            $calls++;
            return true;
        });
        $cap->isSupported();
        $cap->isSupported();
        self::assertSame(1, $calls, 'The host-immutable probe is evaluated at most once.');
    }
}
