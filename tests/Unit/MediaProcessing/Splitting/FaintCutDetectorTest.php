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
