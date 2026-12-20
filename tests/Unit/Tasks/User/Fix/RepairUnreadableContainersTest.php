<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Fix;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\MediaProcessing\Pipeline\Utils\RemuxProcessorResolver;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Fix\RepairUnreadableContainers;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * The force_remux gate (default off, dry-run gate, healthy-file no-op) is pinned by
 * {@see RepairUnreadableContainersOptionsTest}. This file pins what happens once the gate is open: a corrupt
 * file (a track MediaInfo cannot see) is rebuilt with mkvmerge, and a successful rebuild
 * emits a `changed` ProcessOutcome. The emission a past bug shipped while the rebuild was
 * commented out.
 */
final class RepairUnreadableContainersTest extends TestCase
{
    /** @var MkvMergeProcessor&MockObject */
    private MkvMergeProcessor $mkvMergeProcessor;
    /** @var FfmpegProcessor&Stub */
    private FfmpegProcessor $ffmpegProcessor;
    /** @var MediaInfoService&Stub */
    private MediaInfoService $mediainfoService;

    protected function setUp(): void
    {
        $this->mkvMergeProcessor = $this->createMock(MkvMergeProcessor::class);
        $this->ffmpegProcessor = self::createStub(FfmpegProcessor::class);
        $this->mediainfoService = self::createStub(MediaInfoService::class);
    }

    /** A record MediaInfo reports as missing its video track. What this task calls corrupt. */
    private function corruptRecord(): MediaInfoRecord
    {
        return new MediaInfoRecord(
            general: new MediaInfoGeneral(duration: 3600.0),
            videoTracks: [],
            audioTracks: [new MediaInfoAudio()],
        );
    }

    private function healthyRecord(): MediaInfoRecord
    {
        return new MediaInfoRecord(
            general: new MediaInfoGeneral(duration: 3600.0),
            videoTracks: [new MediaInfoVideo(duration: 3600.0)],
            audioTracks: [new MediaInfoAudio()],
        );
    }

    /**
 * @param array<string, mixed> $options
 * @return Result<mixed>
 */
    private function process(array $options, bool $dryRun = false, string $path = '/library/Show/S01E01.mkv', ?TaskRunFileFactory $factory = null): Result
    {
        $taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        $taskRunFileFactory->method('createTaskRunFile')->willReturn(new TaskRunFile('/tmp/out.tmp.mkv'));

        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn($dryRun);
        $masterOptions->method('isIgnoreErrors')->willReturn(false);
        $masterOptions->method('getDelaySeconds')->willReturn(0);

        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        $task = new RepairUnreadableContainers(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new RemuxProcessorResolver($this->mkvMergeProcessor, $this->ffmpegProcessor),
            $this->mediainfoService,
            $factory ?? $taskRunFileFactory,
            $runOptions,
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
        );

        return $task->processItem(new TaskRunFile($path));
    }

    /**
 * A dry-run test proves the task stops EARLY; it can never prove the opposite
 * direction. That a real run hands the processor this run's options. These
 * processors are container singletons that one worker reuses for every job it
 * drains, so a missing setIsDryRun() does not default to "off": it keeps whatever
 * the PREVIOUS file's task left there. Each of these lines could be deleted with
 * the whole suite green until this test existed.
 *
 * setFinalize(false) is the task's own decision, not a run option. The rebuilt
 * file is staged and only installed once the verification read has passed.
 */
    public function testTheRunOptionsAndTheStagingDecisionReachTheProcessor(): void
    {
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($this->corruptRecord(), 'ok'));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturn(Result::successWithObject($this->healthyRecord(), 'ok'));
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::successWithString(''));
        $this->mkvMergeProcessor->method('getTempFile')->willReturn('/tmp/out.tmp.mkv');
        $this->mkvMergeProcessor->method('finalize')->willReturn(Result::success());

        $this->mkvMergeProcessor->expects($this->once())->method('setIsDryRun')->with(false);
        $this->mkvMergeProcessor->expects($this->once())->method('setIsIgnoreErrors')->with(true);
        $this->mkvMergeProcessor->expects($this->once())->method('setFinalize')->with(false);

        $taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        $taskRunFileFactory->method('createTaskRunFile')->willReturn(new TaskRunFile('/tmp/out.tmp.mkv'));

        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn(false);
        $masterOptions->method('isIgnoreErrors')->willReturn(true);
        $masterOptions->method('getDelaySeconds')->willReturn(7);

        $runOptions = new TaskRunOptions();
        $runOptions->initialize(['force_remux' => true]);

        $task = new RepairUnreadableContainers(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new RemuxProcessorResolver($this->mkvMergeProcessor, $this->ffmpegProcessor),
            $this->mediainfoService,
            $taskRunFileFactory,
            $runOptions,
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
        );

        self::assertTrue($task->processItem(new TaskRunFile('/library/Show/S01E01.mkv'))->isSuccess());
    }

    /**
 * With force_remux set and a corrupt file, a successful mkvmerge rebuild whose temp file
 * reads back with both tracks emits a `changed` outcome. The whole point of the task.
 */
    /**
     * The task batches one title at a time by default, because nothing it does reads a batch as a
     * whole, and a batch of a named folder holds an item for every matching file of a library.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testItBatchesOneTitleAtATimeByDefault(): void
    {
        $task = new \ReflectionClass(RepairUnreadableContainers::class)->newInstanceWithoutConstructor();

        self::assertSame(BatchMode::TITLE, $task->getDefaultBatchMode());
    }

    public function testASuccessfulRemuxEmitsAChangedOutcome(): void
    {
        // Original read: corrupt (no video). Temp read after remux: healthy (finalize runs).
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($this->corruptRecord(), 'ok'));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturn(Result::successWithObject($this->healthyRecord(), 'ok'));
        $this->mkvMergeProcessor->expects($this->once())->method('remux')
            ->willReturn(Result::successWithString(''));
        $this->mkvMergeProcessor->method('getTempFile')->willReturn('/tmp/out.tmp.mkv');
        $this->mkvMergeProcessor->expects($this->once())->method('finalize')
            ->willReturn(Result::success());

        $result = $this->process(['force_remux' => true]);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed, 'a rebuilt file must report changed');
        self::assertTrue($outcome->needsUpdate, 'a changed file asks the media managers and servers to rescan');
        self::assertTrue($outcome->isEvaluated());
    }

    /**
 * A failed mkvmerge remux is a command failure, never a silent claim of change: the
 * outcome must not be a success carrying `changed`.
 */
    public function testAFailedRemuxIsReportedAsFailure(): void
    {
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($this->corruptRecord()));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturn(Result::successWithObject($this->healthyRecord()));
        $this->mkvMergeProcessor->method('getTempFile')->willReturn('/tmp/output.mkv');
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::commandFailure('mkvmerge died'));
        $this->mkvMergeProcessor->expects($this->never())->method('finalize');

        self::assertTrue($this->process(['force_remux' => true])->isFailure());
    }

    /**
     * A rebuild that MediaInfo still reads without a video track is not installed, and the
     * run reports a failure rather than a change it never made.
     */
    public function testARebuildThatIsStillCorruptIsNeverInstalled(): void
    {
        $this->mediainfoService->method('getMediaInfo')
            ->willReturn(Result::successWithObject($this->corruptRecord(), 'ok'));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')
            ->willReturn(Result::successWithObject($this->corruptRecord(), 'ok'));
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::successWithString(''));
        $this->mkvMergeProcessor->method('getTempFile')->willReturn('/tmp/out.tmp.mkv');
        $this->mkvMergeProcessor->expects($this->never())->method('finalize');

        $result = $this->process(['force_remux' => true]);

        self::assertTrue($result->isCommandFailure());
        self::assertStringContainsString('original is kept', $result->getMessage());
    }

    /**
     * The output has no library record until it is installed, so the check after the remux
     * reads it from disk. A library read of the output fails for every real rebuild.
     */
    public function testTheOutputIsReadFromDiskAndNotFromTheLibrary(): void
    {
        $mediainfo = $this->createMock(MediaInfoService::class);
        $mediainfo->expects(self::once())->method('getMediaInfo')
            ->willReturn(Result::successWithObject($this->corruptRecord()));
        $mediainfo->expects(self::once())->method('getMediaInfoForPathInMemory')->with('/tmp/out.tmp.mkv')
            ->willReturn(Result::successWithObject($this->healthyRecord()));
        $this->mediainfoService = $mediainfo;
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::successWithString(''));
        $this->mkvMergeProcessor->method('getTempFile')->willReturn('/tmp/out.tmp.mkv');
        $this->mkvMergeProcessor->expects(self::once())->method('finalize')->willReturn(Result::success());

        $result = $this->process(['force_remux' => true]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
    }

    /** mkvmerge writes only Matroska, so an MP4 is rebuilt by FFmpeg and stays an MP4. */
    public function testAnMp4IsRebuiltByFfmpegInItsOwnContainer(): void
    {
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($this->corruptRecord(), 'ok'));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturn(Result::successWithObject($this->healthyRecord(), 'ok'));
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->expects($this->once())->method('setPreserveContainer')->with(true);
        $ffmpeg->expects($this->once())->method('setForcedOutputContainer')->with(null);
        $ffmpeg->expects($this->once())->method('remux')->willReturn(Result::successWithString(''));
        $ffmpeg->method('getTempFile')->willReturn('/tmp/out.tmp.mp4');
        $ffmpeg->expects($this->once())->method('finalize')->willReturn(Result::success());
        $this->ffmpegProcessor = $ffmpeg;
        $this->mkvMergeProcessor->expects($this->never())->method('remux');

        self::assertTrue($this->process(['force_remux' => true], path: '/library/Show/S01E01.mp4')->isSuccess());
    }

    /**
 * A healthy file (both tracks present) is a real no-op that never reaches the remux,
 * whatever force_remux says.
 */
    public function testAHealthyFileIsARealNoOp(): void
    {
        $this->mediainfoService->method('getMediaInfo')
            ->willReturn(Result::successWithObject($this->healthyRecord(), 'ok'));
        $this->mkvMergeProcessor->expects($this->never())->method('remux');

        $result = $this->process(['force_remux' => true]);

        self::assertTrue(self::unchanged($result));
        self::assertFalse($result->isDryRunNoOp());
    }

    /** A repair keeps what could be read, and its line says that the rest is missing. */
    public function testARebuildThatCouldNotReadTheWholeSourceSaysSo(): void
    {
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($this->corruptRecord()));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturn(Result::successWithObject($this->healthyRecord()));
        $this->mkvMergeProcessor->expects(self::once())->method('remux')->with(self::anything(), true)
            ->willReturn(Result::successWithString("Part of the source could not be read\nThe output has 2,853 of the 2,880 video frames"));
        $this->mkvMergeProcessor->method('getTempFile')->willReturn('/tmp/output.mkv');
        $this->mkvMergeProcessor->method('finalize')->willReturn(Result::success());

        $outcome = $this->process(['force_remux' => true])->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame('Rebuilt the container; part of the source could not be read', $outcome->report?->summary);
        self::assertSame('Part of the source could not be read. The output has 2,853 of the 2,880 video frames.', $outcome->report->details[0]->text);
    }

    public function testAnUnreadableSourceDoesNotStartARebuild(): void
    {
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::parsingFailure('unreadable source'));
        $this->mkvMergeProcessor->expects(self::never())->method('remux');
        self::assertTrue($this->process(['force_remux' => true])->isCommandFailure());
    }

    public function testARejectedInstallDoesNotReportChanged(): void
    {
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($this->corruptRecord()));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturn(Result::successWithObject($this->healthyRecord()));
        $this->mkvMergeProcessor->method('remux')->willReturn(Result::successWithString(''));
        $this->mkvMergeProcessor->method('getTempFile')->willReturn('/tmp/output.mkv');
        $this->mkvMergeProcessor->expects(self::once())->method('finalize')->willReturn(Result::fileSystemFailure('install refused'));
        self::assertTrue($this->process(['force_remux' => true])->isCommandFailure());
    }

    /** @return iterable<string, array{string, string, bool, bool, bool, bool}> */
    public static function reportCases(): iterable
    {
        yield 'unchanged' => ['unchanged', 'The file has audio and video tracks', false, false, false, false];
        yield 'disabled' => ['disabled', NameMark::fromStars('The file is missing an audio or video track. *Rebuild Unreadable Containers* is off'), false, false, false, false];
        yield 'dry run' => ['dry run', 'Would rebuild the container', false, false, true, false];
        yield 'changed' => ['changed', 'Rebuilt the container', false, true, false, false];
        yield 'source' => ['source', 'Could not read the MediaInfo', true, false, false, false];
        yield 'remux' => ['remux', 'Could not remux the file', true, false, false, false];
        yield 'dependency' => ['dependency', 'Could not read the output file', true, false, false, false];
        yield 'output' => ['output', 'Could not read the output file', true, false, false, false];
        yield 'validation' => ['validation', 'The rebuilt file still lacks an audio or video track, so the original is kept', true, false, false, false];
        yield 'install' => ['install', 'Could not install the fixed file', true, false, false, false];
    }

    /** Container reports retain the option label and both sets of track counts. */
    #[DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $stage, string $summary, bool $failed, bool $changed, bool $wouldChange, bool $skipped): void
    {
        $tool = Result::commandFailure('tool said /library/broken.mkv');
        self::assertTrue($tool->isFailure());
        $this->mediainfoService->method('getMediaInfo')->willReturn($stage === 'source' ? $tool : Result::successWithObject($stage === 'unchanged' ? $this->healthyRecord() : $this->corruptRecord()));
        $this->mediainfoService->method('getMediaInfoForPathInMemory')->willReturn($stage === 'output' ? $tool : Result::successWithObject($stage === 'validation' ? $this->corruptRecord() : $this->healthyRecord()));
        $this->mkvMergeProcessor->expects(in_array($stage, ['unchanged', 'disabled', 'dry run', 'source'], true) ? self::never() : self::once())->method('remux')->willReturn($stage === 'remux' ? $tool : Result::successWithString(''));
        $this->mkvMergeProcessor->method('getTempFile')->willReturn('/tmp/output.mkv');
        $this->mkvMergeProcessor->method('finalize')->willReturn($stage === 'install' ? $tool : Result::success());
        $factory = self::createStub(TaskRunFileFactory::class);
        if ($stage === 'dependency') {
            $factory->method('createTaskRunFile')->willThrowException(new \DI\DependencyException('tool said /library/broken.mkv'));
        } else {
            $factory->method('createTaskRunFile')->willReturn(new TaskRunFile('/tmp/output.mkv'));
        }
        $result = $this->process(['force_remux' => $stage !== 'disabled'], dryRun: $wouldChange, factory: $factory);

        if ($failed) {
            self::assertTrue($result->isFailure());
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString('/library/', $report->summary);
            self::assertStringNotContainsString('tool said', $report->summary);
            if ($stage !== 'validation') {
                self::assertStringContainsString('tool said', implode("\n", array_column($report->details, 'text')));
            }
            return;
        }
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($result->isDryRunNoOp());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([$skipped ? ItemResolution::Skipped : ItemResolution::Evaluated, $changed, $wouldChange], [$outcome->resolution, $outcome->changed, $outcome->wouldChange]);
        self::assertSame($summary, $outcome->report?->summary);
        self::assertSame([], array_values(array_filter($outcome->report->details, static fn($detail): bool => $detail->kind === 'tags')));

        if ($changed) {
            self::assertSame(['Before: 0 video tracks, 1 audio track', 'After: 1 video track, 1 audio track'], array_column($outcome->report->details, 'text'));
        }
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
