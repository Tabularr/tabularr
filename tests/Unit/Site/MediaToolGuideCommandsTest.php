<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackage;
use App\Tools\Provisioning\HostPackageManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Holds the install command that each install guide gives for the media tools to the command the
 * install report prints on that system when every tool is missing, because a person who copies
 * the guide's command expects it to install every tool the report names, Tesseract included.
 * Fedora's tab is left out, because the package brings every tool there but FFmpeg, so its tab
 * shows the one command that adds FFmpeg.
 */
final class MediaToolGuideCommandsTest extends TestCase
{
    private const string GUIDES = __DIR__ . '/../../../site/content/guides/getting-started';

    /** @return iterable<string, array{string, string, HostDistribution}> */
    public static function guideTabs(): iterable
    {
        yield 'Rocky and AlmaLinux 9' => ['fedora-rocky-and-rhel.md', 'Rocky and AlmaLinux 9', HostDistribution::El9];
        yield 'Rocky and AlmaLinux 8' => ['fedora-rocky-and-rhel.md', 'Rocky and AlmaLinux 8', HostDistribution::El8];
        yield 'RHEL 9' => ['fedora-rocky-and-rhel.md', 'RHEL 9', HostDistribution::Rhel9];
        yield 'RHEL 8' => ['fedora-rocky-and-rhel.md', 'RHEL 8', HostDistribution::Rhel8];
        yield 'Leap' => ['opensuse.md', 'Leap', HostDistribution::OpenSuseLeap];
        yield 'Tumbleweed' => ['opensuse.md', 'Tumbleweed', HostDistribution::OpenSuseTumbleweed];
        yield 'Mac app' => ['mac-app.md', 'Terminal', HostDistribution::Homebrew];
    }

    #[DataProvider('guideTabs')]
    public function testTheGuideGivesTheCommandsTheInstallReportPrints(string $page, string $block, HostDistribution $distribution): void
    {
        $text = file_get_contents(self::GUIDES . '/' . $page);
        self::assertIsString($text);
        if (preg_match('/^## (?:Add|Install) the media tools$(.*?)(?=^## )/ms', $text, $section) !== 1) {
            self::fail("{$page} has no media tools section");
        }
        if (preg_match('/```console title="' . preg_quote($block, '/') . '"\n(.*?)```/s', $section[1], $console) !== 1) {
            self::fail("{$page} has no {$block} block");
        }

        $commands = array_map(
            static fn(string $line): string => substr($line, 2),
            array_values(array_filter(explode("\n", $console[1]), static fn(string $line): bool => str_starts_with($line, '$ '))),
        );

        // A Mac watches folders with fswatch and has bzip2 as part of macOS, so its page names
        // neither inotify-tools nor bzip2, and Linux watches with inotify-tools.
        $packages = array_values(array_filter(
            HostPackage::cases(),
            static fn(HostPackage $package): bool => $distribution === HostDistribution::Homebrew
                ? $package !== HostPackage::InotifyTools && $package !== HostPackage::Bzip2
                : $package !== HostPackage::Fswatch,
        ));
        $report = (new HostPackageManager($distribution, $block))->instruction($packages)->commands;

        self::assertSame($report, $commands, "{$page}'s {$block} block gives the commands the install report prints");
    }
}
