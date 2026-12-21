<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Splitting\FaintCutDetector;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

final class FaintCutDetectorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $file;

    protected function setUp(): void
    {
        $this->file = $this->createTemporaryFile('faint', 'episodes.mkv');
    }

    public function testItReadsNearlyBlackScreensAndTheSceneChangesDuringASilenceAtTheirTimesInTheFile(): void
    {
        $argv = [];
        $detector = $this->detector(implode("\n", [
            '  Stream #0:1(eng): Audio: aac (LC), 48000 Hz, stereo, fltp (default)',
            '[scdet @ 0x1] lavfi.scd.score: 24.093, lavfi.scd.time: 3.705',
            '[silencedetect @ 0x2] silence_start: 15.053521',
            '[silencedetect @ 0x2] silence_end: 15.738417 | silence_duration: 0.684896',
            '[scdet @ 0x1] lavfi.scd.score: 49.134, lavfi.scd.time: 15.633',
            '[blackdetect @ 0x3] black_start:15.633 black_end:15.675 black_duration:0.042',
            '[silencedetect @ 0x2] silence_start: 28.5',
            '[scdet @ 0x1] lavfi.scd.score: 31.916, lavfi.scd.time: 28.771',
        ]), $argv);

        $found = $detector->detect($this->file, 660.0, 690.0, 2);

        self::assertTrue($found->isSuccess());
        $cuts = $found->getValue();
        self::assertSame([[675.633, 675.675]], array_map(static fn(array $black): array => [round($black[0], 3), round($black[1], 3)], $cuts->blacks));
        // The scene change at 3.705 is in no silence, and the silence still running when the
        // window ends holds the one at 28.771.
        self::assertSame([675.633, 688.771], array_map(static fn(float $time): float => round($time, 3), $cuts->sceneChanges));
        $line = implode(' ', $argv);
        self::assertStringContainsString('-ss 660 -i ' . $this->file . ' -t 30', $line);
        self::assertStringContainsString('scale=iw/2:-1,blackdetect=d=0.04:pic_th=0.9:pix_th=0.15,scdet=threshold=20', $line);
        self::assertStringContainsString('-af silencedetect=noise=-45dB:d=0.25', $line);
    }

    /**
     * A nearly black screen marks a break only where the sound is silent too, as a scene change
     * does, because one heard over sound is most often a dark scene inside an episode. Every one is
     * still drawn on the timeline.
     */
    public function testANearlyBlackScreenMarksABreakOnlyDuringASilence(): void
    {
        $argv = [];
        $detector = $this->detector(implode("\n", [
            '  Stream #0:1(eng): Audio: aac (LC), 48000 Hz, stereo, fltp (default)',
            '[blackdetect @ 0x3] black_start:4.0 black_end:4.2 black_duration:0.2',
            '[silencedetect @ 0x2] silence_start: 15.1',
            '[blackdetect @ 0x3] black_start:15.5 black_end:15.6 black_duration:0.1',
            '[silencedetect @ 0x2] silence_end: 15.4 | silence_duration: 0.3',
            '[blackdetect @ 0x3] black_start:20.0 black_end:20.1 black_duration:0.1',
        ]), $argv);

        $cuts = $detector->detect($this->file, 660.0, 690.0, 2)->getValue();

        self::assertCount(3, $cuts->blacks, 'Every nearly black screen is drawn.');
        // The one at 15.5 starts 0.1 s after the silence ends, within the margin a scene change has.
        self::assertSame([[675.5, 675.6]], array_map(static fn(array $black): array => [round($black[0], 3), round($black[1], 3)], $cuts->silentBlacks));
    }

    /** A file with no sound has no silence, so every nearly black screen in it still marks a break. */
    public function testInAFileWithNoSoundEveryNearlyBlackScreenMarksABreak(): void
    {
        $argv = [];
        $detector = $this->detector(implode("\n", [
            '  Stream #0:0: Video: h264 (High), yuv420p(progressive), 1280x720, 24 fps',
            '[blackdetect @ 0x3] black_start:4.0 black_end:4.2 black_duration:0.2',
            '[blackdetect @ 0x3] black_start:20.0 black_end:20.1 black_duration:0.1',
        ]), $argv);

        $cuts = $detector->detect($this->file, 660.0, 690.0, 2)->getValue();

        self::assertSame($cuts->blacks, $cuts->silentBlacks);
        self::assertCount(2, $cuts->silentBlacks);
    }

    public function testAFailedRunIsAFailure(): void
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturn(Result::commandFailure('No such filter: scdet'));
        $detector = new FaintCutDetector($runner, self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class), ToolPaths::offPath());

        self::assertTrue($detector->detect($this->file, 0.0, 30.0, 2)->isFailure());
    }

    /** @param list<string> $argv */
    private function detector(string $output, array &$argv): FaintCutDetector
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('output')->willReturn($output);
        $runner->method('run')->willReturnCallback(static function (CommandLine $command) use (&$argv): Result {
            $argv = $command->argv();

            return Result::success();
        });

        return new FaintCutDetector($runner, self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class), ToolPaths::offPath());
    }
}
