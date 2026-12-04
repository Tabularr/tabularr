<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Fix;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\MediaProcessing\Pipeline\Utils\RemuxProcessorResolver;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\Tasks\Batch\Results\TrackLabels;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Fix\RepairDurationMismatch;
use PHPUnit\Framework\TestCase;

/**
 * `ignore` and `auto_trim` were global CLI flags in a namespace shared with every other
 * task, and only this one read them. They are task options now, renamed to say their
 * unit: both are seconds of duration difference, which is not what either flag's
 * help text claimed ("Ignore files newer than X days", "Auto trim silence longer than X
 * seconds"). Nothing here has ever looked at a file's age or at silence.
 *
 * Every run below is a dry run: this task trims files, and `processItem()` returns at
 * the dry-run gate immediately after the two decisions under test.
 */
final class RepairDurationMismatchOptionsTest extends TestCase
{
    /**
 * A file whose container claims $containerSeconds while its video track only runs
 * for $videoSeconds. The shape this task calls truncated.
 *
 * @param array<string, mixed> $options
 * @return Result<mixed>
 */
    private function decide(array $options, float $containerSeconds, float $videoSeconds): Result
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(duration: $containerSeconds),
            videoTracks: [new MediaInfoVideo(duration: $videoSeconds)],
        );

        $mediainfoService = self::createStub(MediaInfoService::class);
        $mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($record, 'ok'));

        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn(true);

        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        $task = new RepairDurationMismatch(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $mediainfoService,
            new RemuxProcessorResolver(self::createStub(MkvMergeProcessor::class), self::createStub(FfmpegProcessor::class)),
            self::createStub(FfmpegProcessor::class),
            self::createStub(OutputTempPathProvider::class),
            self::createStub(TaskRunFileFactory::class),
            self::createStub(SubtitlesWorkflow::class),
            self::createStub(SubtitleTrackProvider::class),
            self::createStub(MkvMergeProvider::class),
            $runOptions,
            new TrackLabels(new LanguageUtils()),
        );

        return $task->processItem(new TaskRunFile('/library/Show/S01E01.mkv'));
    }

    /**
 * The dry-run gate this task stops at once it has decided to trim.
 *
 * @param Result<mixed> $result
 */
    private function assertWouldTrim(Result $result, string $message): void
    {
        self::assertTrue(self::wouldChange($result), $message);
        self::assertStringContainsString('would trim automatically', $result->getMessage(), $message);
    }

    public function testTheDefaultIgnoresADifferenceUnderTenSecondsAndActsOnOneOverIt(): void
    {
        // 5s short. Under the shipped 10s, so the file is considered fine.
        self::assertSame('The durations already match', $this->decide([], 3600.0, 3595.0)->getMessage(), '5s must be ignored by default');
        $this->assertWouldTrim($this->decide([], 3600.0, 3570.0), '30s must be acted on by default');
    }

    public function testRaisingTheIgnoreThresholdLeavesAFileTheDefaultWouldTrim(): void
    {
        // The same 30s-short file, now under the bar.
        self::assertSame(
            'The durations already match',
            $this->decide(['ignore_diff_seconds' => 45], 3600.0, 3570.0)->getMessage(),
            'raising ignore_diff_seconds above the gap must make the file pass',
        );
    }

    public function testLoweringTheIgnoreThresholdCatchesAFileTheDefaultLetsPass(): void
    {
        // The same 5s-short file the default ignores.
        $this->assertWouldTrim(
            $this->decide(['ignore_diff_seconds' => 2], 3600.0, 3595.0),
            'lowering ignore_diff_seconds below the gap must make the file a candidate',
        );
    }

    public function testTheDefaultRefusesToTrimAGapOverSixtySeconds(): void
    {
        $result = $this->decide([], 3600.0, 3500.0);

        self::assertTrue(self::unchanged($result));
        self::assertStringContainsString('exceeds the threshold', $result->getMessage(), '100s is over the shipped 60s limit');
    }

    public function testRaisingTheAutoTrimLimitAllowsAGapTheDefaultRefuses(): void
    {
        $this->assertWouldTrim(
            $this->decide(['auto_trim_seconds' => 120], 3600.0, 3500.0),
            'a 100s gap must be trimmable once the limit is raised past it',
        );
    }

    public function testLoweringTheAutoTrimLimitRefusesAGapTheDefaultWouldTrim(): void
    {
        // 30s: over ignore_diff_seconds (so it is a candidate), under the shipped 60s.
        $result = $this->decide(['auto_trim_seconds' => 20], 3600.0, 3570.0);

        self::assertTrue(self::unchanged($result));
        self::assertStringContainsString('exceeds the threshold', $result->getMessage());
    }

    /**
 * The two are independent: a gap must clear `ignore_diff_seconds` to be considered
 * at all, and stay under `auto_trim_seconds` to be trimmed. Squeezing the window
 * from both sides at once leaves nothing in it.
 */
    public function testAGapCanBeBothWorthTrimmingAndTooLargeToTrim(): void
    {
        $result = $this->decide(['ignore_diff_seconds' => 5, 'auto_trim_seconds' => 10], 3600.0, 3570.0);

        self::assertTrue(self::unchanged($result));
        self::assertStringContainsString('exceeds the threshold', $result->getMessage());
    }
    /** @param Result<mixed> $result */
    private static function unchanged(Result $result): bool
    {
        return $result->isSuccess()
            && $result->getValue() instanceof \App\Tasks\Batch\Results\ProcessOutcome
            && $result->getValue()->isEvaluated()
            && !$result->getValue()->hasEffect();
    }

    /** @param Result<mixed> $result */
    private static function wouldChange(Result $result): bool
    {
        return $result->isSuccess()
            && $result->getValue() instanceof \App\Tasks\Batch\Results\ProcessOutcome
            && $result->getValue()->isEvaluated()
            && !$result->getValue()->changed
            && $result->getValue()->wouldChange;
    }

}
