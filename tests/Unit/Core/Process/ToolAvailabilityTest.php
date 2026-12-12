<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\ExternalTool;
use App\Core\Process\ToolAvailability;
use App\Core\Process\ToolIdentityCheck;
use App\Core\Process\VersionBannerCheck;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\ManagedTools;
use Tests\Support\PortableExecutable;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

final class ToolAvailabilityTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAGuiBuildNamesTheRejectedProgramAndExplainsTheRequiredBuild(): void
    {
        $directory = $this->createTemporaryDirectory('tool-availability');
        $path = PortableExecutable::plant($directory, 'mediainfo', PortableExecutable::SUBSYSTEM_GUI);
        $availability = ToolAvailabilityFactory::configured(['mediainfo' => $path]);
        $reason = 'MediaInfo at ' . $path . ' is the desktop application, not the command-line build Tabularr runs. It opens a window instead of writing its output.';

        self::assertFalse($availability->isAvailable(ExternalTool::MediaInfo));
        self::assertSame($path, $availability->guiFoundInstead(ExternalTool::MediaInfo));
        self::assertSame($reason, $availability->unavailableReason(ExternalTool::MediaInfo));
        self::assertSame($reason . ' ' . ToolAvailability::FIX_HINT, $availability->unavailableMessage(ExternalTool::MediaInfo));
    }

    public function testAMissingConfiguredProgramNamesThePathAndSeparatesTheFixFromTheDiagnosis(): void
    {
        $path = $this->createTemporaryDirectory('tool-availability') . '/missing-ffmpeg';
        $availability = ToolAvailabilityFactory::configured(['ffmpeg' => $path]);
        $reason = 'No executable exists at the path configured for FFmpeg (' . $path . ').';

        self::assertNull($availability->guiFoundInstead(ExternalTool::Ffmpeg));
        self::assertNull($availability->locate(ExternalTool::Ffmpeg));
        self::assertSame($reason, $availability->unavailableReason(ExternalTool::Ffmpeg));
        self::assertSame($reason . ' ' . ToolAvailability::FIX_HINT, $availability->unavailableMessage(ExternalTool::Ffmpeg));
    }

    public function testAProgramThatIsNotTheToolIsUnavailableWithWhatItAnswered(): void
    {
        $path = $this->programPrinting('ffmpeg', 'not a media tool');
        $availability = ToolAvailabilityFactory::configured(['ffmpeg' => $path], new VersionBannerCheck(new SettableMonotonicClock()));
        $reason = 'The program at ' . $path . ' is not FFmpeg. Asked for its version with `-version`, it answered "not a media tool".';

        self::assertFalse($availability->isAvailable(ExternalTool::Ffmpeg));
        self::assertNull($availability->location(ExternalTool::Ffmpeg));
        self::assertSame($reason, $availability->unavailableReason(ExternalTool::Ffmpeg));
        self::assertSame($reason . ' ' . ToolAvailability::FIX_HINT, $availability->unavailableMessage(ExternalTool::Ffmpeg));
    }

    public function testAProgramThatIsTheToolIsAvailable(): void
    {
        $path = $this->programPrinting('ffmpeg', 'ffmpeg version 7.1.5 Copyright 2000-2025 the FFmpeg developers');
        $availability = ToolAvailabilityFactory::configured(['ffmpeg' => $path], new VersionBannerCheck(new SettableMonotonicClock()));

        self::assertTrue($availability->isAvailable(ExternalTool::Ffmpeg));
        self::assertSame($path, $availability->locate(ExternalTool::Ffmpeg));
    }

    public function testEachToolIsAskedOnceAndOnlyWhenSomethingNeedsIt(): void
    {
        $ffmpeg = $this->programPrinting('ffmpeg', 'anything');
        $mkvmerge = $this->programPrinting('mkvmerge', 'anything');
        $identity = new class implements ToolIdentityCheck {
            /** @var list<string> */
            public array $asked = [];

            public function mismatch(ExternalTool $tool, string $path): ?string
            {
                $this->asked[] = $tool->value;

                return null;
            }
        };
        $availability = ToolAvailabilityFactory::configured(['ffmpeg' => $ffmpeg, 'mkvmerge' => $mkvmerge], $identity);

        self::assertTrue($availability->isAvailable(ExternalTool::Ffmpeg));
        self::assertTrue($availability->isAvailable(ExternalTool::Ffmpeg));
        self::assertSame($ffmpeg, $availability->locate(ExternalTool::Ffmpeg));

        self::assertSame(['ffmpeg'], $identity->asked);
    }

    /**
     * A copy Tabularr installed that an antivirus empties or deletes after the tools were found is
     * no longer the copy that runs, so Settings, Media Tools and Status stop saying that it is ready
     * and offer to install it again, and a copy put back is found again.
     */
    public function testAnInstalledProgramThatIsEmptiedOrDeletedIsNoLongerTheOneThatRuns(): void
    {
        $path = $this->programPrinting('mediainfo', 'MediaInfo Command line, MediaInfoLib - v26.10');
        $content = (string) file_get_contents($path);
        $availability = ToolAvailabilityFactory::over(ToolPaths::settings([]), ManagedTools::at(['mediainfo' => $path]));

        self::assertSame($path, $availability->locate(ExternalTool::MediaInfo), 'The installed copy runs.');

        self::assertNotFalse(file_put_contents($path, ''));
        self::assertNotSame($path, $availability->locate(ExternalTool::MediaInfo), 'An emptied copy does not run.');

        self::assertNotFalse(file_put_contents($path, $content));
        self::assertSame($path, $availability->locate(ExternalTool::MediaInfo), 'A copy put back runs again.');

        self::assertTrue(unlink($path));
        self::assertNotSame($path, $availability->locate(ExternalTool::MediaInfo), 'A deleted copy does not run.');
    }

    /** A script standing in for a tool, printing one line whatever it is asked. */
    private function programPrinting(string $name, string $line): string
    {
        $directory = $this->createTemporaryDirectory('tool-identity');
        if (DIRECTORY_SEPARATOR === '\\') {
            $path = $directory . '/' . $name . '.cmd';
            file_put_contents($path, "@echo off\r\necho " . $line . "\r\n");

            // The locator answers the path in the platform's own spelling.
            return str_replace('/', '\\', $path);
        }
        $path = $directory . '/' . $name;
        file_put_contents($path, "#!/bin/sh\necho '" . $line . "'\n");
        chmod($path, 0755);

        return $path;
    }
}
