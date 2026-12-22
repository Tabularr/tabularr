<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Loudness;

use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStops;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Loudness\LoudnessMeter;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\ToolPaths;

/**
 * The meter reads FFmpeg's momentary loudness of each 100-millisecond step from standard output and
 * the peak and the sample count from its log, leaves out the steps that are no whole 400-millisecond
 * block, and names a channel layout to FFmpeg when a decoder left it unknown. The output here is the
 * shape FFmpeg 7.1 gave on lab guest 1404 with `-loglevel level+info`.
 */
final class LoudnessMeterTest extends TestCase
{
    /** @var list<list<string>> */
    private array $commands = [];

    public function testTheBlocksStartAtTheFirstWholeBlockAndEndAtTheLastWholeStep(): void
    {
        // Seven steps of 4,800 samples and a short eighth, so blocks end after steps 4 to 7.
        $stdout = self::steps([-30.0, -25.0, -21.0, -20.0, -19.5, -20.5, -21.0, -99.0]);
        $log = self::log(peakDb: '-0.099970', samples: 7 * 4800 + 1200);

        $reading = $this->meter([[$stdout, $log, true]])->measure('/music/song.flac');

        self::assertTrue($reading->isSuccess());
        self::assertSame([-20.0, -19.5, -20.5, -21.0], $reading->getValue()->blocks);
        self::assertEqualsWithDelta(0.988556, $reading->getValue()->peak, 0.000001);
        self::assertSame(0, $reading->getValue()->decodeErrors);
        $chain = $this->commands[0][array_search('-af', $this->commands[0], true) + 1];
        self::assertStringContainsString('aresample=48000,asetnsamples=n=4800:p=0', $chain);
        self::assertStringContainsString("file='pipe\\:1'", $chain);
        self::assertSame(['-map', '0:a:0'], array_slice($this->commands[0], (int) array_search('-map', $this->commands[0], true), 2));
    }

    public function testSilentStepsAndErrorsWhileDecodingAreCounted(): void
    {
        $stdout = self::steps([-120.0, -120.0, -120.0, -120.0, -120.0]) . "lavfi.r128.M=-inf\n";
        $log = "[mp3float @ 0x1] [error] Header missing\n[mp3float @ 0x1] [error] Header missing\n" . self::log(peakDb: '-inf', samples: 6 * 4800);

        $reading = $this->meter([[$stdout, $log, true]])->measure('/music/song.mp3');

        self::assertTrue($reading->isSuccess());
        self::assertSame([-120.0, -120.0, -INF], $reading->getValue()->blocks);
        self::assertSame(0.0, $reading->getValue()->peak);
        self::assertSame(2, $reading->getValue()->decodeErrors);
        self::assertNull($reading->getValue()->loudness());
    }

    public function testAnUnknownLayoutIsNamedAndMeasuredAgain(): void
    {
        $refusal = "[aist#0:0/speex @ 0x1] [warning] Guessed Channel Layout: mono\n[Parsed_aresample_2 @ 0x2] [error] Unknown channel layouts not supported, try specifying a channel layout using 'aformat=channel_layouts=something'.\n";

        $reading = $this->meter([['', $refusal, false], [self::steps([-20.0, -20.0, -20.0, -20.0]), self::log('-3.0', 4 * 4800), true]])->measure('/music/song.spx');

        self::assertTrue($reading->isSuccess());
        self::assertCount(2, $this->commands);
        self::assertStringContainsString('aresample=48000:ochl=mono,', implode(' ', $this->commands[1]));
        self::assertSame([-20.0], $reading->getValue()->blocks);
    }

    public function testAFailureNamesFfmpegsReason(): void
    {
        $reading = $this->meter([['', "[in#0 @ 0x1] [error] Error opening input: Invalid data found when processing input\n", false]])->measure('/music/song.flac');

        self::assertTrue($reading->isFailure());
        self::assertStringContainsString('Error opening input: Invalid data found when processing input', $reading->getMessage());
    }

    public function testAReadATimeLimitEndedStillNamesTheLimit(): void
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturn(Result::commandFailure('Not started')->withFailureReason(RunStop::TimeLimit));

        $reading = (new LoudnessMeter($runner, ToolPaths::offPath(), new ResultHandler(new SpyLogger())))->measure('/music/song.flac');

        self::assertSame(RunStop::TimeLimit, WorkStops::in($reading));
    }

    /**
     * The momentary loudness lines ametadata prints, one frame each.
     *
     * @param list<float> $values
     */
    private static function steps(array $values): string
    {
        $out = '';
        foreach ($values as $index => $value) {
            $out .= 'frame:' . $index . '    pts:' . ($index * 4800) . '  pts_time:' . ($index / 10) . "\nlavfi.r128.M=" . sprintf('%.3f', $value) . "\n";
        }

        return $out;
    }

    private static function log(string $peakDb, int $samples): string
    {
        return "[Parsed_astats_1 @ 0x55d] [info] Overall\n[Parsed_astats_1 @ 0x55d] [info] Peak level dB: {$peakDb}\n"
            . "[Parsed_astats_4 @ 0x56e] [info] Overall\n[Parsed_astats_4 @ 0x56e] [info] Number of samples: {$samples}\n";
    }

    /** @param list<array{0: string, 1: string, 2: bool}> $runs Each run's standard output, log, and success. */
    private function meter(array $runs): LoudnessMeter
    {
        $this->commands = [];
        $current = ['', '', false];
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(function (CommandLine $command) use (&$runs, &$current): Result {
            $this->commands[] = $command->argv();
            $current = array_shift($runs) ?? ['', '', false];

            return $current[2] ? Result::success() : Result::commandFailure('ffmpeg exited with 1');
        });
        $runner->method('stdout')->willReturnCallback(static function () use (&$current): string {
            return $current[0];
        });
        $runner->method('output')->willReturnCallback(static function () use (&$current): string {
            return $current[0] . $current[1];
        });

        return new LoudnessMeter($runner, ToolPaths::offPath(), new ResultHandler(new SpyLogger()));
    }
}
