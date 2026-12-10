<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Processors;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ProcessPriority;
use App\Core\Process\ToolAvailability;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Core\Utils\TempPathProvider;
use App\MediaProcessing\Pipeline\Models\HardwareDecoding;
use App\MediaProcessing\Pipeline\Models\IntegrityCheckOptions;
use App\MediaProcessing\Pipeline\Models\IntegrityCheckReport;
use App\MediaProcessing\Pipeline\Models\IntegrityTrackScope;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\VideoIntegrityChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FailsReads;
use Tests\Support\Process\NoCommandDeadline;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

/** Verifies the timeline step, the streamed decode diagnostics and the report, without a media tool. */
final class VideoIntegrityCheckerTest extends TestCase
{
    use FailsReads;
    use CreatesTemporaryDirectories;

    private string $scratchRoot = '';

    /** @return iterable<string, array{list<array{string,string}>,list<string>,bool,list<bool>}> */
    public static function diagnosticChunks(): iterable
    {
        yield 'clean output' => [[['progress', '']], [], false, [false]];
        yield 'blank lines' => [[['', " \r\n\n\t\n"]], [], false, [false]];
        yield 'ignored complete line' => [[['', " Harmless warning \r\n"]], ['harmless'], false, [false]];
        yield 'second ignored pattern' => [[['', "benign warning\n"]], ['unrelated', 'benign'], false, [false]];
        yield 'ignored split line' => [[['', 'har'], ['', "mless warning\n"]], ['harmless'], false, [false, false]];
        yield 'serious complete line' => [[['', "decode failure\n"]], ['harmless'], true, [true]];
        yield 'serious split line' => [[['', 'decode'], ['', " failure\n"]], [], true, [false, true]];
        yield 'ignored then serious in one chunk' => [[['', "harmless\ndecode failure\n"]], ['harmless'], true, [true]];
        yield 'serious then ignored in one chunk' => [[['', "decode failure\nharmless\n"]], ['harmless'], true, [true]];
        yield 'two ignored lines in one chunk' => [[['', "harmless\nharmless\n"]], ['harmless'], false, [false]];
        yield 'ignored then serious in separate chunks' => [[['', "harmless\n"], ['', "decode failure\n"]], ['harmless'], true, [false, true]];
        yield 'serious final fragment' => [[['', 'decode failure']], [], true, [false]];
        yield 'ignored final fragment' => [[['', 'harmless warning']], ['harmless'], false, [false]];
        yield 'blank final fragment' => [[['', '  ']], [], false, [false]];
    }

    /**
     * @param list<array{string,string}> $chunks
     * @param list<string> $ignored
     * @param list<bool> $stops
     */
    #[DataProvider('diagnosticChunks')]
    public function testDiagnosticsDetermineTheVerdictAndStopDecision(array $chunks, array $ignored, bool $damaged, array $stops): void
    {
        $runner = self::createMock(CommandRunner::class);
        $runner->expects(self::never())->method('run');
        $runner->expects(self::once())->method('runWatched')->willReturnCallback(
            static function (CommandLine $command, ?int $timeout, callable $onOutput, callable $shouldStop) use ($chunks, $stops): Result {
                self::assertFalse($shouldStop());
                foreach ($chunks as $index => [$stdout, $stderr]) {
                    $onOutput($stdout, $stderr);
                    self::assertSame($stops[$index], $shouldStop());
                }
                return Result::success();
            },
        );
        $runner->method('timedOut')->willReturn(false);

        $report = $this->report($this->checker($runner)->check(new TaskRunFile('/media/movie.mkv'), new IntegrityCheckOptions($ignored)));

        self::assertSame($damaged, $report->isDamaged());
    }

    public function testIgnoredLinesAreCountedAndTheFirstFewKept(): void
    {
        $runner = $this->decodingRunner("harmless 1\nharmless 2\nharmless 3\nharmless 4\n");

        $report = $this->report($this->checker($runner)->check(new TaskRunFile('/media/movie.mkv'), new IntegrityCheckOptions(['harmless'])));

        self::assertFalse($report->isDamaged());
        self::assertSame(4, $report->ignoredCount);
        self::assertSame(['harmless 1', 'harmless 2', 'harmless 3'], $report->ignoredSamples);
    }

    public function testAReportedErrorLeavesOutTheDecoderAddress(): void
    {
        $runner = $this->decodingRunner("[hevc @ 0x55da4783b7c0] Could not find ref with POC 12\n[in#0/matroska,webm @ 000001c781952340] File ended prematurely\n");

        $report = $this->report($this->checker($runner)->check(new TaskRunFile('/media/movie.mkv'), new IntegrityCheckOptions()));

        self::assertSame(['[hevc] Could not find ref with POC 12'], $report->errors);
    }

    public function testRunnerFailureWithoutDiagnosticsIsReturned(): void
    {
        $failure = Result::commandFailure('Decoder cannot start.');
        $runner = self::createStub(CommandRunner::class);
        $runner->method('runWatched')->willReturn($failure);
        $runner->method('timedOut')->willReturn(false);

        self::assertSame($failure, $this->checker($runner)->check(new TaskRunFile('/media/movie.mkv'), new IntegrityCheckOptions()));
    }

    public function testADiagnosticOutranksTheDecoderExitCode(): void
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('runWatched')->willReturnCallback(
            static function (CommandLine $command, ?int $timeout, callable $onOutput): Result {
                $onOutput('', "decode failure\n");
                return Result::commandFailure('Exit code 1.');
            },
        );
        $runner->method('timedOut')->willReturn(false);

        $report = $this->report($this->checker($runner)->check(new TaskRunFile('/media/movie.mkv'), new IntegrityCheckOptions()));

        self::assertSame('decode failure', $report->firstError());
    }

    public function testTimeoutTakesPrecedenceOverDecodeDiagnostics(): void
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('runWatched')->willReturnCallback(
            static function (CommandLine $command, ?int $timeout, callable $onOutput): Result {
                $onOutput('', "decode failure\n");
                return Result::commandFailure('Timed out.');
            },
        );
        $runner->method('timedOut')->willReturn(true);

        self::assertTrue($this->checker($runner)->check(new TaskRunFile('/media/movie.mkv'), new IntegrityCheckOptions())->isRuntimeFailure());
    }

    public function testTheDecodeCommandCarriesEveryOption(): void
    {
        $argv = [];
        $runner = $this->decodingRunner('', null, $argv);

        $options = new IntegrityCheckOptions(hardwareDecoding: HardwareDecoding::Cuda);
        $this->report($this->checker($runner)->check(new TaskRunFile('/media/movie.mkv'), $options));

        self::assertSame([
            'ffmpeg', '-v', 'error', '-nostats', '-err_detect', 'crccheck',
            '-hwaccel', 'cuda', '-hwaccel_output_format', 'cuda',
            '-fflags', '+genpts', '-i', '/media/movie.mkv',
            '-map', '0:V?', '-map', '0:a?',
            '-f', 'null', '-', '-progress',
        ], array_slice($argv, 0, 22));
        self::assertStringStartsWith($this->scratchRoot . '/', str_replace('\\', '/', $argv[22]));
        self::assertSame(['-stats_period', '5'], array_slice($argv, 23));
    }

    public function testTurningChecksumsOffAndNarrowingTracksChangeTheCommand(): void
    {
        $argv = [];
        $runner = $this->decodingRunner('', null, $argv);

        $options = new IntegrityCheckOptions(trackScope: IntegrityTrackScope::VideoOnly, checkAudioChecksums: false);
        $this->report($this->checker($runner)->check(new TaskRunFile('/media/movie.mkv'), $options));

        self::assertNotContains('-err_detect', $argv);
        $input = array_search('-i', $argv, true);
        self::assertIsInt($input);
        self::assertSame(['-i', '/media/movie.mkv', '-map', '0:V?', '-f'], array_slice($argv, $input, 5));
    }

    /**
     * ffmpeg's progress time stops at the mapped track that ends first, a still cover frame
     * included, so the decode reports how far it got and the timeline judges track ends.
     */
    public function testTheDecodeEndIsReportedButNotJudged(): void
    {
        $argv = [];
        $runner = $this->decodingRunner('', "out_time_us=1000000\nprogress=continue\nout_time_us=24000\nprogress=end\n", $argv, "format,2578.592000\n");

        $report = $this->report($this->checker($runner)->check(new TaskRunFile('/media/movie.mkv'), new IntegrityCheckOptions(durationToleranceSeconds: 5.0)));

        self::assertFalse($report->isDamaged());
        self::assertSame(0.024, $report->decodedSeconds);
        self::assertSame(2578.592, $report->durationSeconds);
    }

    public function testADecodeWithinTheToleranceIsClean(): void
    {
        $argv = [];
        $runner = $this->decodingRunner('', "out_time_us=2578000000\nprogress=end\n", $argv, "format,2578.592000\n");

        $report = $this->report($this->checker($runner)->check(new TaskRunFile('/media/movie.mkv'), new IntegrityCheckOptions(durationToleranceSeconds: 5.0)));

        self::assertFalse($report->isDamaged());
        self::assertSame(2578.0, $report->decodedSeconds);
    }

    public function testATimelineProbeFailureLeavesTheVerdictToTheDecode(): void
    {
        $argv = [];
        $runner = $this->decodingRunner('', "out_time_us=1000000\nprogress=end\n", $argv, null);

        $report = $this->report($this->checker($runner)->check(new TaskRunFile('/media/movie.mkv'), new IntegrityCheckOptions(durationToleranceSeconds: 5.0, timestampGapSeconds: 2.0)));

        self::assertFalse($report->isDamaged());
        self::assertNull($report->durationSeconds);
    }

    /**
     * A probe that never ran looked at nothing, so the file is not called clean. The runner is
     * the real one, because how a command ended is cleared with its output.
     */
    public function testAProbeThatNeverRanFailsTheCheck(): void
    {
        $missing = $this->createTemporaryDirectory('no-ffprobe') . '/ffprobe';
        $logger = self::createStub(LoggerInterface::class);
        $runner = new class (new SystemMonotonicClock(), $logger, ToolAvailabilityFactory::configured(), TempPathProviderFactory::under($this->createTemporaryDirectory('runner')), new NoCommandDeadline(), $missing) extends CommandRunner {
            public int $decodes = 0;

            public function __construct(SystemMonotonicClock $clock, LoggerInterface $logger, ToolAvailability $tools, TempPathProvider $temp, NoCommandDeadline $deadline, private readonly string $missing)
            {
                parent::__construct($clock, $logger, $tools, $temp, $deadline);
            }

            /** The probe as it starts once the program behind it is gone. */
            #[\Override]
            public function run(CommandLine $command, ?array $environment = null, bool $logDebug = true, ?int $timeoutSeconds = null, int $maxOutputBytes = SettingsRegistry::TOOL_OUTPUT_MAX_BYTES): Result
            {
                return parent::run(CommandLine::create($this->missing), $environment, $logDebug);
            }

            #[\Override]
            public function runWatched(CommandLine $command, ?int $timeoutSeconds, \Closure $onOutput, \Closure $shouldStop, ?array $environment = null, ProcessPriority $priority = ProcessPriority::Normal): Result
            {
                $this->decodes++;

                return Result::success();
            }
        };

        $result = $this->checker($runner)->check(new TaskRunFile('/media/movie.mkv'), new IntegrityCheckOptions(durationToleranceSeconds: 5.0));

        self::assertTrue($result->isCommandFailure());
        self::assertSame('The timestamps could not be read.', $result->getMessage());
        self::assertSame(0, $runner->decodes);
    }

    /** A probe that ends well and writes no list read no timestamps either. */
    public function testAProbeThatWroteNothingFailsTheCheck(): void
    {
        $runner = self::createMock(CommandRunner::class);
        $runner->method('run')->willReturn(Result::success());
        $runner->method('programRan')->willReturn(true);
        $runner->method('timedOut')->willReturn(false);
        $runner->expects(self::never())->method('runWatched');

        self::assertTrue($this->checker($runner)->check(new TaskRunFile('/media/movie.mkv'), new IntegrityCheckOptions(timestampGapSeconds: 2.0))->isFailure());
    }

    public function testATimestampBreakFailsTheFileBeforeTheDecode(): void
    {
        $probeArgv = [];
        $runner = self::createMock(CommandRunner::class);
        $runner->expects(self::never())->method('runWatched');
        $runner->expects(self::once())->method('run')->willReturnCallback(
            static function (CommandLine $command) use (&$probeArgv): Result {
                $probeArgv = $command->argv();
                self::writeAfter($probeArgv, '-o', "packet,0,0.000000,0.041000\npacket,0,0.041000,0.041000\npacket,0,12.500000,0.041000\nstream,0,video\nformat,600.000000\n");
                return Result::success();
            },
        );
        $runner->method('timedOut')->willReturn(false);

        $report = $this->report($this->checker($runner)->check(new TaskRunFile('/media/movie.mkv'), new IntegrityCheckOptions(timestampGapSeconds: 2.0)));

        self::assertSame(['The timestamps of video stream 0 skip 12.4 s at 0:00.'], $report->errors);
        self::assertContains('format=duration:stream=index,codec_type:packet=stream_index,pts_time,duration_time', $probeArgv);
        self::assertSame([], glob($this->scratchRoot . '/*/integrity-*') ?: [], 'scratch files must be removed');
    }

    public function testAShortTrackFailsTheFileBeforeTheDecode(): void
    {
        $runner = self::createMock(CommandRunner::class);
        $runner->expects(self::never())->method('runWatched');
        $runner->expects(self::once())->method('run')->willReturnCallback(
            static function (CommandLine $command): Result {
                self::writeAfter($command->argv(), '-o', "packet,0,1640.250000,0.041000
packet,1,322.500000,0.032000
stream,0,video
stream,1,audio
format,1640.292000\n");
                return Result::success();
            },
        );
        $runner->method('timedOut')->willReturn(false);

        $options = new IntegrityCheckOptions(durationToleranceSeconds: 5.0, timestampGapSeconds: 2.0);
        $report = $this->report($this->checker($runner)->check(new TaskRunFile('/media/movie.mkv'), $options));

        self::assertSame(['Audio stream 1 ends at 5:22 of 27:20.'], $report->errors);
        self::assertSame(1640.292, $report->durationSeconds);
    }

    public function testDurationToleranceAloneScansThePackets(): void
    {
        $probeArgv = [];
        $argv = [];
        $runner = $this->decodingRunner('', null, $argv, "format,10.000000\n", $probeArgv);

        $this->report($this->checker($runner)->check(new TaskRunFile('/media/movie.mkv'), new IntegrityCheckOptions(durationToleranceSeconds: 5.0)));

        self::assertSame(
            ['ffprobe', '-v', 'error', '-show_entries', 'format=duration:stream=index,codec_type:packet=stream_index,pts_time,duration_time', '-of', 'csv=p=1', '-o'],
            array_slice($probeArgv, 0, 8),
        );
    }

    public function testWithBothComparisonsOffNothingIsProbed(): void
    {
        $runner = self::createMock(CommandRunner::class);
        $runner->expects(self::never())->method('run');
        $runner->method('runWatched')->willReturn(Result::success());
        $runner->method('timedOut')->willReturn(false);

        self::assertFalse($this->report($this->checker($runner)->check(new TaskRunFile('/media/movie.mkv'), new IntegrityCheckOptions()))->isDamaged());
    }

    /**
     * A runner whose decode prints $stderr and writes $progress into the progress file, and
     * whose probe writes $probeCsv, or fails when it is null.
     *
     * @param list<string> $argv
     * @param list<string> $probeArgv
     */
    private function decodingRunner(string $stderr, ?string $progress = null, array &$argv = [], ?string $probeCsv = null, array &$probeArgv = []): CommandRunner
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('runWatched')->willReturnCallback(
            static function (CommandLine $command, ?int $timeout, callable $onOutput) use ($stderr, $progress, &$argv): Result {
                $argv = $command->argv();
                if ($progress !== null) {
                    self::writeAfter($argv, '-progress', $progress);
                }
                if ($stderr !== '') {
                    $onOutput('', $stderr);
                }
                return Result::success();
            },
        );
        $runner->method('run')->willReturnCallback(
            static function (CommandLine $command) use ($probeCsv, &$probeArgv): Result {
                $probeArgv = $command->argv();
                if ($probeCsv === null) {
                    return Result::commandFailure('Invalid data found when processing input.');
                }
                self::writeAfter($probeArgv, '-o', $probeCsv);
                return Result::success();
            },
        );
        $runner->method('timedOut')->willReturn(false);
        $runner->method('programRan')->willReturn(true);

        return $runner;
    }

    /** @param list<string> $argv */
    private static function writeAfter(array $argv, string $flag, string $contents): void
    {
        $index = array_search($flag, $argv, true);
        self::assertIsInt($index);
        file_put_contents($argv[$index + 1], $contents);
    }

    /** @param Result<IntegrityCheckReport> $result */
    private function report(Result $result): IntegrityCheckReport
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
        return $result->getValue();
    }

    /** Builds a checker with disposable scratch and a fake runner. */
    private function checker(CommandRunner $runner): VideoIntegrityChecker
    {
        $logger = self::createStub(LoggerInterface::class);
        $this->scratchRoot = str_replace('\\', '/', $this->createTemporaryDirectory('integrity-streams'));
        return new VideoIntegrityChecker(
            $logger,
            new ResultHandler($logger),
            $runner,
            ToolPaths::offPath(),
            TempPathProviderFactory::under($this->scratchRoot),
        );
    }

    /** A timeline cut short by a failed read is no timeline, so the file is not called intact by it. */
    public function testATimelineThatCannotBeReadFailsTheCheck(): void
    {
        $runner = self::createMock(CommandRunner::class);
        $runner->method('run')->willReturnCallback(function (CommandLine $command): Result {
            $argv = $command->argv();
            $index = array_search('-o', $argv, true);
            self::assertIsInt($index);
            $this->failReads($argv[$index + 1], "format,600.000000\n");

            return Result::success();
        });
        $runner->method('programRan')->willReturn(true);
        $runner->method('timedOut')->willReturn(false);
        $runner->expects(self::never())->method('runWatched');

        $result = $this->checker($runner)->check(new TaskRunFile('/media/movie.mkv'), new IntegrityCheckOptions(timestampGapSeconds: 2.0));
        $this->letReadsThrough();

        self::assertTrue($result->isFailure());
        self::assertSame('The timestamps could not be read.', $result->getMessage());
        self::assertStringStartsWith("The timeline could not be read\n", $result->getCause()?->getMessage() ?? '');
    }
}
