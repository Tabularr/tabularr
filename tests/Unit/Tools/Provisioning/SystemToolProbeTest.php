<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Tools\Provisioning\SystemToolProbe;
use App\Tools\Provisioning\ToolPackage;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The install-time "does this machine already have it?" probe.
 *
 * Every case here replaces `PATH` with a temporary directory rather than adding to it.
 * Without that, the answers would be about whatever the machine running the suite happens
 * to have installed, which on the development box is all six tools, so every negative
 * case would pass for the wrong reason and keep passing after the probe stopped working.
 * (This is the same premise trap `ToolLocatorTest` guards by passing an empty well-known
 * directory list.)
 */
final class SystemToolProbeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $binDir = '';
    private string|false $originalPath = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->binDir = $this->createTemporaryDirectory('tabularr-system-tool-probe');

        $this->originalPath = getenv('PATH');
        putenv('PATH=' . $this->binDir);
    }

    protected function tearDown(): void
    {
        putenv($this->originalPath === false ? 'PATH' : 'PATH=' . $this->originalPath);

        parent::tearDown();
    }

    /** Plant a runnable stub for one executable name. */
    private function putOnPath(string $program): void
    {
        $name = $this->binDir . '/' . $program . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
        file_put_contents($name, '');
        if (DIRECTORY_SEPARATOR !== '\\') {
            chmod($name, 0o755);
        }
    }

    public function testAPackageWithNothingOnPathIsNotProvided(): void
    {
        $probe = new SystemToolProbe([]);

        foreach (ToolPackage::cases() as $package) {
            self::assertFalse(
                $probe->providesEntirePackage($package),
                $package->label() . ' was reported as system-provided with an empty PATH.',
            );
        }
    }

    public function testAPackageWithEveryExecutableOnPathIsProvided(): void
    {
        foreach (ToolPackage::Ffmpeg->tools() as $tool) {
            $this->putOnPath($tool->value);
        }

        self::assertTrue((new SystemToolProbe([]))->providesEntirePackage(ToolPackage::Ffmpeg));
    }

    /**
     * All-or-nothing, and this is the case that matters.
     *
     * MKVToolNix is three binaries. Skipping its download because `mkvmerge` happens to be
     * present would leave every track edit failing on a missing `mkvpropedit`. Weeks
     * later, on a machine nobody can reach, with the install log long since rotated.
     */
    public function testAPartlyPresentPackageIsNotProvided(): void
    {
        $tools = ToolPackage::MkvToolNix->tools();
        self::assertGreaterThan(1, count($tools), 'This case needs a multi-executable package to mean anything.');

        // Everything but the last one.
        foreach (array_slice($tools, 0, -1) as $tool) {
            $this->putOnPath($tool->value);
        }

        self::assertFalse((new SystemToolProbe([]))->providesEntirePackage(ToolPackage::MkvToolNix));
    }

    /**
     * One package being present says nothing about another. The probe is asked per
     * package, and a shared "any tool found" answer would skip all three downloads
     * because ffmpeg happened to be installed.
     */
    public function testPackagesAreJudgedIndependently(): void
    {
        foreach (ToolPackage::MediaInfo->tools() as $tool) {
            $this->putOnPath($tool->value);
        }

        $probe = new SystemToolProbe([]);
        self::assertTrue($probe->providesEntirePackage(ToolPackage::MediaInfo));
        self::assertFalse($probe->providesEntirePackage(ToolPackage::Ffmpeg));
        self::assertFalse($probe->providesEntirePackage(ToolPackage::MkvToolNix));
    }
}
