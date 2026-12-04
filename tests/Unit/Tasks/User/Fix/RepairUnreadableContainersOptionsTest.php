<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Fix;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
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
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Fix\RepairUnreadableContainers;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Whether this task rebuilds a file is `force_remux` on each task. Hanging it off
 * the global `--remux` flag, which RebuildTrackSizeMetadata read as well, meant the two could
 * never disagree about it within a run, and neither could be asked for it from the
 * UI at all.
 *
 * The flag defaulting to false is what made this task safe to point at a library: it
 * reports what it finds and changes nothing until asked. That is pinned here.
 */
#[AllowMockObjectsWithoutExpectations]
final class RepairUnreadableContainersOptionsTest extends TestCase
{
    /** @var MkvMergeProcessor&MockObject */
    private MkvMergeProcessor $mkvMergeProcessor;

    /** @var FfmpegProcessor&Stub */
    private FfmpegProcessor $ffmpegProcessor;

    protected function setUp(): void
    {
        $this->mkvMergeProcessor = $this->createMock(MkvMergeProcessor::class);
        $this->ffmpegProcessor = self::createStub(FfmpegProcessor::class);
    }

    /**
 * A file MediaInfo reports as having no video track. What this task calls corrupt.
 *
 * @param array<string, mixed> $options
 * @return Result<mixed>
 */
    private function decide(array $options, bool $dryRun = true): Result
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(duration: 3600.0),
            videoTracks: [],
            audioTracks: [new MediaInfoAudio()],
        );

        $mediainfoService = self::createStub(MediaInfoService::class);
        $mediainfoService->method('getMediaInfo')
            ->willReturn(Result::successWithObject($record, 'ok'));

        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn($dryRun);

        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        $task = new RepairUnreadableContainers(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new RemuxProcessorResolver($this->mkvMergeProcessor, $this->ffmpegProcessor),
            $mediainfoService,
            self::createStub(TaskRunFileFactory::class),
            $runOptions,
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
        );

        return $task->processItem(new TaskRunFile('/library/Show/S01E01.mkv'));
    }

    public function testTheDefaultReportsTheFileAndRemuxesNothing(): void
    {
        // The proof that nothing is touched is the collaborator that would touch it.
        $this->mkvMergeProcessor->expects($this->never())->method('remux');

        self::assertTrue(self::unchanged($this->decide([])), 'a corrupt file is a no-op until force_remux is set');
    }

    public function testForceRemuxOptionMakesTheTaskActOnTheSameFile(): void
    {
        $result = $this->decide(['force_remux' => true]);

        // Dry run, so it stops at the gate. But it got past the force_remux check,
        // which is the branch under test.
        self::assertTrue(self::wouldChange($result));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(\App\Tasks\Batch\Results\ProcessOutcome::class, $outcome);
        self::assertSame('Would rebuild the container', $outcome->report?->summary, 'force_remux must let the task reach its work');
    }

    public function testForceRemuxSetToFalseExplicitlyStillReportsOnly(): void
    {
        // The Task Picker posts an explicit false for an unchecked checkbox; a webhook or
        // preset omits the key. Both must mean the same thing here.
        $this->mkvMergeProcessor->expects($this->never())->method('remux');

        self::assertTrue(self::unchanged($this->decide(['force_remux' => false])));
    }

    /** A healthy file is left alone whatever force_remux says. */
    public function testAFileWithBothTracksIsNeverRemuxed(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(duration: 3600.0),
            videoTracks: [new MediaInfoVideo(duration: 3600.0)],
            audioTracks: [new MediaInfoAudio()],
        );

        $mediainfoService = self::createStub(MediaInfoService::class);
        $mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($record, 'ok'));

        $this->mkvMergeProcessor->expects($this->never())->method('remux');

        $runOptions = new TaskRunOptions();
        $runOptions->initialize(['force_remux' => true]);

        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn(false);

        $task = new RepairUnreadableContainers(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new RemuxProcessorResolver($this->mkvMergeProcessor, $this->ffmpegProcessor),
            $mediainfoService,
            self::createStub(TaskRunFileFactory::class),
            $runOptions,
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
        );

        self::assertTrue(self::unchanged($task->processItem(new TaskRunFile('/library/Show/S01E01.mkv'))));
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
