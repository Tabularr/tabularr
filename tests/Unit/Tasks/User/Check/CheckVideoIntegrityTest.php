<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Check;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\HardwareDecoding;
use App\MediaProcessing\Pipeline\Models\IntegrityCheckOptions;
use App\MediaProcessing\Pipeline\Models\IntegrityCheckReport;
use App\MediaProcessing\Pipeline\Models\IntegrityTrackScope;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\VideoIntegrityChecker;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Check\CheckVideoIntegrity;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;

/**
 * The task only reads files, so what is asserted here is the options it hands the checker
 * and the outcome it records for each verdict.
 */
#[AllowMockObjectsWithoutExpectations]
final class CheckVideoIntegrityTest extends TestCase
{
    /** @var list<IntegrityCheckOptions> */
    private array $calls = [];

    /** @param array<string, mixed> $options */
    private function check(array $options): IntegrityCheckOptions
    {
        $this->calls = [];

        $checker = self::createStub(VideoIntegrityChecker::class);
        $checker->method('check')->willReturnCallback(
            function (TaskRunFile $item, IntegrityCheckOptions $options): Result {
                $this->calls[] = $options;
                return Result::successWithObject(new IntegrityCheckReport());
            },
        );

        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        self::assertTrue($this->task($checker, $runOptions)->processItem(new TaskRunFile('/library/Show/S01E01.mkv'))->isSuccess());
        self::assertCount(1, $this->calls, 'the run must have reached the integrity check');

        return $this->calls[0];
    }

    private function task(VideoIntegrityChecker $checker, TaskRunOptions $runOptions, bool $dryRun = false): CheckVideoIntegrity
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => $dryRun]));

        return new CheckVideoIntegrity(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $checker,
            $runOptions,
        );
    }

    /** @return array<int|string, mixed> */
    private static function taskDefaults(): array
    {
        return (new \ReflectionClass(CheckVideoIntegrity::class))->getAttributes(Task::class)[0]->newInstance()->defaults;
    }

    /** FFprobe reads the timestamps, so a machine without it is refused before a file reads clean. */
    public function testFfmpegAndFfprobeAreBothRequired(): void
    {
        $task = (new \ReflectionClass(CheckVideoIntegrity::class))->getAttributes(Task::class)[0]->newInstance();

        self::assertSame([ExternalTool::Ffmpeg, ExternalTool::Ffprobe], $task->requiredTools);
    }

    // ignored_error_patterns

    public function testTheDefaultIgnoresTheTwoKnownHarmlessErrors(): void
    {
        self::assertSame(
            ['non monotonically increasing dts', 'quant_step_size larger than huff_lsbs'],
            $this->check([])->ignoredErrorPatterns,
        );
    }

    public function testTheOptionReplacesTheIgnoredPatterns(): void
    {
        self::assertSame(['co located pocs unavailable'], $this->check(['ignored_error_patterns' => ['co located pocs unavailable']])->ignoredErrorPatterns);
    }

    /** Matching is `stripos`, and the list is folded anyway so the checker gets a predictable list. */
    public function testPatternsAreTrimmedAndLowercased(): void
    {
        self::assertSame(['co located pocs unavailable'], $this->check(['ignored_error_patterns' => ['  Co Located POCs Unavailable  ', '']])->ignoredErrorPatterns);
    }

    /** An empty list is a real answer that makes every error count, rather than an accident to undo. */
    public function testClearingThePatternsMeansEveryErrorCountsRatherThanRestoringTheDefault(): void
    {
        self::assertSame([], $this->check(['ignored_error_patterns' => []])->ignoredErrorPatterns);
    }

    // file_time_limit_seconds

    public function testTheDefaultPerFileTimeoutIsTwoHours(): void
    {
        self::assertSame(7200, self::taskDefaults()['file_time_limit_seconds']);
    }

    public function testTheTimeLimitIsNotATaskField(): void
    {
        $attribute = (new \ReflectionClass(CheckVideoIntegrity::class))->getAttributes(Task::class)[0]->newInstance();
        self::assertNotContains('integrity_timeout_seconds', array_column($attribute->optionsSchema, 'key'));
    }

    // hardware_decoding

    public function testTheDefaultDecoderIsSoftware(): void
    {
        self::assertSame('none', self::taskDefaults()['hardware_decoding']);
        self::assertSame(HardwareDecoding::Software, $this->check([])->hardwareDecoding);
    }

    public function testTheDecoderOptionReachesTheChecker(): void
    {
        self::assertSame(HardwareDecoding::Cuda, $this->check(['hardware_decoding' => 'cuda'])->hardwareDecoding);
        self::assertSame(HardwareDecoding::Auto, $this->check(['hardware_decoding' => 'auto'])->hardwareDecoding);
    }

    public function testAnUnknownDecoderFallsBackToSoftware(): void
    {
        self::assertSame(HardwareDecoding::Software, $this->check(['hardware_decoding' => 'quantum'])->hardwareDecoding);
    }

    // decoded_tracks

    public function testEveryTrackIsDecodedByDefault(): void
    {
        self::assertSame('all', self::taskDefaults()['decoded_tracks']);
        self::assertSame(IntegrityTrackScope::All, $this->check([])->trackScope);
    }

    public function testTheTrackOptionReachesTheChecker(): void
    {
        self::assertSame(IntegrityTrackScope::FirstVideoAndAudio, $this->check(['decoded_tracks' => 'first'])->trackScope);
        self::assertSame(IntegrityTrackScope::VideoOnly, $this->check(['decoded_tracks' => 'video'])->trackScope);
    }

    public function testAnUnknownTrackChoiceFallsBackToAllTracks(): void
    {
        self::assertSame(IntegrityTrackScope::All, $this->check(['decoded_tracks' => 'some'])->trackScope);
    }

    // check_audio_checksums

    public function testAudioChecksumsAreCheckedByDefault(): void
    {
        self::assertTrue(self::taskDefaults()['check_audio_checksums']);
        self::assertTrue($this->check([])->checkAudioChecksums);
    }

    public function testTheChecksumOptionTurnsTheCheckOff(): void
    {
        self::assertFalse($this->check(['check_audio_checksums' => false])->checkAudioChecksums);
        self::assertFalse($this->check(['check_audio_checksums' => '0'])->checkAudioChecksums);
    }

    // duration_tolerance_seconds

    public function testTheDefaultDurationToleranceIsFiveSeconds(): void
    {
        self::assertSame(5.0, self::taskDefaults()['duration_tolerance_seconds']);
        self::assertSame(5.0, $this->check([])->durationToleranceSeconds);
    }

    public function testTheDurationToleranceReachesTheCheckerAndNeverGoesNegative(): void
    {
        self::assertSame(12.5, $this->check(['duration_tolerance_seconds' => '12.5'])->durationToleranceSeconds);
        self::assertSame(0.0, $this->check(['duration_tolerance_seconds' => 0])->durationToleranceSeconds);
        self::assertSame(0.0, $this->check(['duration_tolerance_seconds' => -3])->durationToleranceSeconds);
    }

    // timestamp_gap_seconds

    public function testTheDefaultTimestampGapLimitIsTwoSeconds(): void
    {
        self::assertSame(2.0, self::taskDefaults()['timestamp_gap_seconds']);
        self::assertSame(2.0, $this->check([])->timestampGapSeconds);
    }

    public function testTheTimestampGapLimitReachesTheCheckerAndNeverGoesNegative(): void
    {
        self::assertSame(0.5, $this->check(['timestamp_gap_seconds' => 0.5])->timestampGapSeconds);
        self::assertSame(0.0, $this->check(['timestamp_gap_seconds' => 0])->timestampGapSeconds);
        self::assertSame(0.0, $this->check(['timestamp_gap_seconds' => -1])->timestampGapSeconds);
    }

    // outcomes

    /**
     * A check that could not finish fails the file, a damaged file is flagged with its error,
     * and a clean file is evaluated with a report that counts its ignored lines.
     */
    #[DataProvider('integrityOutcomes')]
    public function testEachResultCarriesItsReport(string $mode): void
    {
        $checker = $this->createMock(VideoIntegrityChecker::class);
        $checker->expects($mode === 'dry' ? self::never() : self::once())->method('check')
            ->willReturn(match ($mode) {
                'deadline' => Result::runtimeFailure('deadline reached'),
                'unreadable' => Result::commandFailure('decoder would not start'),
                'damaged' => Result::successWithObject(IntegrityCheckReport::damaged('decode failed')),
                default => Result::successWithObject(new IntegrityCheckReport(ignoredCount: 2)),
            });

        $result = $this->task($checker, new TaskRunOptions(), $mode === 'dry')->processItem(new TaskRunFile('/library/episode.mkv'));

        if ($mode === 'deadline') {
            self::assertTrue($result->isRuntimeFailure());
            self::assertSame('Could not check video integrity', FileReport::failure($result)->summary);
            self::assertSame('deadline reached', FileReport::failure($result)->details[0]->text);
            return;
        }
        if ($mode === 'unreadable') {
            self::assertTrue($result->isFailure());
            self::assertSame('Could not check video integrity', FileReport::failure($result)->summary);
            self::assertSame('decoder would not start', FileReport::failure($result)->details[0]->text);
            return;
        }
        if ($mode === 'dry') {
            self::assertTrue($result->isSuccess());
            $outcome = $result->getValue();
            self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
            self::assertSame([false, false, true], [$outcome->changed, $outcome->matched, $outcome->wouldChange]);
            self::assertSame('Would check video integrity', $outcome->report?->summary);
            self::assertSame([], $outcome->report->details);
            return;
        }
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([true, false, $mode === 'damaged'], [$outcome->isEvaluated(), $outcome->changed, $outcome->matched]);
        self::assertFalse($outcome->wouldChange);
        self::assertNotNull($outcome->report);
        if ($mode === 'damaged') {
            self::assertSame('Found an integrity error', $outcome->report->summary);
            self::assertSame([['kind' => 'output', 'text' => 'decode failed']], array_map(static fn($detail): array => $detail->toArray(), $outcome->report->details));
            return;
        }
        self::assertSame('No integrity errors found', $outcome->report->summary);
        self::assertSame([['kind' => 'text', 'text' => NameMark::fromStars('2 lines matched *Ignored FFmpeg Errors*.')]], array_map(static fn($detail): array => $detail->toArray(), $outcome->report->details));
    }

    public function testACleanFileWithNoIgnoredLinesHasNoDetail(): void
    {
        $checker = self::createStub(VideoIntegrityChecker::class);
        $checker->method('check')->willReturn(Result::successWithObject(new IntegrityCheckReport()));

        $outcome = $this->task($checker, new TaskRunOptions(), false)->processItem(new TaskRunFile('/library/episode.mkv'))->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([], $outcome->report?->details);
    }

    /** @return iterable<string, array{string}> */
    public static function integrityOutcomes(): iterable
    {
        foreach (['deadline', 'unreadable', 'damaged', 'healthy', 'dry'] as $mode) {
            yield $mode => [$mode];
        }
    }

    public function testADamagedFileIsLoggedWithItsFirstError(): void
    {
        $checker = self::createStub(VideoIntegrityChecker::class);
        $checker->method('check')->willReturn(Result::successWithObject(IntegrityCheckReport::damaged('The decode ended at 17:33 of 42:58.')));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('File has integrity issues: The decode ended at 17:33 of 42:58.');
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with([]));
        $task = new CheckVideoIntegrity($config, $logger, self::createStub(ResultHandler::class), $checker, new TaskRunOptions());

        self::assertTrue($task->processItem(new TaskRunFile('/library/episode.mkv'))->isSuccess());
    }
}
