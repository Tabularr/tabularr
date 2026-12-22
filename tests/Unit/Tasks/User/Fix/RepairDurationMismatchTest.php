<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Fix;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\FileExtension;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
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
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\TrackLabels;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Fix\RepairDurationMismatch;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTempFileRegistry;
use Tests\Support\Files\FixedDirectoryWriteAccess;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The two thresholds (ignore_diff_seconds, auto_trim_seconds) are pinned at the dry-run gate
 * by {@see RepairDurationMismatchOptionsTest}. This file pins what happens once the gate is passed and
 * the task actually trims: a successful ffmpeg fast-trim (the subtitle-first attempt having
 * come up empty) emits a `changed` ProcessOutcome with needsUpdate, and the two no-op verdicts
 * (difference within tolerance, gap too large to auto-trim) are real no-ops that run no
 * trimmer at all. It also pins the honesty of the subtitle-first attempt: a workflow that
 * simply found nothing to trim is a no-op, not a failure of the file.
 */
#[AllowMockObjectsWithoutExpectations]
final class RepairDurationMismatchTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var MediaInfoService&Stub */
    private MediaInfoService $mediainfoService;
    /** @var MkvMergeProcessor&MockObject */
    private MkvMergeProcessor $mkvMergeProcessor;
    /** @var FfmpegProcessor&MockObject */
    private FfmpegProcessor $ffmpegProcessor;
    /** @var SubtitlesWorkflow&MockObject */
    private SubtitlesWorkflow $subtitlesWorkflow;
    /** @var SubtitleTrackProvider&Stub */
    private SubtitleTrackProvider $subtitleTrackProvider;
    /** @var MkvMergeProvider&Stub */
    private MkvMergeProvider $mkvMergeProvider;
    /** @var list<array{0: string, 1: string}> every logged line as [level, message] */
    private array $logLines = [];

    protected function setUp(): void
    {
        $this->mediainfoService = self::createStub(MediaInfoService::class);
        $this->mkvMergeProcessor = $this->createMock(MkvMergeProcessor::class);
        $this->ffmpegProcessor = $this->createMock(FfmpegProcessor::class);
        $this->subtitlesWorkflow = $this->createMock(SubtitlesWorkflow::class);
        $this->subtitleTrackProvider = self::createStub(SubtitleTrackProvider::class);
        $this->mkvMergeProvider = self::createStub(MkvMergeProvider::class);
        $this->logLines = [];
    }

    /**
 * A logger that records every line, so a test can assert on the *level* a verdict was
 * reported at. The only place a mis-typed no-op shows up, since the subtitle-first
 * attempt is internal and the caller falls through to the ffmpeg trim either way.
 *
 * @return LoggerInterface&Stub
 */
    private function recordingLogger(): LoggerInterface
    {
        $logger = self::createStub(LoggerInterface::class);
        $record = function (string $level, string|array $message): void {
            $this->logLines[] = [
                $level,
                is_string($message)
                    ? $message
                    : implode(' ', array_map(static fn(mixed $part): string => Cast::toString($part), $message)),
            ];
        };
        foreach (['echo', 'debug', 'verbose', 'info', 'notice', 'warning', 'error'] as $level) {
            $logger->method($level)->willReturnCallback(
                function (string|array $message) use ($level, $record): void {
                    $record($level, $message);
                },
            );
        }
        // ResultHandler routes every non-echo level through log(LogLevel, …).
        $logger->method('log')->willReturnCallback(
            function (LogLevel $level, string|array $message) use ($record): void {
                $record($level->value, $message);
            },
        );
        return $logger;
    }

    /** @return list<string> the messages logged at $level */
    private function linesAt(string $level): array
    {
        $out = [];
        foreach ($this->logLines as [$loggedLevel, $message]) {
            if ($loggedLevel === $level) {
                $out[] = $message;
            }
        }
        return $out;
    }

    private function englishSrtTracks(): SubtitleTrackCollection
    {
        $track = new SubtitleTrack();
        $track->setExtension('srt');
        $track->setLanguage('eng');
        return new SubtitleTrackCollection([$track]);
    }

    private function record(float $containerSeconds, float $videoSeconds): MediaInfoRecord
    {
        return new MediaInfoRecord(
            general: new MediaInfoGeneral(duration: $containerSeconds),
            videoTracks: [new MediaInfoVideo(duration: $videoSeconds)],
        );
    }

    /**
 * @param array<string, mixed> $options
 * @return Result<mixed>
 */
    private function process(
        array $options,
        bool $dryRun = false,
        bool $ignoreErrors = false,
        int $delay = 0,
        string $path = '/library/Show/S01E01.mkv',
        ?OutputTempPathProvider $outputTempPaths = null,
        ?TaskRunFileFactory $fileFactory = null,
        bool $holdsOutput = false,
    ): Result {
        $tempPath = '/tmp/S01E01.trim.' . pathinfo($path, PATHINFO_EXTENSION);
        $taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        $taskRunFileFactory->method('createTaskRunFile')->willReturn(new TaskRunFile($tempPath));

        $tempPathProvider = self::createStub(OutputTempPathProvider::class);
        $tempPathProvider->method('forSource')->willReturn(Result::successWithString($tempPath));

        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn($dryRun);
        $masterOptions->method('isIgnoreErrors')->willReturn($ignoreErrors);
        $masterOptions->method('getDelaySeconds')->willReturn($delay);

        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        $logger = $this->recordingLogger();

        $task = new RepairDurationMismatch(
            $config,
            $logger,
            new ResultHandler($logger),
            $this->mediainfoService,
            new RemuxProcessorResolver($this->mkvMergeProcessor, $this->ffmpegProcessor),
            $this->ffmpegProcessor,
            $outputTempPaths ?? $tempPathProvider,
            $fileFactory ?? $taskRunFileFactory,
            $this->subtitlesWorkflow,
            $this->subtitleTrackProvider,
            $this->mkvMergeProvider,
            $runOptions,
            new TrackLabels(new LanguageUtils()),
        );

        $file = new TaskRunFile($path);
        $file->setHoldsOutput($holdsOutput);

        return $task->processItem($file);
    }

    /**
 * A container running 30s longer than its video is truncated. The subtitle-first attempt
 * finds no usable subtitles, so the task falls through to the ffmpeg fast-trim, whose
 * output reads back within tolerance. The run emits a `changed` outcome with needsUpdate.
 */
    public function testASuccessfulFastTrimEmitsChangedAndNeedsUpdate(): void
    {
        // mkvmerge lists no tracks, so the subtitle-first attempt finds none to trim.
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        // Original / re-read / post-subtitle reads: still 30s short (subtitle attempt did nothing).
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($this->record(3600.0, 3570.0), 'ok'));
        // The trimmed temp file reads back aligned (diff 0), so the fast-trim succeeds.
        $this->mediainfoService->method('getMediaInfoForPathInMemory')
            ->willReturn(Result::successWithObject($this->record(3570.0, 3570.0), 'ok'));

        // No usable subtitles to subtitle-first attempt fails, falling through to ffmpeg.
        $this->subtitleTrackProvider->method('getTrackCollection')
            ->willReturn(Result::runtimeFailure('no subtitle tracks'));

        $this->mkvMergeProcessor->expects($this->never())->method('remux');
        $this->ffmpegProcessor->expects($this->once())->method('trimToVideoDuration')
            ->willReturn(Result::successWithString(''));
        $this->ffmpegProcessor->expects($this->once())->method('finalize')
            ->willReturn(Result::success());

        $result = $this->process([]);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed, 'a trimmed file must report changed');
        self::assertTrue($outcome->needsUpdate);
        self::assertTrue($outcome->isEvaluated());
    }

    /** A trim keeps what could be read, and says how long that is. */
    public function testATrimThatCouldNotReadTheWholeSourceSaysHowMuchItKept(): void
    {
        // mkvmerge lists no tracks, so the subtitle-first attempt finds none to trim.
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($this->record(3600.0, 3570.0), 'ok'));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')
            ->willReturn(Result::successWithObject($this->record(1800.0, 1800.0), 'ok'));
        $this->subtitleTrackProvider->method('getTrackCollection')->willReturn(Result::runtimeFailure('no subtitle tracks'));
        $this->ffmpegProcessor->method('trimToVideoDuration')->willReturn(Result::successWithString('The source could not be read to its end'));
        $this->ffmpegProcessor->method('finalize')->willReturn(Result::success());

        $outcome = $this->process([])->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame('Trimmed the file to 30:00; part of the source could not be read', $outcome->report?->summary);
        self::assertSame('The source is 59:30 long and the new file 30:00', $outcome->report->details[1]->text);
    }

    /** Failed duration checks allow retries below the original video duration. */
    public function testTheLastRetryCanFinalizeFourSecondsBeforeTheOriginalVideoEnd(): void
    {
        // mkvmerge lists no tracks, so the subtitle-first attempt finds none to trim.
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($this->record(3600.0, 3570.0), 'ok'));
        $failedCheck = Result::successWithObject($this->record(3600.0, 3570.0), 'ok');
        $this->mediainfoService->method('getMediaInfoForPathInMemory')
            ->willReturn(
                $failedCheck,
                $failedCheck,
                $failedCheck,
                $failedCheck,
                Result::successWithObject($this->record(3566.0, 3566.0), 'ok'),
            );
        $this->subtitleTrackProvider->method('getTrackCollection')
            ->willReturn(Result::runtimeFailure('no subtitle tracks'));

        $durations = [];
        $this->ffmpegProcessor->expects($this->exactly(5))->method('trimToVideoDuration')
            ->willReturnCallback(static function (TaskRunFile $source, float $duration, string $output) use (&$durations): Result {
                $durations[] = $duration;
                return Result::successWithString('');
            });
        $this->ffmpegProcessor->expects($this->exactly(4))->method('cleanup');
        $this->ffmpegProcessor->expects($this->once())->method('finalize')
            ->willReturn(Result::success());

        $result = $this->process([]);

        self::assertTrue($result->isSuccess());
        self::assertSame([3570.0, 3569.0, 3568.0, 3567.0, 3566.0], $durations);
    }

    /**
 * A dry-run test proves the task stops EARLY; it can never prove the opposite
 * direction. That a real run hands the processor this run's options. FfmpegProcessor
 * is a container singleton one worker reuses for every job it drains, so a missing
 * setIsDryRun() does not default to "off": it keeps whatever the PREVIOUS task left
 * there. All four lines could be deleted with the whole suite green until this existed.
 *
 * setFinalize(false) is the task's own decision, not a run option. The trimmed file
 * is staged and only installed once it reads back aligned.
 */
    public function testTheRunOptionsAndTheStagingDecisionReachTheFastTrimProcessor(): void
    {
        // mkvmerge lists no tracks, so the subtitle-first attempt finds none to trim.
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($this->record(3600.0, 3570.0), 'ok'));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')
            ->willReturn(Result::successWithObject($this->record(3570.0, 3570.0), 'ok'));
        $this->subtitleTrackProvider->method('getTrackCollection')
            ->willReturn(Result::runtimeFailure('no subtitle tracks'));

        $this->ffmpegProcessor->method('trimToVideoDuration')->willReturn(Result::successWithString(''));
        $this->ffmpegProcessor->method('finalize')->willReturn(Result::success());

        $this->ffmpegProcessor->expects($this->once())->method('setIsDryRun')->with(false);
        $this->ffmpegProcessor->expects($this->once())->method('setIsIgnoreErrors')->with(true);
        $this->ffmpegProcessor->expects($this->once())->method('setFinalize')->with(false);

        self::assertTrue($this->process([], ignoreErrors: true, delay: 7)->isSuccess());
    }

    /**
 * The same hole on the subtitle-first branch. `setFinalize(false)` matters more here
 * than anywhere: the subtitle attempt is only an ATTEMPT, and a workflow left free to
 * finalize would install its half-done result over the original before the ffmpeg
 * fallback ever ran.
 */
    public function testTheDelayAndTheStagingDecisionReachTheSubtitleWorkflow(): void
    {
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($this->record(3600.0, 3570.0), 'ok'));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')
            ->willReturn(Result::successWithObject($this->record(3570.0, 3570.0), 'ok'));

        $this->subtitleTrackProvider->method('getTrackCollection')
            ->willReturn(Result::successWithObject($this->englishSrtTracks()));
        $this->subtitleTrackProvider->method('hasTracks')->willReturn(true);
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => [
            ['type' => 'video', 'id' => 0, 'properties' => ['duration' => 3_570_000_000_000]],
        ]]));
        $this->subtitlesWorkflow->expects($this->once())->method('extractTrimEmbed')
            ->with(self::anything(), self::anything(), 3570.0, null, null, false)
            ->willReturn(Result::successWithObject(new \App\MediaProcessing\Subtitles\Trimming\SubtitleTrimOutcome(), 'No subtitles were trimmed.', LogLevel::Verbose));

        $this->ffmpegProcessor->method('trimToVideoDuration')->willReturn(Result::successWithString(''));
        $this->ffmpegProcessor->method('finalize')->willReturn(Result::success());

        self::assertTrue($this->process([], delay: 7)->isSuccess());
    }

    /** The subtitle-first attempt looks for SRT and ASS tracks in every language. */
    public function testTheSubtitleFirstAttemptLooksForTextTracksInEveryLanguage(): void
    {
        // mkvmerge lists no tracks, so the subtitle-first attempt finds none to trim.
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($this->record(3600.0, 3570.0), 'ok'));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')
            ->willReturn(Result::successWithObject($this->record(3570.0, 3570.0), 'ok'));
        $this->subtitleTrackProvider->method('getTrackCollection')
            ->willReturn(Result::successWithObject($this->englishSrtTracks()));
        $captured = null;
        $this->subtitleTrackProvider->method('hasTracks')
            ->willReturnCallback(static function ($tracks, ?array $filters) use (&$captured): bool {
                $captured = $filters;
                return false;
            });
        $this->ffmpegProcessor->method('trimToVideoDuration')->willReturn(Result::successWithString(''));
        $this->ffmpegProcessor->method('finalize')->willReturn(Result::success());

        self::assertTrue($this->process([])->isSuccess(), 'the ffmpeg trim runs when no subtitle qualifies');
        self::assertSame(['ext' => ['srt', 'ass']], $captured);
    }

    /** A difference within the ignore tolerance is a real no-op that never trims. */
    public function testADifferenceWithinToleranceIsARealNoOp(): void
    {
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($this->record(3600.0, 3597.0), 'ok'));

        $this->mkvMergeProcessor->expects($this->never())->method('remux');
        $this->ffmpegProcessor->expects($this->never())->method('trimToVideoDuration');

        $result = $this->process([]);

        self::assertTrue(self::unchanged($result));
        self::assertFalse($result->isDryRunNoOp(), 'a file within tolerance is a real no-op');
    }

    /**
 * A gap larger than the auto-trim limit is reported but never trimmed. The file is more
 * likely damaged than merely truncated.
 */
    public function testAGapBeyondTheAutoTrimLimitIsANoOpWithoutTrimming(): void
    {
        // 100s short: past ignore (10s), past auto-trim (60s).
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($this->record(3600.0, 3500.0), 'ok'));

        $this->ffmpegProcessor->expects($this->never())->method('trimToVideoDuration');

        $result = $this->process([]);

        self::assertTrue(self::unchanged($result));
        self::assertStringContainsString('exceeds the threshold', $result->getMessage());
    }

    /**
 * The subtitle-first attempt runs, and the workflow reports that nothing needed
 * trimming. That is a no-op, not a failure: the task quietly falls through to the
 * ffmpeg trim, and the run's log carries no error line and no "attempt failed" note
 * for a file whose subtitles were simply already inside the video duration. The temp
 * files the attempt staged are still cleaned up.
 */
    public function testASubtitleWorkflowNoOpIsNotReportedAsAFailure(): void
    {
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($this->record(3600.0, 3570.0), 'ok'));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')
            ->willReturn(Result::successWithObject($this->record(3570.0, 3570.0), 'ok'));

        // Usable English SRT tracks and a readable video duration: the attempt really runs.
        $this->subtitleTrackProvider->method('getTrackCollection')
            ->willReturn(Result::successWithObject($this->englishSrtTracks()));
        $this->subtitleTrackProvider->method('hasTracks')->willReturn(true);
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => [
            ['type' => 'video', 'id' => 0, 'properties' => ['duration' => 3_570_000_000_000]],
        ]]));

        $this->subtitlesWorkflow->method('extractTrimEmbed')
            ->willReturn(Result::successWithObject(new \App\MediaProcessing\Subtitles\Trimming\SubtitleTrimOutcome(), 'No subtitles were trimmed.', LogLevel::Verbose));
        $this->subtitlesWorkflow->expects($this->once())->method('cleanupTempFiles');

        // The fallback still runs and still fixes the file.
        $this->ffmpegProcessor->expects($this->once())->method('trimToVideoDuration')
            ->willReturn(Result::successWithString(''));
        $this->ffmpegProcessor->expects($this->once())->method('finalize')
            ->willReturn(Result::success());

        $result = $this->process([]);

        self::assertTrue($result->isSuccess());

        self::assertSame(
            [],
            $this->linesAt('error'),
            'a workflow that found nothing to trim must not surface as an error',
        );
        self::assertNotContains(
            'Subtitle-first attempt failed.',
            $this->linesAt('info'),
            'nothing failed — the attempt simply had nothing to do',
        );
        self::assertContains(
            'No subtitles were trimmed.',
            $this->linesAt('verbose'),
            "the workflow's own no-op message is kept, at its own level — origin is a field, not glued into the text",
        );
    }

    /**
     * An MP4 is trimmed by FFmpeg into its own container. The subtitle-first attempt
     * re-embeds with mkvmerge, so it never runs on an MP4, and the trim is staged in an
     * `.mp4` temp that finalize() installs without a forced extension.
     */
    public function testAnMp4IsTrimmedInItsOwnContainerAndSkipsTheSubtitleRoute(): void
    {
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($this->record(3600.0, 3570.0), 'ok'));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')
            ->willReturn(Result::successWithObject($this->record(3570.0, 3570.0), 'ok'));
        $this->subtitleTrackProvider->method('getTrackCollection')
            ->willReturn(Result::successWithObject($this->englishSrtTracks()));
        $this->subtitleTrackProvider->method('hasTracks')->willReturn(true);
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => [
            ['type' => 'video', 'id' => 0, 'properties' => ['duration' => 3_570_000_000_000]],
        ]]));

        $this->subtitlesWorkflow->expects($this->never())->method('extractTrimEmbed');
        $this->mkvMergeProcessor->expects($this->never())->method('remux');
        $this->ffmpegProcessor->expects($this->atLeastOnce())->method('setPreserveContainer')->with(true);
        $this->ffmpegProcessor->expects($this->atLeastOnce())->method('setForcedOutputContainer')->with(null);
        $this->ffmpegProcessor->expects($this->once())->method('trimToVideoDuration')
            ->with(self::isInstanceOf(TaskRunFile::class), 3570.0, '/tmp/S01E01.trim.mp4')
            ->willReturn(Result::successWithString(''));
        $this->ffmpegProcessor->expects($this->once())->method('finalize')->willReturn(Result::success());

        self::assertTrue($this->process([], path: '/library/Show/S01E01.mp4')->isSuccess());
    }

    /**
     * An MP4 with no readable duration is remuxed by FFmpeg in its own container before
     * the durations are compared. mkvmerge would have turned it into an MKV.
     */
    public function testAnMp4WithoutADurationIsRemuxedByFfmpegRatherThanMkvMerge(): void
    {
        $noVideoDuration = new MediaInfoRecord(
            general: new MediaInfoGeneral(duration: 3570.0),
            videoTracks: [new MediaInfoVideo()],
        );
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')->willReturnOnConsecutiveCalls(
            Result::successWithObject($noVideoDuration, 'ok'),
            Result::successWithObject($this->record(3570.0, 3570.0), 'ok'),
        );
        $this->mkvMergeProcessor->expects($this->never())->method('remux');
        $this->ffmpegProcessor->expects($this->once())->method('remux')->willReturn(Result::successWithString(''));

        $result = $this->process([], path: '/library/Show/S01E01.mp4');

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([true, true], [$outcome->changed, $outcome->needsUpdate]);
    }

    /**
     * With Finished Output set to Always Wait, the remux is held and the original stays, so the task
     * reports the remux rather than reading the original's missing durations again.
     */
    public function testAHeldRemuxIsReportedWithoutReadingTheOriginalAgain(): void
    {
        $noDuration = new MediaInfoRecord(general: new MediaInfoGeneral(), videoTracks: [new MediaInfoVideo()]);
        $mediainfo = $this->createMock(MediaInfoService::class);
        $mediainfo->expects($this->once())->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($noDuration, 'ok'));
        $this->mediainfoService = $mediainfo;
        $this->mkvMergeProcessor->expects($this->once())->method('remux')->willReturn(Result::successWithString(''));

        $result = $this->process([], holdsOutput: true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([true, true], [$outcome->changed, $outcome->needsUpdate]);
        self::assertSame('Remuxed to restore the missing durations', $outcome->report?->summary);
    }

    /** A workflow that genuinely failed still reports as a failed subtitle-first attempt. */
    public function testASubtitleWorkflowFailureIsStillReportedAsAFailure(): void
    {
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($this->record(3600.0, 3570.0), 'ok'));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')
            ->willReturn(Result::successWithObject($this->record(3570.0, 3570.0), 'ok'));

        $this->subtitleTrackProvider->method('getTrackCollection')
            ->willReturn(Result::successWithObject($this->englishSrtTracks()));
        $this->subtitleTrackProvider->method('hasTracks')->willReturn(true);
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => [
            ['type' => 'video', 'id' => 0, 'properties' => ['duration' => 3_570_000_000_000]],
        ]]));

        $this->subtitlesWorkflow->method('extractTrimEmbed')
            ->willReturn(Result::commandFailure('mkvmerge died'));
        $this->subtitlesWorkflow->expects($this->once())->method('cleanupTempFiles');

        $this->ffmpegProcessor->expects($this->once())->method('trimToVideoDuration')
            ->willReturn(Result::successWithString(''));
        $this->ffmpegProcessor->expects($this->once())->method('finalize')
            ->willReturn(Result::success());

        $result = $this->process([]);

        self::assertTrue($result->isSuccess(), 'the ffmpeg fallback still fixes the file');
        self::assertContains(
            'Subtitle-first attempt failed.',
            $this->linesAt('info'),
            'a real workflow failure must still be called out',
        );
    }

    /** Pins the declared numeric options separately from their runtime fallbacks. */
    public function testDeclaredRepairOptionsKeepTheirNumericDefaultsAndUnits(): void
    {
        $attribute = (new \ReflectionClass(RepairDurationMismatch::class))->getAttributes(Task::class)[0]->newInstance();

        self::assertSame(['include_extensions' => ['@video'], 'ignore_diff_seconds' => 10, 'auto_trim_seconds' => 60], $attribute->defaults);
        self::assertSame(
            [['ignore_diff_seconds', 'auto_trim_seconds'], ['number', 'number'], [0, 0], ['seconds', 'seconds']],
            [array_column($attribute->optionsSchema, 'key'), array_column($attribute->optionsSchema, 'type'), array_column($attribute->optionsSchema, 'min'), array_column($attribute->optionsSchema, 'unit')],
        );
    }

    /** @return iterable<string, array{float, float, string}> */
    public static function repairBoundaries(): iterable
    {
        yield 'at tolerance' => [3600.0, 3590.0, 'The durations already match'];
        yield 'above tolerance' => [3600.0, 3589.0, 'Dry run: would trim automatically.'];
        yield 'at trim limit' => [3600.0, 3540.0, 'Dry run: would trim automatically.'];
        yield 'above trim limit' => [3600.0, 3539.0, 'The file cannot be trimmed automatically because its duration difference exceeds the threshold.'];
        yield 'a fraction past tolerance' => [3600.4, 3590.0, 'Dry run: would trim automatically.'];
    }

    /** Selects duration gaps at both inclusive boundaries and in either direction. */
    #[DataProvider('repairBoundaries')]
    public function testDurationBoundariesSelectOnlyRepairableFiles(float $container, float $video, string $message): void
    {
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($this->record($container, $video)));
        $this->ffmpegProcessor->expects(self::never())->method('trimToVideoDuration');

        $result = $this->process([], dryRun: true);

        self::assertSame([true, $message], [$result->isSuccess(), $result->getMessage()]);
        self::assertSame(str_starts_with($message, 'Dry run'), self::wouldChange($result));
        self::assertSame(!str_starts_with($message, 'Dry run'), self::unchanged($result));
    }

    /** @param Result<mixed> $result */
    private static function summaryOf(Result $result): ?string
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome->report?->summary;
    }

    /** @return iterable<string, array{float, float, string}> */
    public static function shortContainers(): iterable
    {
        yield 'at tolerance' => [3590.0, 3600.0, 'The durations already match'];
        yield 'above tolerance' => [3570.0, 3600.0, 'The container ends 30 s before the video, so there is nothing to trim'];
        yield 'above the trim limit' => [3500.0, 3600.0, 'The container ends 100 s before the video, so there is nothing to trim'];
    }

    /** A trim only shortens a file, so a container shorter than its video is reported apart. */
    #[DataProvider('shortContainers')]
    public function testAContainerShorterThanItsVideoIsReportedApart(float $container, float $video, string $summary): void
    {
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($this->record($container, $video)));
        $this->ffmpegProcessor->expects(self::never())->method('trimToVideoDuration');

        $result = $this->process([]);

        self::assertTrue(self::unchanged($result));
        self::assertSame($summary, self::summaryOf($result));
    }

    /** A track past the video is still cut when the container falls short of it. */
    public function testATrackPastTheVideoIsCutWhenTheContainerFallsShort(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(duration: 3500.0),
            videoTracks: [new MediaInfoVideo(duration: 3600.0)],
            audioTracks: [new MediaInfoAudio(duration: 3630.0)],
        );
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($record));

        $result = $this->process([], dryRun: true);

        self::assertTrue(self::wouldChange($result));
        self::assertSame('Would trim the file to 1:00:00', self::summaryOf($result));
    }

    /** Accepts positive fractional durations when validating trimmed output. */
    public function testTrimmedOutputWithFractionalDurationsCanFinalize(): void
    {
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($this->record(30.0, 0.5)));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')
            ->willReturn(Result::successWithObject($this->record(0.5, 0.5)));
        $this->ffmpegProcessor->expects(self::once())->method('trimToVideoDuration')
            ->with(self::anything(), 0.5, self::anything())->willReturn(Result::successWithString(''));
        $this->ffmpegProcessor->expects(self::once())->method('finalize')->willReturn(Result::success());

        $result = $this->process([], path: '/library/Short.mp4');

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([true, true], [$outcome->changed, $outcome->needsUpdate]);
    }

    /** Uses the longest video track and lists the container and each track that runs past it. */
    public function testTheLongestVideoTrackSelectsTheTrimDurationAndReportsOtherTracks(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(duration: 3600.0),
            videoTracks: [new MediaInfoVideo(), new MediaInfoVideo(duration: 3500.0), new MediaInfoVideo(duration: 3570.0)],
            audioTracks: [new MediaInfoAudio(), new MediaInfoAudio(duration: 3599.0)],
            textTracks: [new MediaInfoText(), new MediaInfoText(duration: 3598.0)],
        );
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($record));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturn(Result::successWithObject($this->record(3570.0, 3570.0)));
        $this->ffmpegProcessor->expects(self::once())->method('trimToVideoDuration')
            ->with(self::anything(), 3570.0, self::anything())->willReturn(Result::successWithString(''));
        $this->ffmpegProcessor->method('finalize')->willReturn(Result::success());

        $result = $this->process([], path: '/library/Episode.mp4');

        self::assertTrue($result->isSuccess());
        self::assertContains('Sub Duration   : 00:59:58', $this->linesAt('debug'));
        self::assertContains('Audio Duration : 00:59:59', $this->linesAt('debug'));
        self::assertSame([], $this->linesAt('warning'));
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        $past = array_values(array_filter($outcome->report->details ?? [], static fn($detail): bool => $detail->label === 'Past the video'));
        self::assertSame(['Container +30.0 s', 'Audio 2 +29.0 s', 'Subtitle 2 +28.0 s'], array_column($past[0]->items ?? [], 'text'));
    }

    /** A record whose container matches its video while one audio and one subtitle track run on. */
    private function longTracks(float $audio, float $subtitle): MediaInfoRecord
    {
        return new MediaInfoRecord(
            general: new MediaInfoGeneral(duration: 3570.0),
            videoTracks: [new MediaInfoVideo(duration: 3570.0)],
            audioTracks: [new MediaInfoAudio(duration: 3570.0), new MediaInfoAudio(duration: $audio)],
            textTracks: [new MediaInfoText(duration: $subtitle)],
        );
    }

    /**
     * Find Tracks Longer Than Video reports a track that runs on while the container matches
     * the video, and the repair acts on that file rather than calling the durations matched.
     */
    public function testATrackPastTheVideoIsRepairedWhenTheContainerMatches(): void
    {
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($this->longTracks(3605.0, 3570.0)));
        $this->ffmpegProcessor->expects(self::never())->method('trimToVideoDuration');

        $result = $this->process([], dryRun: true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue(self::wouldChange($result));
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame('Would trim the file to 59:30', $outcome->report?->summary);
        self::assertSame(['Audio 2 +35.0 s'], array_column($outcome->report->details[0]->items ?? [], 'text'));
    }

    /**
     * Each line under Past the video names the track's language as Find Tracks Longer Than
     * Video does, and a track with no duration still takes its number.
     */
    public function testPastTheVideoNamesEachTracksLanguage(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(duration: 3570.0),
            videoTracks: [new MediaInfoVideo(duration: 3570.0)],
            audioTracks: [new MediaInfoAudio(duration: 3570.0, language: 'eng'), new MediaInfoAudio(duration: 3605.0, language: 'fre')],
            textTracks: [new MediaInfoText(language: 'en'), new MediaInfoText(duration: 3590.0, language: 'ja'), new MediaInfoText(duration: 3600.0)],
        );
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($record));

        $result = $this->process([], dryRun: true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(
            ['Audio 2 (French) +35.0 s', 'Subtitle 2 (Japanese) +20.0 s', 'Subtitle 3 +30.0 s'],
            array_column($outcome->report?->details[0]->items ?? [], 'text'),
        );
    }

    /** A track that runs on by more than Auto-Trim Limit is reported and left as it was. */
    public function testATrackPastTheAutoTrimLimitIsLeftAsItWas(): void
    {
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($this->longTracks(3570.0, 3670.0)));
        $this->ffmpegProcessor->expects(self::never())->method('trimToVideoDuration');

        $result = $this->process([]);

        self::assertTrue(self::unchanged($result));
        self::assertStringContainsString('exceeds the threshold', $result->getMessage());
    }

    /**
     * A cut whose copy still carries a long audio track is not done, even with its container
     * matching the video, so the task cuts again one second shorter.
     */
    public function testACutIsCheckedAgainstEveryTrackAndNotOnlyTheContainer(): void
    {
        // mkvmerge lists no tracks, so the subtitle-first attempt finds none to trim.
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($this->longTracks(3605.0, 3570.0)));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturn(
            Result::successWithObject($this->longTracks(3600.0, 3570.0)),
            Result::successWithObject($this->record(3569.0, 3569.0)),
        );
        $this->subtitleTrackProvider->method('getTrackCollection')
            ->willReturn(Result::successWithObject(new SubtitleTrackCollection([])));
        $durations = [];
        $this->ffmpegProcessor->expects(self::exactly(2))->method('trimToVideoDuration')
            ->willReturnCallback(static function (TaskRunFile $source, float $duration) use (&$durations): Result {
                $durations[] = $duration;
                return Result::successWithString('');
            });
        $this->ffmpegProcessor->expects(self::once())->method('finalize')->willReturn(Result::success());

        self::assertTrue($this->process([])->isSuccess());
        self::assertSame([3570.0, 3569.0], $durations);
    }

    /**
     * Subtitles cut at the video's end that leave an audio track running on are not thrown
     * away. The stream cut reads the staged file, so the installed file carries both, and the
     * staged files are cleaned once the cut has written its own.
     */
    public function testTheStreamCutReadsTheStagedSubtitleTrim(): void
    {
        $staged = '/tmp/subtitle-repair.mkv';
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($this->longTracks(3605.0, 3590.0)));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturn(
            Result::successWithObject($this->longTracks(3605.0, 3570.0)),
            Result::successWithObject($this->record(3570.0, 3570.0)),
        );
        $this->subtitleTrackProvider->method('getTrackCollection')->willReturn(Result::successWithObject($this->englishSrtTracks()));
        $this->subtitleTrackProvider->method('hasTracks')->willReturn(true);
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => [
            ['type' => 'video', 'id' => 0, 'properties' => ['duration' => 3_570_000_000_000]],
        ]]));
        $this->subtitlesWorkflow->method('extractTrimEmbed')->willReturn(Result::successWithObject(new \App\MediaProcessing\Subtitles\Trimming\SubtitleTrimOutcome(
            [new \App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary(2, 'fre', 'srt')],
            embeddedFile: $staged,
        )));
        $this->subtitlesWorkflow->expects(self::never())->method('finalize');
        $this->subtitlesWorkflow->expects(self::once())->method('cleanupTempFiles');
        $this->ffmpegProcessor->expects(self::once())->method('trimToVideoDuration')
            ->with(self::anything(), 3570.0, self::anything(), $staged)->willReturn(Result::successWithString(''));
        $this->ffmpegProcessor->expects(self::once())->method('finalize')->willReturn(Result::success());

        $result = $this->process([]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame('Trimmed the file to 59:30', $outcome->report?->summary);
        self::assertSame("Trimmed 1 subtitle to the video's duration", $outcome->report->details[0]->text);
        $past = array_values(array_filter($outcome->report->details, static fn($detail): bool => $detail->label === 'Past the video'));
        self::assertSame(['Audio 2 +35.0 s', 'Subtitle 1 +20.0 s'], array_column($past[0]->items ?? [], 'text'));
    }

    /** @return iterable<string, array{string}> */
    public static function failedRepairStages(): iterable
    {
        foreach (['initial probe', 'second probe', 'remux', 'temp path', 'trim', 'temp probe', 'invalid temp', 'finalize', 'exhausted'] as $stage) {
            yield $stage => [$stage];
        }
    }

    /** Preserves the source when probing, processing, or installation fails. */
    #[DataProvider('failedRepairStages')]
    public function testRepairFailuresPreserveTheSourceAndReturnTheirFailureSubtype(string $stage): void
    {
        $source = $this->createTemporaryFile('duration-failure', 'Episode.mp4');
        file_put_contents($source, 'original video bytes');
        $handler = new ResultHandler(self::createStub(LoggerInterface::class));
        $aligned = Result::successWithObject($this->record(3570.0, 3570.0));
        $mismatch = Result::successWithObject($this->record(3600.0, 3570.0));
        $aligned->log($handler, __METHOD__);
        $mismatch->log($handler, __METHOD__);
        $originals = [$mismatch, $mismatch, $mismatch];
        if ($stage === 'initial probe') {
            $originals[0] = Result::parsingFailure('probe failed');
        } elseif ($stage === 'second probe') {
            $originals[1] = Result::parsingFailure('probe failed');
        } elseif ($stage === 'remux') {
            $originals[0] = Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: 3600.0)));
            $this->ffmpegProcessor->expects(self::once())->method('remux')->willReturn(Result::commandFailure('remux failed'));
        }
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')->willReturn(...$originals);
        $tempProbe = match ($stage) {
            'temp probe' => Result::parsingFailure('temp probe failed'),
            'invalid temp' => Result::successWithObject(new MediaInfoRecord()),
            'exhausted' => $mismatch,
            default => $aligned,
        };
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturn($tempProbe);
        $requests = in_array($stage, ['temp path', 'trim', 'temp probe', 'invalid temp', 'finalize'], true) ? 1 : ($stage === 'exhausted' ? 5 : 0);
        $provider = $this->createMock(OutputTempPathProvider::class);
        $provider->expects(self::exactly($requests))->method('forSource')->with($source)->willReturn($stage === 'temp path'
            ? Result::fileSystemFailure('no staging space')
            : Result::successWithString(dirname($source) . '/.tmp/Episode.trim.mp4'));
        $trimCount = in_array($stage, ['trim', 'temp probe', 'invalid temp', 'finalize'], true) ? 1 : ($stage === 'exhausted' ? 5 : 0);
        $this->ffmpegProcessor->expects(self::exactly($trimCount))->method('trimToVideoDuration')
            ->willReturn($stage === 'trim' ? Result::commandFailure('ffmpeg failed') : Result::successWithString(''));
        $this->ffmpegProcessor->expects(self::exactly($stage === 'exhausted' ? 6 : 0))->method('cleanup');
        $this->ffmpegProcessor->expects(self::exactly($stage === 'finalize' ? 1 : 0))->method('finalize')
            ->willReturn(Result::fileSystemFailure('install failed'));
        $expected = match ($stage) {
            'initial probe', 'second probe' => [ResultSubtype::ParsingFailure, 'Could not read the durations'],
            'remux' => [ResultSubtype::RuntimeFailure, 'Could not remux the file'],
            'temp path' => [ResultSubtype::FileSystemFailure, 'Could not create the output file'],
            'trim' => [ResultSubtype::RuntimeFailure, 'Could not trim the file'],
            'temp probe' => [ResultSubtype::RuntimeFailure, 'Could not read the output durations'],
            'invalid temp' => [ResultSubtype::RuntimeFailure, 'Could not read the output durations'],
            'finalize' => [ResultSubtype::RuntimeFailure, 'Could not install the fixed file'],
            default => [ResultSubtype::CommandFailure, 'The trimmed file still has a duration mismatch'],
        };

        $result = $this->process([], path: $source, outputTempPaths: $provider, fileFactory: new TaskRunFileFactory());

        self::assertSame([true, ...$expected, 'original video bytes'], [$result->isFailure(), $result->getSubtype(), $result->getMessage(), file_get_contents($source)]);
    }

    /** Validates the staged output before handing the original file to finalization. */
    public function testFastTrimWritesBesideTheSourceAndValidatesThatSameOutput(): void
    {
        $source = $this->createTemporaryFile('duration-output', 'Episode.mp4');
        file_put_contents($source, 'original video bytes');
        $logger = self::createStub(LoggerInterface::class);
        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturn('beside');
        $provider = new class ($config, new FakeTempFileRegistry(), new ResultHandler($logger), $logger, FixedDirectoryWriteAccess::allWritable(), \Tests\Support\FileTransferFactory::sameDevice(), new \Tests\Support\Files\FixedHeldOutputTemps([])) extends OutputTempPathProvider {
            /** Keeps the placement test independent of the host's available disk space. */
            #[\Override]
            protected function freeSpaceOf(string $directory): float
            {
                return INF;
            }
        };
        $written = '';
        $this->ffmpegProcessor->expects(self::once())->method('trimToVideoDuration')
            ->with(self::callback(static fn(TaskRunFile $file): bool => $file->getRealPath() === $source), 3570.0, self::anything())
            ->willReturnCallback(static function (TaskRunFile $file, float $duration, string $output) use (&$written): Result {
                $written = $output;
                file_put_contents($output, 'trimmed video bytes');
                return Result::successWithString('');
            });
        $this->mediainfoService = $this->createMock(MediaInfoService::class);
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($this->record(3600.0, 3570.0)));
        $this->mediainfoService->expects(self::once())->method('getMediaInfoForPathInMemory')
            ->with(self::callback(static function (string $path) use (&$written): bool {
                return $path === $written;
            }))
            ->willReturn(Result::successWithObject($this->record(3570.0, 3570.0)));
        $this->ffmpegProcessor->expects(self::once())->method('finalize')
            ->with(self::callback(static fn(TaskRunFile $file): bool => $file->getRealPath() === $source))->willReturn(Result::success());

        $result = $this->process([], path: $source, outputTempPaths: $provider, fileFactory: new TaskRunFileFactory());

        self::assertTrue($result->isSuccess());
        self::assertSame(dirname($source) . '/.tmp', str_replace('\\', '/', dirname($written)));
        self::assertSame(['mp4', 'trimmed video bytes', 'original video bytes'], [FileExtension::of($written), file_get_contents($written), file_get_contents($source)]);
        self::assertStringEndsWith(TempDirectoryNames::WAITING_ENDING, $written);
    }

    /** @return iterable<string, array{array<string, mixed>, float}> */
    public static function subtitleDurations(): iterable
    {
        yield 'tag duration' => [['tracks' => [
            ['type' => 'audio', 'properties' => ['tag_duration' => '00:00:10.000000000']],
            ['type' => 'video', 'properties' => ['tag_duration' => '01:02:03.500000000', 'duration' => 1]],
        ]], 3723.5];
        yield 'nanoseconds after invalid tag' => [['tracks' => [
            ['type' => 'video', 'properties' => ['tag_duration' => 'invalid', 'duration' => 3_570_500_000_000]],
        ]], 3570.5];
        yield 'container fallback' => [['tracks' => [], 'container' => ['properties' => ['duration' => 3_570_500_000_000]]], 3570.5];
    }

    /**
     * Finalizes validated subtitle output before attempting a stream trim.
     * @param array<string, mixed> $metadata
     */
    #[DataProvider('subtitleDurations')]
    public function testValidatedSubtitleOutputFinalizesBeforeTheFastTrim(array $metadata, float $duration): void
    {
        $source = $this->createTemporaryFile('duration-subtitles', 'Episode.mkv');
        $staged = dirname($source) . '/.tmp/from-workflow.mkv';
        $tracks = $this->englishSrtTracks();
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($this->record(3600.0, 3570.0)));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturn(Result::successWithObject($this->record(3570.0, 3570.0)));
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray($metadata));
        $this->subtitleTrackProvider->method('getTrackCollection')->willReturn(Result::successWithObject($tracks));
        $this->subtitleTrackProvider->method('hasTracks')->willReturn(true);
        $this->subtitlesWorkflow->expects(self::once())->method('extractTrimEmbed')
            ->with(self::anything(), $tracks, $duration, null, null, false)->willReturn(Result::successWithObject(new \App\MediaProcessing\Subtitles\Trimming\SubtitleTrimOutcome([new \App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary(2, 'eng', 'srt')], embeddedFile: $staged)));
        $this->subtitlesWorkflow->expects(self::once())->method('finalize')
            ->with(self::callback(static fn(TaskRunFile $file): bool => $file->getRealPath() === $source), $tracks, $staged)->willReturn(Result::success());
        $this->ffmpegProcessor->expects(self::never())->method('trimToVideoDuration');

        $result = $this->process([], path: $source, fileFactory: new TaskRunFileFactory());

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([true, true], [$outcome->changed, $outcome->needsUpdate]);
    }

    /** Cleans both container remuxers and the separate fast trim stage. */
    public function testItemCleanupReleasesBothRemuxProcessorsAndFastTrim(): void
    {
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($this->record(3600.0, 3600.0)));
        $this->mkvMergeProcessor->expects(self::once())->method('cleanup');
        $this->ffmpegProcessor->expects(self::exactly(2))->method('cleanup');
        $logger = self::createStub(LoggerInterface::class);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $task = new RepairDurationMismatch(
            $config,
            $logger,
            new ResultHandler($logger),
            $this->mediainfoService,
            new RemuxProcessorResolver($this->mkvMergeProcessor, $this->ffmpegProcessor),
            $this->ffmpegProcessor,
            self::createStub(OutputTempPathProvider::class),
            new TaskRunFileFactory(),
            $this->subtitlesWorkflow,
            $this->subtitleTrackProvider,
            $this->mkvMergeProvider,
            new TaskRunOptions(),
            new TrackLabels(new LanguageUtils()),
        );

        $task->processItemCleanup(new TaskRunFile('/library/Episode.mkv'));
    }
    /** @return iterable<string, array{string, string, bool, bool, bool, bool}> */
    public static function reportCases(): iterable
    {
        yield 'unchanged' => ['unchanged', 'The durations already match', false, false, false, false];
        yield 'limit' => ['limit', 'The difference of 100 s is over the 60 s that is trimmed automatically', false, false, false, false];
        yield 'dry video' => ['dry video', 'Would trim the file to 59:30', false, false, true, false];
        yield 'dry remux' => ['dry remux', 'Would remux to restore the missing durations', false, false, true, false];
        yield 'remux changed' => ['remux changed', 'Remuxed to restore the missing durations', false, true, false, false];
        yield 'source' => ['source', 'Could not read the durations', true, false, false, false];
        yield 'remux' => ['remux', 'Could not remux the file', true, false, false, false];
        yield 'invalid durations' => ['invalid durations', 'Could not read the durations', true, false, false, false];
        yield 'path' => ['path', 'Could not create the output file', true, false, false, false];
        yield 'dependency' => ['dependency', 'Could not read the output file', true, false, false, false];
        yield 'trim' => ['trim', 'Could not trim the file', true, false, false, false];
        yield 'output' => ['output', 'Could not read the output durations', true, false, false, false];
        yield 'validation' => ['validation', 'The trimmed file still has a duration mismatch', true, false, false, false];
        yield 'install' => ['install', 'Could not install the fixed file', true, false, false, false];
        yield 'video changed' => ['video changed', 'Trimmed the file to 59:30', false, true, false, false];
        yield 'subtitle changed' => ['subtitle changed', "Trimmed 2 subtitles to the video's duration", false, true, false, false];
        yield 'nonmkv' => ['nonmkv', 'Trimmed the file to 59:30', false, true, false, false];
        yield 'no tracks' => ['no tracks', 'Trimmed the file to 59:30', false, true, false, false];
        yield 'no English' => ['no English', 'Trimmed the file to 59:30', false, true, false, false];
        yield 'no matching tracks' => ['no matching tracks', 'Trimmed the file to 59:30', false, true, false, false];
        yield 'within duration' => ['within duration', 'Trimmed the file to 59:30', false, true, false, false];
        yield 'empty' => ['empty', 'Trimmed the file to 59:30', false, true, false, false];
        yield 'workflow failure' => ['workflow failure', 'Trimmed the file to 59:30', false, true, false, false];
        yield 'subtitle validation' => ['subtitle validation', 'Trimmed the file to 59:30', false, true, false, false];
        yield 'subtitle install' => ['subtitle install', 'Trimmed the file to 59:30', false, true, false, false];
    }

    /** Reports each repair method and the subtitle-first reason retained by the video fallback. */
    #[DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $stage, string $summary, bool $failed, bool $changed, bool $wouldChange, bool $skipped): void
    {
        $tool = Result::commandFailure('tool said /library/broken.mkv');
        self::assertTrue($tool->isFailure());
        $missing = Result::successWithObject($this->record(0.0, 3570.0));
        $mismatch = Result::successWithObject($this->record(3600.0, 3570.0));
        $aligned = Result::successWithObject($this->record(3570.0, 3570.0));
        self::assertTrue($missing->isSuccess());
        self::assertTrue($aligned->isSuccess());
        $remux = in_array($stage, ['dry remux', 'remux changed', 'remux', 'invalid durations'], true);
        $initial = match ($stage) {
            'source' => $tool,
            'unchanged' => $aligned,
            'limit' => Result::successWithObject($this->record(3600.0, 3500.0)),
            default => $remux ? $missing : $mismatch,
        };
        $this->mediainfoService->method('getMediaInfoWithInMemoryFallback')->willReturnOnConsecutiveCalls(
            $initial,
            $stage === 'remux changed' ? $aligned : ($remux ? $missing : $initial),
            $initial,
        );
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturnOnConsecutiveCalls(
            match ($stage) {
                'output' => $tool,
                'validation', 'subtitle validation' => $mismatch,
                default => $aligned,
            },
            $stage === 'validation' ? $mismatch : $aligned,
            $mismatch,
            $mismatch,
            $mismatch,
        );
        $this->mkvMergeProcessor->method('remux')->willReturn($stage === 'remux' ? $tool : Result::successWithString(''));
        $tracks = $stage === 'no tracks' ? new SubtitleTrackCollection([]) : $this->englishSrtTracks();
        $this->subtitleTrackProvider->method('getTrackCollection')->willReturn(Result::successWithObject($tracks));
        $this->subtitleTrackProvider->method('hasTracks')->willReturn($stage !== 'no English');
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => [
            ['type' => 'video', 'id' => 0, 'properties' => ['duration' => 3_570_000_000_000]],
        ]]));
        $one = new \App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary(2, 'eng', 'srt', 'English');
        $two = new \App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary(3, 'eng', 'ass', 'Signs');
        $trim = new \App\MediaProcessing\Subtitles\Trimming\SubtitleTrimOutcome(
            trimmed: in_array($stage, ['subtitle changed', 'subtitle validation', 'subtitle install'], true) ? [$one, $two] : [],
            withinDuration: $stage === 'within duration' ? [$one] : [],
            empty: $stage === 'empty' ? [$two] : [],
            embeddedFile: '/tmp/subtitle-repair.mkv',
        );
        $this->subtitlesWorkflow->method('extractTrimEmbed')->willReturn($stage === 'workflow failure' ? $tool : Result::successWithObject($trim));
        $this->subtitlesWorkflow->method('finalize')->willReturn($stage === 'subtitle install' ? $tool : Result::success());
        $this->ffmpegProcessor->method('trimToVideoDuration')->willReturn($stage === 'trim' ? $tool : Result::successWithString(''));
        $this->ffmpegProcessor->method('finalize')->willReturn($stage === 'install' ? $tool : Result::success());
        $paths = self::createStub(OutputTempPathProvider::class);
        $paths->method('forSource')->willReturn($stage === 'path' ? $tool : Result::successWithString('/tmp/video-repair.mkv'));
        $factory = self::createStub(TaskRunFileFactory::class);
        if ($stage === 'dependency') {
            $factory->method('createTaskRunFile')->willThrowException(new \DI\DependencyException('tool said /library/broken.mkv'));
        } else {
            $factory->method('createTaskRunFile')->willReturn(new TaskRunFile('/tmp/video-repair.mkv'));
        }
        $result = $this->process([], dryRun: $wouldChange, path: $stage === 'nonmkv' ? '/library/Episode.mp4' : '/library/Episode.mkv', outputTempPaths: $paths, fileFactory: $factory);
        if ($failed) {
            self::assertTrue($result->isFailure());
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString('/library/', $report->summary);
            if (!in_array($stage, ['validation', 'invalid durations'], true)) {
                self::assertStringContainsString('tool said', implode("\n", array_column($report->details, 'text')));
            }
            return;
        }
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($result->isDryRunNoOp());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([ItemResolution::Evaluated, $changed, $wouldChange, $changed], [$outcome->resolution, $outcome->changed, $outcome->wouldChange, $outcome->needsUpdate]);
        self::assertSame($summary, $outcome->report?->summary);
        $expectedAttempt = match ($stage) {
            'nonmkv' => 'Subtitle trimming repairs MKV files only',
            'no tracks' => 'No subtitle track',
            'no English' => 'No SRT or ASS subtitle',
            'within duration' => '1 subtitle already ends before the video ends',
            'empty' => '1 subtitle is empty',
            'workflow failure' => 'Could not trim the subtitles',
            'subtitle validation' => "Trimmed 2 subtitles to the video's duration",
            'subtitle install' => 'Could not install the fixed file',
            default => 'No SRT or ASS subtitle to trim',
        };
        if ($changed && $stage !== 'subtitle changed' && $stage !== 'remux changed') {
            self::assertSame($expectedAttempt, $outcome->report->details[0]->text);
        }
        $tags = array_values(array_filter($outcome->report->details, static fn($detail): bool => $detail->kind === 'tags'));
        $expectedTags = match ($stage) {
            'subtitle changed', 'subtitle validation' => [['Trimmed', \App\Tasks\Batch\Results\FileReportTagTone::Changed, ['Track 2, eng, SRT', 'Track 3, eng, ASS']]],
            'within duration' => [['Within video duration', \App\Tasks\Batch\Results\FileReportTagTone::Kept, ['Track 2, eng, SRT']]],
            'empty' => [['Empty', \App\Tasks\Batch\Results\FileReportTagTone::Kept, ['Track 3, eng, ASS']]],
            default => [],
        };
        if (($changed || $wouldChange) && $stage !== 'remux changed' && $stage !== 'dry remux') {
            $expectedTags[] = ['Past the video', \App\Tasks\Batch\Results\FileReportTagTone::Found, ['Container +30.0 s']];
        }
        self::assertSame($expectedTags, array_map(static fn($detail): array => [$detail->label, $detail->tone, array_column($detail->items, 'text')], $tags));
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
