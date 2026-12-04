<?php

declare(strict_types=1);

namespace Tests\Integration\MediaProcessing\Pipeline;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaProcessing\Metadata\Analyzers\SubtitleContainerAnalyzer;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\TrackEditOutputVerifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Mp4StreamCopyFactory;
use Tests\Support\Process\NoCommandDeadline;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

/**
 * What the Probe Distance from End option of Check Video Truncation catches, measured with the
 * real FFmpeg on a generated video.
 *
 * The option's description says that the check catches a file that is missing more than the
 * distance of its end, so a larger distance catches fewer files. The fixture is a 20 second
 * MKV whose header states 20 seconds, and a copy cut to its first half, which still states
 * 20 seconds but holds about 10. A distance shorter than the missing part finds no frame and
 * flags the copy, a distance longer than it finds a frame and passes the copy, and the whole
 * file passes at every distance.
 */
final class TruncationProbeDistanceToolsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private static string $fixtures = '';

    public static function setUpBeforeClass(): void
    {
        self::$fixtures = sys_get_temp_dir() . '/truncation-probe-' . bin2hex(random_bytes(6));
        mkdir(self::$fixtures, 0777, true);
        $whole = self::$fixtures . '/whole.mkv';
        $process = new Process([
            'ffmpeg', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'lavfi', '-i', 'testsrc=s=64x64:d=20:r=10',
            '-c:v', 'libx264', '-g', '10', '-pix_fmt', 'yuv420p', $whole,
        ]);
        $process->setTimeout(60);
        self::assertSame(0, $process->run(), $process->getErrorOutput());
        $bytes = (string) file_get_contents($whole);
        file_put_contents(self::$fixtures . '/cut.mkv', substr($bytes, 0, intdiv(strlen($bytes), 2)));
    }

    public static function tearDownAfterClass(): void
    {
        foreach (glob(self::$fixtures . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir(self::$fixtures);
    }

    /** @return iterable<string, array{string, float, bool}> */
    public static function distances(): iterable
    {
        yield 'cut file, 2 s, shorter than the missing 10 s' => ['cut.mkv', 2.0, true];
        yield 'cut file, 8 s, shorter than the missing 10 s' => ['cut.mkv', 8.0, true];
        yield 'cut file, 12 s, longer than the missing 10 s' => ['cut.mkv', 12.0, false];
        yield 'cut file, 15 s, longer than the missing 10 s' => ['cut.mkv', 15.0, false];
        yield 'whole file, 0.5 s' => ['whole.mkv', 0.5, false];
        yield 'whole file, 15 s' => ['whole.mkv', 15.0, false];
    }

    #[DataProvider('distances')]
    public function testAFileIsFlaggedOnlyWhenItIsMissingMoreThanTheProbeDistance(string $name, float $distance, bool $flagged): void
    {
        $result = $this->processor()->isTruncated($this->file(self::$fixtures . '/' . $name), $distance);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($flagged, $result->getValue());
    }

    /** Every distance flags a subset of what a shorter distance flags, so a larger one never catches more. */
    public function testALargerDistanceNeverCatchesAFileThatASmallerOneLetPass(): void
    {
        $processor = $this->processor();
        $previous = true;
        foreach ([1.0, 4.0, 8.0, 12.0, 16.0] as $distance) {
            $flagged = $processor->isTruncated($this->file(self::$fixtures . '/cut.mkv'), $distance)->getValue();
            self::assertFalse($flagged && !$previous, "{$distance} s flagged the file that a shorter distance passed");
            $previous = $flagged;
        }
        self::assertFalse($previous, 'the longest distance still flagged the cut file');
    }

    private function processor(): FfmpegProcessor
    {
        $logger = new SpyLogger();
        $handler = new ResultHandler($logger);
        $tempPaths = TempPathProviderFactory::under($this->createTemporaryDirectory('truncation-probe-scratch'), 'probe');
        $runner = new CommandRunner(new SystemMonotonicClock(), $logger, ToolAvailabilityFactory::configured(), $tempPaths, new NoCommandDeadline());

        return new FfmpegProcessor(
            $logger,
            $handler,
            self::createStub(FileInstaller::class),
            self::createStub(OutputTempPathProvider::class),
            $tempPaths,
            $runner,
            self::createStub(SubtitleContainerAnalyzer::class),
            ToolPaths::offPath(),
            self::createStub(TrackEditOutputVerifier::class),
            streamCopy: Mp4StreamCopyFactory::unchanged(),
        );
    }

    private function file(string $path): TaskRunFile
    {
        $file = self::createStub(TaskRunFile::class);
        $file->method('getRealPath')->willReturn($path);
        $file->method('getExtension')->willReturn('mkv');

        return $file;
    }
}
