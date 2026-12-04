<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\ExternalTool;
use App\Core\Process\ToolLocator;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\ManagedTools;
use Tests\Support\PortableExecutable;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

final class ToolLocatorBoundaryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string|false $originalPath = false;
    private string $directory;

    protected function setUp(): void
    {
        $this->originalPath = getenv('PATH');
        $this->directory = $this->createTemporaryDirectory('tool-locator-boundary');
        putenv('PATH=' . $this->directory);
    }

    protected function tearDown(): void
    {
        putenv($this->originalPath === false ? 'PATH' : 'PATH=' . $this->originalPath);
    }

    public function testAnExplicitGuiCandidateIsFoundOutsideTheSearchPath(): void
    {
        $otherDirectory = $this->createTemporaryDirectory('gui-candidate');
        $gui = PortableExecutable::plant($otherDirectory, 'mediainfo', PortableExecutable::SUBSYSTEM_GUI);
        $locator = new ToolLocator(ToolPaths::settings([]), ManagedTools::none(), []);

        self::assertSame($gui, $locator->locateGuiCandidate(ExternalTool::MediaInfo, $gui));
    }

    #[RequiresOperatingSystemFamily('Windows')]
    public function testAGuiBuildOnPathTakesPrecedenceOverAWellKnownGuiBuild(): void
    {
        $onPath = PortableExecutable::plant($this->directory, 'mediainfo', PortableExecutable::SUBSYSTEM_GUI);
        $wellKnown = $this->createTemporaryDirectory('well-known-gui');
        PortableExecutable::plant($wellKnown, 'mediainfo', PortableExecutable::SUBSYSTEM_GUI);
        $locator = new ToolLocator(ToolPaths::settings([]), ManagedTools::none(), [$wellKnown]);

        self::assertSame($onPath, $locator->locateGuiCandidate(ExternalTool::MediaInfo, ''));
    }
}
