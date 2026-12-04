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
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\TrackLabels;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Fix\RepairDurationMismatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Verifies remuxing for missing durations and the changed file result. */
final class RepairDurationMismatchProbeTest extends TestCase
{
    /** @return array{Result<ProcessOutcome>, bool} */
    private function repairMissing(MediaInfoRecord $missing, ?MediaInfoRecord $repaired = null): array
    {
        $remuxed = false;
        $expectedCalls = ($missing->general->duration ?? 0.0) === 0.0 || ($missing->videoTracks[0]->duration ?? 0.0) === 0.0 ? 1 : 0;
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->expects(self::exactly($expectedCalls))->method('setIsDryRun')->with(false);
        $ffmpeg->expects(self::exactly($expectedCalls))->method('setIsIgnoreErrors')->with(false);
        $ffmpeg->expects(self::exactly($expectedCalls))->method('setFinalize')->with(true);
        $ffmpeg->method('remux')->willReturnCallback(static function () use (&$remuxed): Result {
            $remuxed = true;
            return Result::successWithString('');
        });
        $info = self::createStub(MediaInfoService::class);
        $info->method('getMediaInfoWithInMemoryFallback')->willReturnCallback(static function () use (&$remuxed, $missing, $repaired): Result {
            return Result::successWithObject($remuxed
                ? ($repaired ?? new MediaInfoRecord(general: new MediaInfoGeneral(duration: 3570.0), videoTracks: [new MediaInfoVideo(duration: 3570.0)]))
                : $missing);
        });
        $logger = self::createStub(LoggerInterface::class);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $task = new RepairDurationMismatch(
            $config,
            $logger,
            new ResultHandler($logger),
            $info,
            new RemuxProcessorResolver(self::createStub(MkvMergeProcessor::class), $ffmpeg),
            $ffmpeg,
            self::createStub(OutputTempPathProvider::class),
            new TaskRunFileFactory(),
            self::createStub(SubtitlesWorkflow::class),
            self::createStub(SubtitleTrackProvider::class),
            self::createStub(MkvMergeProvider::class),
            new TaskRunOptions(),
            new TrackLabels(new LanguageUtils()),
        );
        return [$task->processItem(new TaskRunFile('/library/Episode.mp4')), $remuxed];
    }

    public function testMissingContainerDurationTriggersRemux(): void
    {
        [$result, $remuxed] = $this->repairMissing(new MediaInfoRecord(
            general: new MediaInfoGeneral(duration: 0.0),
            videoTracks: [new MediaInfoVideo(duration: 3570.0)],
        ));
        self::assertTrue($remuxed);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    public function testSuccessfulRemuxReportsTheChangedFile(): void
    {
        [$result, $remuxed] = $this->repairMissing(new MediaInfoRecord(general: new MediaInfoGeneral(duration: 3570.0)));
        self::assertTrue($remuxed);
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([true, true], [$outcome->changed, $outcome->needsUpdate]);
    }

    /** @return iterable<string, array{MediaInfoRecord}> */
    public static function missingDurations(): iterable
    {
        yield 'absent container' => [new MediaInfoRecord(videoTracks: [new MediaInfoVideo(duration: 3570.0)])];
        yield 'null container duration' => [new MediaInfoRecord(general: new MediaInfoGeneral(), videoTracks: [new MediaInfoVideo(duration: 3570.0)])];
        yield 'zero video duration' => [new MediaInfoRecord(general: new MediaInfoGeneral(duration: 3570.0), videoTracks: [new MediaInfoVideo(duration: 0.0)])];
        yield 'null video duration' => [new MediaInfoRecord(general: new MediaInfoGeneral(duration: 3570.0), videoTracks: [new MediaInfoVideo()])];
        yield 'both durations zero' => [new MediaInfoRecord(general: new MediaInfoGeneral(duration: 0.0), videoTracks: [new MediaInfoVideo(duration: 0.0)])];
    }

    /** Reports restored durations as a changed file. */
    #[DataProvider('missingDurations')]
    public function testMissingOrZeroDurationsTriggerRemux(MediaInfoRecord $missing): void
    {
        [$result, $remuxed] = $this->repairMissing($missing);

        self::assertSame([true, true], [$remuxed, $result->isSuccess()]);
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([true, true], [$outcome->changed, $outcome->needsUpdate]);
    }

    /** Keeps the remux change when the remaining gap exceeds the trim limit. */
    public function testSuccessfulRemuxReportsChangedWhenFurtherTrimmingIsNotAllowed(): void
    {
        [$result, $remuxed] = $this->repairMissing(
            new MediaInfoRecord(general: new MediaInfoGeneral(duration: 0.0)),
            new MediaInfoRecord(general: new MediaInfoGeneral(duration: 3600.0), videoTracks: [new MediaInfoVideo(duration: 3500.0)]),
        );

        self::assertSame([true, true], [$remuxed, $result->isSuccess()]);
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([true, true], [$outcome->changed, $outcome->needsUpdate]);
    }

    /** Accepts a positive duration below one second without remuxing. */
    public function testFractionalDurationsAreNotMissing(): void
    {
        [$result, $remuxed] = $this->repairMissing(new MediaInfoRecord(
            general: new MediaInfoGeneral(duration: 0.5),
            videoTracks: [new MediaInfoVideo(duration: 0.5)],
        ));

        self::assertFalse($remuxed);
        self::assertTrue(self::unchanged($result));
    }
    /** @param Result<mixed> $result */
    private static function unchanged(Result $result): bool
    {
        return $result->isSuccess()
            && $result->getValue() instanceof \App\Tasks\Batch\Results\ProcessOutcome
            && $result->getValue()->isEvaluated()
            && !$result->getValue()->hasEffect();
    }



}
