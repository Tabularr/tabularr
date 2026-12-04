<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Watch;

use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Health\HealthSeverity;
use App\Core\Platform\HostPlatform;
use App\Library\Watch\InotifyToolsHealthCheck;
use App\Library\Watch\WatcherCapability;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackageManager;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;

/**
 * The status page's half of "present, or loudly named".
 *
 * A missing `inotify-tools` used to be named in exactly two places. The install report,
 * which scrolls away, and the Libraries dialog, but only once you check the box and look.
 * This check is the third, and its whole value is in *when it stays quiet*: an
 * installation that never asked to watch anything must not be nagged about a package it
 * has no use for, or the badge becomes something its owner learns to ignore.
 */
final class InotifyToolsHealthCheckTest extends TestCase
{
    /** A capability that reports Linux, with the inotifywait probe forced either way. */
    private function capability(bool $hasInotifyWait, HostPlatform $platform = HostPlatform::Linux): WatcherCapability
    {
        return new WatcherCapability(
            $platform,
            static fn(): bool => $hasInotifyWait,
            new HostPackageManager(HostDistribution::El9, 'Rocky Linux 9.8 (Blue Onyx)'),
        );
    }

    /**
     * @param list<array{library_id: string, library_name: string, path: string, title_depth: int}> $paths
     */
    private function registry(array $paths): LibraryRegistry
    {
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getInotifyEnabledPaths')->willReturn($paths);

        return $registry;
    }

    /**
     * @return list<array{library_id: string, library_name: string, path: string, title_depth: int}>
     */
    private function watchedPaths(int $count): array
    {
        $paths = [];
        for ($i = 0; $i < $count; $i++) {
            $paths[] = [
                'library_id'   => 'lib' . $i,
                'library_name' => 'Library ' . $i,
                'path'         => '/srv/media/' . $i,
                'title_depth'  => 1,
            ];
        }

        return $paths;
    }

    public function testAWatchedPathOnAHostWithoutInotifyToolsIsReported(): void
    {
        $check = new InotifyToolsHealthCheck(
            $this->capability(hasInotifyWait: false),
            $this->registry($this->watchedPaths(1)),
        );

        $issues = $check->issues();

        self::assertCount(1, $issues);
        self::assertSame('tool.inotifywait', $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertStringContainsString('1 library path is', $issues[0]->message);
        // Names the PACKAGE, not the capability. "inotify is not supported" sent an
        // operator after a kernel problem that has never once been the cause.
        self::assertStringContainsString('inotify-tools', $issues[0]->message);
        self::assertStringContainsString(
            'and the inotifywait binary is not on PATH. Install it with sudo dnf install epel-release, then sudo dnf install inotify-tools. Until inotify-tools is installed, those paths are scanned only on their schedule.',
            $issues[0]->message,
        );
        self::assertTrue($issues[0]->hasAction());
    }

    /**
     * A work folder is never watched, so one marked for watching asks nothing of the host
     * and raises nothing here.
     */
    public function testAWatchedWorkFolderAsksForNothing(): void
    {
        $check = new InotifyToolsHealthCheck(
            $this->capability(hasInotifyWait: false),
            FixedLibraryRegistry::of([
                new Library('downloads', 'Downloads', '', [
                    new LibraryPath('/srv/downloads', 'unknown', 1, null, true),
                ], LibraryKind::WorkFolder),
            ]),
        );

        self::assertSame([], $check->issues());
    }

    public function testTheCountIsPluralizedFromTheWatchedPaths(): void
    {
        $check = new InotifyToolsHealthCheck(
            $this->capability(hasInotifyWait: false),
            $this->registry($this->watchedPaths(3)),
        );

        self::assertStringContainsString('3 library paths are', $check->issues()[0]->message);
    }

    public function testNothingIsReportedWhenNoPathAskedToBeWatched(): void
    {
        // The binary is missing here too. It is only a fault when something wants it.
        // Scheduled scans are the default and are unaffected, so most installations
        // would carry a permanent warning about a package they will never install.
        $check = new InotifyToolsHealthCheck(
            $this->capability(hasInotifyWait: false),
            $this->registry([]),
        );

        self::assertSame([], $check->issues());
    }

    public function testNothingIsReportedWhenTheBinaryIsPresent(): void
    {
        $check = new InotifyToolsHealthCheck(
            $this->capability(hasInotifyWait: true),
            $this->registry($this->watchedPaths(2)),
        );

        self::assertSame([], $check->issues());
    }

    public function testWindowsIsNeverToldItIsMissingSomethingItCannotInstall(): void
    {
        // The load-bearing case. `inotify_enabled` stays settable on every platform so a
        // config edited on a Windows development host can drive a Linux deployment. So a Windows
        // server with watched paths is the DESIGN working, not a fault, and a warning
        // there would be the status page reporting the design as broken.
        $check = new InotifyToolsHealthCheck(
            $this->capability(hasInotifyWait: false, platform: HostPlatform::Windows),
            $this->registry($this->watchedPaths(2)),
        );

        self::assertSame([], $check->issues());
    }
}
