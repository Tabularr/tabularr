<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Convert;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Conversion\DurationToleranceValidator;
use App\MediaProcessing\Conversion\DvdSubtitleInputs;
use App\MediaProcessing\Conversion\MkvConversion;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Convert\ConvertToMp4;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\LiveFileQueryFactory;

/**
 * Whether a converted file is accepted or thrown away came down to two parameter
 * *defaults* on DurationToleranceValidator. `$ratio = 0.01, $minSeconds = 1.0`. Neither
 * task passed either argument, so the only way to change the policy was to edit a class
 * both tasks share, which would have moved it for both at once.
 *
 * There were also two DurationToleranceValidator classes, byte-identical apart from the
 * namespace: App\MediaProcessing\Conversion (well tested, and used by nothing) and
 * App\Tasks\User\Conversion (used by both converters, barely tested). The dead one was
 * the one in the right place, so it is the one that survived. These tests cover the
 * tasks' end of it. The validator keeps its own unit test.
 */
final class ConverterToleranceOptionsTest extends TestCase
{
    /**
 * Both tasks reject a file the same way: this is the failure message the shared
 * validator emits, so seeing it means the tolerance check is what refused.
 */
    private const string REJECTION = "The converted file's duration differs from the original";

    /**
 * @param array<string, mixed> $options
 * @return Result<mixed>
 */
    private function convertToMkv(array $options, float $originalDuration, float $outputDuration): Result
    {
        $mkvMergeProcessor = self::createStub(MkvMergeProcessor::class);
        $mkvMergeProcessor->method('remux')->willReturn(Result::success());
        $mkvMergeProcessor->method('getTempFile')->willReturn('/tmp/out.tmp.mkv');
        $mkvMergeProcessor->method('finalize')->willReturn(Result::success());

        $task = new ConvertToMkv(
            $this->config(),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new MkvConversion($mkvMergeProcessor, $this->mediainfoService($originalDuration, $outputDuration), new DurationToleranceValidator(), self::createStub(ResultHandler::class), \Tests\Support\Mp4VideoEndFactory::reading()),
            LiveFileQueryFactory::create(),
            $this->runOptions($options),
            self::noDvd(),
        );

        return $task->processItem(new TaskRunFile('/library/Show/S01E01.avi'));
    }

    private static function noDvd(): DvdSubtitleInputs
    {
        $inputs = self::createStub(DvdSubtitleInputs::class);
        $inputs->method('of')->willReturn(Result::successWithArray(['files' => null, 'gap' => '']));

        return $inputs;
    }

    /**
 * @param array<string, mixed> $options
 * @return Result<mixed>
 */
    private function convertToMp4(array $options, float $originalDuration, float $outputDuration): Result
    {
        $ffmpegProcessor = self::createStub(FfmpegProcessor::class);
        // The MP4 task remuxes through ffmpeg with a forced container, rather than
        // calling anything named "convert".
        $ffmpegProcessor->method('remux')->willReturn(Result::success());
        $ffmpegProcessor->method('getTempFile')->willReturn('/tmp/out.tmp.mp4');
        $ffmpegProcessor->method('finalize')->willReturn(Result::success());

        $task = new ConvertToMp4(
            $this->config(),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $ffmpegProcessor,
            $this->mediainfoService($originalDuration, $outputDuration),
            LiveFileQueryFactory::create(),
            new DurationToleranceValidator(),
            $this->runOptions($options),
        );

        return $task->processItem(new TaskRunFile('/library/Show/S01E01.avi'));
    }

    private function config(): Config
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        // Both tasks return at their dry-run gate before converting, so the tolerance
        // check is only reachable on a real run.
        $masterOptions->method('isDryRun')->willReturn(false);
        $masterOptions->method('isIgnoreErrors')->willReturn(false);
        $masterOptions->method('getDelaySeconds')->willReturn(0);

        return $config;
    }

    /** The library duration first, then the freshly converted temp file's. */
    private function mediainfoService(float $originalDuration, float $outputDuration): MediaInfoService
    {
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturn(
            Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: $originalDuration))),
        );
        $service->method('getMediaInfoForPathInMemory')->willReturn(
            Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: $outputDuration))),
        );

        return $service;
    }

    /** @param array<string, mixed> $options */
    private function runOptions(array $options): TaskRunOptions
    {
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        return $runOptions;
    }

    // duration_tolerance_ratio

    public function testTheDefaultAcceptsDriftInsideOnePercentAndRejectsDriftOutsideIt(): void
    {
        // 1000s * 0.01 = 10s allowed.
        self::assertTrue($this->convertToMkv([], 1000.0, 1008.0)->isSuccess(), '8s must be accepted by default');

        $rejected = $this->convertToMkv([], 1000.0, 1020.0);
        self::assertTrue($rejected->isFailure(), '20s must be rejected by default');
        self::assertStringContainsString(self::REJECTION, $rejected->getMessage());
    }

    public function testRaisingTheRatioAcceptsDriftTheDefaultRejects(): void
    {
        // 5%: 1000s * 0.05 = 50s allowed.
        self::assertTrue(
            $this->convertToMkv(['duration_tolerance_ratio' => 0.05], 1000.0, 1020.0)->isSuccess(),
            '20s must be accepted once the ratio is raised past it',
        );
    }

    public function testLoweringTheRatioRejectsDriftTheDefaultAccepts(): void
    {
        // 0.2%: 1000s * 0.002 = 2s allowed. But the 1s floor does not lift it, so 8s fails.
        $result = $this->convertToMkv(['duration_tolerance_ratio' => 0.002], 1000.0, 1008.0);

        self::assertTrue($result->isFailure(), '8s must be rejected once the ratio is below it');
        self::assertStringContainsString(self::REJECTION, $result->getMessage());
    }

    /**
 * The ratio is the shape that gets silently int-cast to 0 when a number field
 * forgets its fractional `step`. Which would mean a tolerance of nothing but the
 * floor, on a task that replaces the original file. TaskOptionSchemaContractTest
 * pins the schema; this pins that the value survives the trip.
 */
    public function testAFractionalRatioSurvivesAsAFraction(): void
    {
        // 0.5%: 1000s * 0.005 = 5s. 4s is within, 8s is not.
        self::assertTrue($this->convertToMkv(['duration_tolerance_ratio' => 0.005], 1000.0, 1004.0)->isSuccess());
        self::assertTrue($this->convertToMkv(['duration_tolerance_ratio' => 0.005], 1000.0, 1008.0)->isFailure());
    }

    // duration_tolerance_min_seconds

    /**
 * The floor is what the ratio cannot go below. On a 10s clip the default ratio
 * allows 0.1s, so the 1s floor is doing all the work. Which is the whole reason it
 * exists, and why it is worth being able to move.
 */
    public function testTheFloorAllowsDriftTheRatioAloneWouldReject(): void
    {
        self::assertTrue(
            $this->convertToMkv([], 10.0, 10.9)->isSuccess(),
            '0.9s on a 10s clip is inside the 1s floor, though far outside 1% of it',
        );
    }

    public function testRaisingTheFloorAcceptsDriftTheDefaultRejects(): void
    {
        // Default floor 1s rejects 1.5s on a 10s clip; a 2s floor accepts it.
        self::assertTrue($this->convertToMkv([], 10.0, 11.5)->isFailure(), 'precondition: the default rejects this');
        self::assertTrue(
            $this->convertToMkv(['duration_tolerance_min_seconds' => 2.0], 10.0, 11.5)->isSuccess(),
            'raising the floor past the drift must accept it',
        );
    }

    public function testLoweringTheFloorRejectsDriftTheDefaultAccepts(): void
    {
        $result = $this->convertToMkv(['duration_tolerance_min_seconds' => 0.5], 10.0, 10.9);

        self::assertTrue($result->isFailure(), '0.9s must fail once the floor drops below it');
        self::assertStringContainsString(self::REJECTION, $result->getMessage());
    }

    // the same two options on the MP4 task

    /**
 * The two tasks shared the validator, which meant they could never disagree about
 * its policy. They have their own options now, so the MP4 task is checked separately
 * rather than assumed to follow the MKV one.
 */
    public function testTheMp4TaskHonorsTheSameToleranceOptions(): void
    {
        self::assertTrue($this->convertToMp4([], 1000.0, 1008.0)->isSuccess(), '8s must be accepted by default');
        self::assertTrue($this->convertToMp4([], 1000.0, 1020.0)->isFailure(), '20s must be rejected by default');

        self::assertTrue(
            $this->convertToMp4(['duration_tolerance_ratio' => 0.05], 1000.0, 1020.0)->isSuccess(),
            'raising the ratio must reach the MP4 task too',
        );
        self::assertTrue(
            $this->convertToMp4(['duration_tolerance_min_seconds' => 2.0], 10.0, 11.5)->isSuccess(),
            'raising the floor must reach the MP4 task too',
        );
    }
}
