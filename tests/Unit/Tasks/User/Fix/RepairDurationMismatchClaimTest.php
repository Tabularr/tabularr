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
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\TrackLabels;
use App\Tasks\Execution\Models\FinishedOutput;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\User\Fix\RepairDurationMismatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins mutation claims before duration repairs through the batch lifecycle. */
final class RepairDurationMismatchClaimTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string, float, float}> */
    public static function repairCases(): iterable
    {
        foreach (['mkv', 'mp4'] as $extension) {
            yield $extension . ' missing container' => [$extension, 0.0, 3570.0];
            yield $extension . ' missing video' => [$extension, 3570.0, 0.0];
            yield $extension . ' trim' => [$extension, 3600.0, 3570.0];
        }
    }

    /** A refused claim prevents every remux and trim operation. */
    #[DataProvider('repairCases')]
    public function testRefusedClaimPreventsWrites(string $extension, float $container, float $video): void
    {
        $file = new TaskRunFile($this->createTemporaryFile('duration-claim', 'episode.' . $extension));
        $queue = $this->createMock(TaskQueueRepository::class);
        $queue->expects(self::once())->method('tryClaimFileForProcessing')
            ->with(7, 0, $file->getRealPath())->willReturn(Result::successWithBool(false));
        $queue->expects(self::never())->method('releaseFileClaim');

        $batch = $this->runWithoutWrites($file, $queue, $container, $video);

        self::assertTrue($batch->getOutcome($file)?->isFailed());
        self::assertStringContainsString('Another task kept the file locked for 0 s', $batch->getOutcome($file)->report->summary ?? '');
    }

    /** A file that vanishes before the claim returns without remuxing or trimming. */
    #[DataProvider('repairCases')]
    public function testVanishedFilePreventsWrites(string $extension, float $container, float $video): void
    {
        $file = new TaskRunFile($this->createTemporaryDirectory('duration-claim') . '/missing.' . $extension);
        $queue = $this->createMock(TaskQueueRepository::class);
        $queue->expects(self::once())->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true));
        $queue->expects(self::once())->method('releaseFileClaim')
            ->with(7, 0, $file->getRealPath())->willReturn(Result::successWithInt(1));

        $batch = $this->runWithoutWrites($file, $queue, $container, $video);

        self::assertTrue($batch->getOutcome($file)?->isEvaluated());
        self::assertFalse($batch->getOutcome($file)->changed);
    }

    /** Dry runs leave claims untouched in both repair paths. */
    #[DataProvider('repairCases')]
    public function testDryRunDoesNotClaim(string $extension, float $container, float $video): void
    {
        $file = new TaskRunFile($this->createTemporaryFile('duration-claim', 'episode.' . $extension));
        $queue = $this->createMock(TaskQueueRepository::class);
        $queue->expects(self::never())->method('tryClaimFileForProcessing');
        $queue->expects(self::never())->method('releaseFileClaim');

        $this->runWithoutWrites($file, $queue, $container, $video, dryRun: true);
    }

    /** Files within tolerance or beyond the trim limit leave claims untouched. */
    public function testFilesWithoutAnAutomaticRepairDoNotClaim(): void
    {
        foreach ([3570.0, 3575.0, 3700.0] as $container) {
            $file = new TaskRunFile($this->createTemporaryFile('duration-claim', 'episode.mkv'));
            $queue = $this->createMock(TaskQueueRepository::class);
            $queue->expects(self::never())->method('tryClaimFileForProcessing');
            $queue->expects(self::never())->method('releaseFileClaim');

            $batch = $this->runWithoutWrites($file, $queue, $container, 3570.0);

            self::assertTrue($batch->getOutcome($file)?->isEvaluated());
            self::assertFalse($batch->getOutcome($file)->changed);
        }
    }

    /** One claim stays held from the remux through a later trim and releases on failure. */
    public function testRemuxAndTrimShareOneClaim(): void
    {
        $file = new TaskRunFile($this->createTemporaryFile('duration-claim', 'episode.mp4'));
        $held = false;
        $queue = $this->createMock(TaskQueueRepository::class);
        $queue->expects(self::once())->method('tryClaimFileForProcessing')
            ->with(7, 0, $file->getRealPath())
            ->willReturnCallback(static function () use (&$held): Result {
                $held = true;
                return Result::successWithBool(true);
            });
        $queue->expects(self::once())->method('releaseFileClaim')
            ->with(7, 0, $file->getRealPath())
            ->willReturnCallback(static function () use (&$held): Result {
                $held = false;
                return Result::successWithInt(1);
            });
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->expects(self::once())->method('remux')->with($file)
            ->willReturnCallback(static function () use (&$held): Result {
                self::assertTrue($held, 'The remux holds the mutation claim.');
                return Result::successWithString('');
            });
        $ffmpeg->expects(self::once())->method('trimToVideoDuration')
            ->willReturnCallback(static function () use (&$held): Result {
                self::assertTrue($held, 'The trim keeps the mutation claim.');
                return Result::commandFailure('Trim refused.');
            });
        $ffmpeg->expects(self::never())->method('finalize');
        $mkvmerge = $this->createMock(MkvMergeProcessor::class);
        $mkvmerge->expects(self::never())->method('remux');
        $subtitles = $this->createMock(SubtitlesWorkflow::class);
        $subtitles->expects(self::never())->method('extractTrimEmbed');
        $info = self::createStub(MediaInfoService::class);
        $info->method('getMediaInfoWithInMemoryFallback')->willReturn(
            Result::successWithObject($this->record(0.0, 3570.0)),
            Result::successWithObject($this->record(3600.0, 3570.0)),
            Result::successWithObject($this->record(3600.0, 3570.0)),
        );

        $batch = $this->runBatch($file, $queue, $info, $mkvmerge, $ffmpeg, $subtitles);

        self::assertFalse($held, 'The batch releases the mutation claim.');
        self::assertSame('Could not trim the file', $batch->getOutcome($file)?->report?->summary);
        self::assertStringContainsString('Trim refused.', $batch->getOutcome($file)->report->details[0]->text);
    }

    /** Runs a repair with every writing collaborator required to stay idle. */
    private function runWithoutWrites(TaskRunFile $file, TaskQueueRepository $queue, float $container, float $video, bool $dryRun = false): BatchContext
    {
        $mkvmerge = $this->createMock(MkvMergeProcessor::class);
        $mkvmerge->expects(self::never())->method('remux');
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->expects(self::never())->method('remux');
        $ffmpeg->expects(self::never())->method('trimToVideoDuration');
        $ffmpeg->expects(self::never())->method('finalize');
        $subtitles = $this->createMock(SubtitlesWorkflow::class);
        $subtitles->expects(self::never())->method('extractTrimEmbed');
        $subtitles->expects(self::never())->method('finalize');
        $info = self::createStub(MediaInfoService::class);
        $info->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($this->record($container, $video)));

        return $this->runBatch($file, $queue, $info, $mkvmerge, $ffmpeg, $subtitles, $dryRun);
    }

    /** Creates duration metadata for a repair decision. */
    private function record(float $container, float $video): MediaInfoRecord
    {
        return new MediaInfoRecord(general: new MediaInfoGeneral(duration: $container), videoTracks: [new MediaInfoVideo(duration: $video)]);
    }

    /** Runs the real claim and release lifecycle with a zero claim timeout. */
    private function runBatch(TaskRunFile $file, TaskQueueRepository $queue, MediaInfoService $info, MkvMergeProcessor $mkvmerge, FfmpegProcessor $ffmpeg, SubtitlesWorkflow $subtitles, bool $dryRun = false): BatchContext
    {
        $options = self::createStub(RunOptions::class);
        $options->method('isDryRun')->willReturn($dryRun);
        // A remux and a trim run in one item only when the remux installs, so the output is
        // not held for Staged Files.
        $options->method('getFinishedOutputValue')->willReturn(FinishedOutput::Install->value);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($options);
        $config->method('settingInt')->willReturn(0);
        $logger = self::createStub(LoggerInterface::class);
        $tempPaths = self::createStub(OutputTempPathProvider::class);
        $tempPaths->method('forSource')->willReturn(Result::successWithString($file->getRealPath() . '.trim'));
        $task = new RepairDurationMismatch(
            $config,
            $logger,
            new ResultHandler($logger),
            $info,
            new RemuxProcessorResolver($mkvmerge, $ffmpeg),
            $ffmpeg,
            $tempPaths,
            new TaskRunFileFactory(),
            $subtitles,
            self::createStub(SubtitleTrackProvider::class),
            self::createStub(MkvMergeProvider::class),
            new TaskRunOptions(),
            new TrackLabels(new LanguageUtils()),
        );
        $batch = new BatchContext([$file]);
        $batch->setFileMutationClaim(new FileMutationClaim($queue, $logger, 7, new TaskDeadline(new SettableMonotonicClock())));
        $task->processBatch($batch);

        return $batch;
    }
}
