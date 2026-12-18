<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackage;
use App\Tools\Provisioning\PackageToolReport;
use App\Tools\Provisioning\ToolPackage;
use PHPUnit\Framework\TestCase;

/** The packages the host's package manager installs, and the binaries that say they are there. */
final class HostPackageTest extends TestCase
{
    /** The names Debian 13, Fedora 44 and Rocky 9.8 installed on lab guests. */
    public function testEachCaseIsThePackageNameEveryCoveredDistributionUses(): void
    {
        self::assertSame(
            ['ffmpeg', 'mediainfo', 'mkvtoolnix', 'inotify-tools', 'bzip2', 'fswatch', 'tesseract-ocr'],
            array_map(static fn(HostPackage $package): string => $package->value, HostPackage::cases()),
        );
    }

    /** Arch packages the command-line half of MKVToolNix as mkvtoolnix-cli, measured on the lab guest. */
    public function testArchInstallsMkvToolNixUnderItsOwnName(): void
    {
        self::assertSame(
            ['ffmpeg', 'mediainfo', 'mkvtoolnix-cli', 'inotify-tools', 'bzip2', 'fswatch', 'tesseract'],
            array_map(static fn(HostPackage $package): string => $package->nameOn(HostDistribution::Arch), HostPackage::cases()),
        );
        foreach (HostDistribution::cases() as $distribution) {
            if ($distribution !== HostDistribution::Arch) {
                self::assertSame('mkvtoolnix', HostPackage::MkvToolNix->nameOn($distribution), $distribution->name);
            }
        }
    }

    /**
     * The Linux package report asks about every binary but fswatch, which only a Mac uses, and
     * Tesseract, which only the task that reads picture subtitles needs, so a server without it is
     * not short of anything the report would name.
     */
    public function testTheBinariesAreTheOnesTheReportAsksPathAbout(): void
    {
        $linuxPackages = array_values(array_filter(HostPackage::cases(), static fn(HostPackage $package): bool => $package !== HostPackage::Fswatch && $package !== HostPackage::Tesseract));

        self::assertSame(
            PackageToolReport::BINARIES,
            array_map(static fn(HostPackage $package): string => $package->binary(), $linuxPackages),
        );
    }

    /** Homebrew names MediaInfo's formula media-info, and every other formula by its package name. */
    public function testHomebrewInstallsMediaInfoAsMediaInfoWithAHyphen(): void
    {
        self::assertSame(
            ['ffmpeg', 'media-info', 'mkvtoolnix', 'inotify-tools', 'bzip2', 'fswatch', 'tesseract'],
            array_map(static fn(HostPackage $package): string => $package->nameOn(HostDistribution::Homebrew), HostPackage::cases()),
        );
        self::assertSame('mediainfo', HostPackage::MediaInfo->nameOn(HostDistribution::Debian));
    }

    public function testTheMediaToolsAreTheManagedDownloadsInTheirOrder(): void
    {
        self::assertSame(
            [HostPackage::Ffmpeg, HostPackage::MediaInfo, HostPackage::MkvToolNix],
            HostPackage::mediaTools(),
        );
        foreach (ToolPackage::mediaTools() as $package) {
            self::assertSame($package->value, HostPackage::forToolPackage($package)?->value);
        }
        self::assertNull(HostPackage::forToolPackage(ToolPackage::DoviTool), 'No package manager carries dovi_tool.');
    }

    /**
     * Debian, Ubuntu, and openSUSE package Tesseract as tesseract-ocr, and Fedora, the EL family,
     * Arch, and Homebrew as tesseract, which each distribution's package index names. The .deb
     * recommends it, and Settings → Media Tools names the command that installs it.
     */
    public function testTesseractIsNamedAsEachDistributionNamesIt(): void
    {
        $names = [];
        foreach (HostDistribution::cases() as $distribution) {
            $names[$distribution->value] = HostPackage::Tesseract->nameOn($distribution);
        }

        self::assertSame('tesseract-ocr', $names['debian']);
        self::assertSame('tesseract-ocr', $names['opensuse-leap']);
        self::assertSame('tesseract-ocr', $names['opensuse-tumbleweed']);
        foreach (['fedora', 'el8', 'rhel8', 'el9', 'rhel9', 'arch', 'homebrew'] as $distribution) {
            self::assertSame('tesseract', $names[$distribution], $distribution);
        }
        self::assertSame(HostPackage::Tesseract, HostPackage::forToolPackage(ToolPackage::Tesseract));
        self::assertNotContains(HostPackage::Tesseract, HostPackage::mediaTools());
    }

    public function testOrderedPutsPackagesInCaseOrderOnce(): void
    {
        self::assertSame(
            [HostPackage::Ffmpeg, HostPackage::InotifyTools],
            HostPackage::ordered([HostPackage::InotifyTools, HostPackage::Ffmpeg, HostPackage::InotifyTools]),
        );
        self::assertSame([], HostPackage::ordered([]));
    }
}
