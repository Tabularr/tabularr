<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Config\SettingsRegistry;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolAvailability;
use App\Core\Process\ToolIdentityCheck;
use App\Core\Process\VersionBannerCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\ManagedTools;
use Tests\Support\PortableExecutable;
use Tests\Support\Process\CountingManagedToolLocations;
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
        $clock = new SettableMonotonicClock();
        $availability = ToolAvailabilityFactory::over(ToolPaths::settings([]), ManagedTools::at(['mediainfo' => $path]), clock: $clock);

        self::assertSame($path, $availability->locate(ExternalTool::MediaInfo), 'The installed copy runs.');

        self::assertNotFalse(file_put_contents($path, ''));
        $clock->advance(SettingsRegistry::TOOL_FILES_CHECK_SECONDS);
        self::assertNotSame($path, $availability->locate(ExternalTool::MediaInfo), 'An emptied copy does not run.');

        self::assertNotFalse(file_put_contents($path, $content));
        $clock->advance(SettingsRegistry::TOOL_FILES_CHECK_SECONDS);
        self::assertSame($path, $availability->locate(ExternalTool::MediaInfo), 'A copy put back runs again.');

        self::assertTrue(unlink($path));
        $clock->advance(SettingsRegistry::TOOL_FILES_CHECK_SECONDS);
        self::assertNotSame($path, $availability->locate(ExternalTool::MediaInfo), 'A deleted copy does not run.');
    }

    /**
     * The page names the command that installs a tool with the system's own packages, and nothing
     * tells Tabularr that the command ran, so a tool that was missing is looked for again.
     */
    public function testAToolInstalledWithThePackageManagerIsFoundWithoutARestart(): void
    {
        $bin = $this->createTemporaryDirectory('tool-availability-path');
        $before = (string) getenv('PATH');
        putenv('PATH=' . $bin);
        try {
            $clock = new SettableMonotonicClock();
            $availability = ToolAvailabilityFactory::over(ToolPaths::settings([]), clock: $clock);
            self::assertFalse($availability->isAvailable(ExternalTool::Tesseract));

            $program = $this->programPrinting('tesseract', 'tesseract 5.5.6');
            self::assertTrue(copy($program, $bin . '/' . basename($program)));
            chmod($bin . '/' . basename($program), 0o755);
            self::assertFalse($availability->isAvailable(ExternalTool::Tesseract), 'The questions of one moment read the folders once.');

            $clock->advance(SettingsRegistry::TOOL_FOLDERS_CHECK_SECONDS);
            self::assertTrue($availability->isAvailable(ExternalTool::Tesseract), $availability->unavailableReason(ExternalTool::Tesseract));
        } finally {
            putenv('PATH=' . $before);
        }
    }

    /**
     * A page asks whether each tool can run dozens of times, and on Windows every look at a
     * program's file costs time, so the programs Tabularr installed are looked at once in a
     * moment rather than once per question, and again once the moment has passed.
     */
    public function testTheQuestionsOfOneMomentLookAtTheInstalledProgramsOnce(): void
    {
        $path = $this->programPrinting('mediainfo', 'MediaInfo Command line, MediaInfoLib - v26.10');
        $managed = new CountingManagedToolLocations(['mediainfo' => $path]);
        $clock = new SettableMonotonicClock();
        $availability = ToolAvailabilityFactory::over(ToolPaths::settings([]), $managed, clock: $clock);

        self::assertTrue($availability->isAvailable(ExternalTool::MediaInfo));
        $first = $managed->asked;
        for ($question = 0; $question < 20; $question++) {
            $availability->isAvailable(ExternalTool::MediaInfo);
            $availability->unavailableReason(ExternalTool::Ffmpeg);
        }
        self::assertSame($first, $managed->asked, 'The questions of the same moment look at nothing again.');

        $clock->advance(SettingsRegistry::TOOL_FILES_CHECK_SECONDS);
        $availability->isAvailable(ExternalTool::MediaInfo);
        self::assertGreaterThan($first, $managed->asked, 'A later moment looks at the programs again.');
    }

    /**
     * A program on the PATH or at a path a person typed that is emptied after it was found is no
     * longer the one that runs, and says it is an empty file rather than that it is missing, the
     * same as the copy Tabularr installed.
     *
     * @return iterable<string, array{bool}>
     */
    public static function placesAProgramIsFound(): iterable
    {
        yield 'on the PATH' => [true];
        yield 'at a typed path' => [false];
    }

    #[DataProvider('placesAProgramIsFound')]
    public function testAProgramThatIsEmptiedAfterItRanSaysItIsAnEmptyFile(bool $onThePath): void
    {
        $path = $this->programPrinting('mediainfo', 'MediaInfo Command line, MediaInfoLib - v26.10');
        $previousPath = getenv('PATH');
        if ($onThePath) {
            putenv('PATH=' . dirname($path));
        }
        try {
            $clock = new SettableMonotonicClock();
            $availability = ToolAvailabilityFactory::over(
                ToolPaths::settings($onThePath ? [] : ['mediainfo' => $path]),
                ManagedTools::none(),
                new VersionBannerCheck(new SettableMonotonicClock()),
                $clock,
            );
            self::assertTrue($availability->isAvailable(ExternalTool::MediaInfo), 'The program runs.');

            self::assertNotFalse(file_put_contents($path, ''));
            $clock->advance(SettingsRegistry::TOOL_FILES_CHECK_SECONDS);

            self::assertFalse($availability->isAvailable(ExternalTool::MediaInfo), 'An emptied program does not run.');
            self::assertFalse($availability->isNotInstalled(ExternalTool::MediaInfo), 'It is there, so it is not missing.');
            self::assertSame(
                'The MediaInfo program at ' . $availability->emptyProgram(ExternalTool::MediaInfo) . ' is an empty file, so it cannot run.',
                $availability->unavailableReason(ExternalTool::MediaInfo),
            );
            self::assertSame(realpath($path), realpath((string) $availability->emptyProgram(ExternalTool::MediaInfo)));
        } finally {
            putenv('PATH=' . (is_string($previousPath) ? $previousPath : ''));
        }
    }

    /** The copy Tabularr installed that an antivirus emptied says so, rather than that it is not installed. */
    public function testAnEmptiedInstalledCopySaysItIsAnEmptyFile(): void
    {
        $path = $this->programPrinting('mediainfo', 'MediaInfo Command line, MediaInfoLib - v26.10');
        $previousPath = getenv('PATH');
        putenv('PATH=' . $this->createTemporaryDirectory('tool-availability-empty-path'));
        try {
            $availability = ToolAvailabilityFactory::over(ToolPaths::settings([]), ManagedTools::at(['mediainfo' => $path]));
            self::assertNotFalse(file_put_contents($path, ''));

            self::assertFalse($availability->isAvailable(ExternalTool::MediaInfo));
            self::assertFalse($availability->isNotInstalled(ExternalTool::MediaInfo));
            self::assertSame($path, $availability->emptyProgram(ExternalTool::MediaInfo));
            self::assertSame(
                'The MediaInfo program at ' . $path . ' is an empty file, so it cannot run.',
                $availability->unavailableReason(ExternalTool::MediaInfo),
            );
        } finally {
            putenv('PATH=' . (is_string($previousPath) ? $previousPath : ''));
        }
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
