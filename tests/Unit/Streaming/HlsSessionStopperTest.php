<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ResultHandler;
use App\Streaming\HlsProcessSupervisor;
use App\Streaming\HlsSessionStopper;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Ending the conversions of one file, which Accept and Reject on the Staged Files page do for
 * a staged output, so no session of an output outlives it.
 */
final class HlsSessionStopperTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('hls-stopper');
    }

    public function testStoppingASubjectEndsOnlyItsOwnSessions(): void
    {
        $mine = [
            $this->session('st5o0_0_a_snone_bfull'),
            $this->session('st5o0_1_b_s2_bpreview_vh264'),
            $this->session('st5o1_0_c_snone_bfull'),
        ];
        $others = [
            $this->session('st55o0_0_d_snone_bfull'),
            $this->session('st5o10_0_e_snone_bfull'),
            $this->session('5_0_f_snone_bfull'),
            $this->session('tc5_0_g_snone_bfull'),
        ];

        $stopped = $this->stopper()->stopSubjects(['st5o0', 'st5o1']);

        self::assertSame(3, $stopped);
        foreach ($mine as $dir) {
            self::assertFileDoesNotExist($dir . '/seg_00000.ts', $dir);
            self::assertFileDoesNotExist($dir . '/playlist.m3u8', $dir);
            self::assertFileExists($dir . '/' . HlsProcessSupervisor::CANCELLATION_FILE, $dir);
        }
        foreach ($others as $dir) {
            self::assertFileExists($dir . '/seg_00000.ts', $dir);
            self::assertFileDoesNotExist($dir . '/' . HlsProcessSupervisor::CANCELLATION_FILE, $dir);
        }
    }

    /** A folder of the transcode directory a person made is never touched, even when its name starts like a key. */
    public function testAFolderThatIsNoSessionIsLeftAlone(): void
    {
        $folder = $this->root . '/st5o0_notes';
        mkdir($folder);
        file_put_contents($folder . '/keep.txt', 'mine');

        self::assertSame(0, $this->stopper()->stopSubjects(['st5o0']));
        self::assertFileExists($folder . '/keep.txt');
    }

    public function testNoSubjectsStopsNothing(): void
    {
        $dir = $this->session('st5o0_0_a_snone_bfull');

        self::assertSame(0, $this->stopper()->stopSubjects([]));
        self::assertFileExists($dir . '/seg_00000.ts');
    }

    public function testAMissingRootStopsNothing(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getTranscodeHlsDir')->willReturn($this->root . '/missing');

        self::assertSame(0, (new HlsSessionStopper($config, $this->supervisor()))->stopSubjects(['st5o0']));
    }

    /** Windows refuses to move a video that ffmpeg still reads, so its conversions end before a task replaces it. */
    public function testOnWindowsAVideoIsFreedBeforeItsNewVersionTakesItsPlace(): void
    {
        $mine = $this->session('5_0_f_snone_bfull');
        $others = [$this->session('55_0_a_snone_bfull'), $this->session('st5o0_0_b_snone_bfull')];

        $this->stopper(HostPlatform::Windows)->freeForReplacement(5);

        self::assertFileExists($mine . '/' . HlsProcessSupervisor::CANCELLATION_FILE);
        self::assertFileDoesNotExist($mine . '/seg_00000.ts');
        foreach ($others as $dir) {
            self::assertFileExists($dir . '/seg_00000.ts', $dir);
        }
    }

    /** Linux and macOS move a file that is being read, so the player goes on there. */
    public function testOnLinuxAndMacOsThePlayerGoesOn(): void
    {
        $dir = $this->session('5_0_f_snone_bfull');

        $this->stopper(HostPlatform::Linux)->freeForReplacement(5);
        $this->stopper(HostPlatform::MacOs)->freeForReplacement(5);

        self::assertFileExists($dir . '/seg_00000.ts');
        self::assertFileDoesNotExist($dir . '/' . HlsProcessSupervisor::CANCELLATION_FILE);
    }

    private function stopper(?HostPlatform $host = null): HlsSessionStopper
    {
        $config = self::createStub(Config::class);
        $config->method('getTranscodeHlsDir')->willReturn($this->root);

        return new HlsSessionStopper($config, $this->supervisor(), $host);
    }

    private function supervisor(): HlsProcessSupervisor
    {
        return new HlsProcessSupervisor(new ResultHandler(self::createStub(LoggerInterface::class)));
    }

    private function session(string $name): string
    {
        $dir = $this->root . '/' . $name;
        mkdir($dir);
        file_put_contents($dir . '/seg_00000.ts', 'segment');
        file_put_contents($dir . '/playlist.m3u8', '#EXTM3U');

        return $dir;
    }
}
