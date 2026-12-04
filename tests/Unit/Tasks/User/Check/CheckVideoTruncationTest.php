<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Check;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Check\CheckVideoTruncation;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * CheckVideoTruncation asks FfmpegProcessor whether a file cannot be decoded near its
 * claimed end. Files without video are skipped before the frame probe. The
 * `if ($isTruncated)` branch in processItem() classifies a video file. A
 * truncated file is a finder match, an intact one is a no-op, a
 * probe error is a runtime failure, and a dry run reports intent without touching
 * ffmpeg at all.
 */
#[AllowMockObjectsWithoutExpectations]
final class CheckVideoTruncationTest extends TestCase
{
    use AssertsResults;
    /** @var list<float> The window each probe was asked for. */
    private array $windows = [];

    public function testAudioOnlyFileIsSkippedWithoutAFrameProbe(): void
    {
        $result = $this->runTask(Result::successWithBool(true), record: new MediaInfoRecord(audioTracks: [new MediaInfoAudio()]));

        self::assertTrue($result->isSuccess());
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertTrue($result->getValue()->isSkipped());
        self::assertFalse($result->getValue()->matched);
        self::assertSame('The file has no video track', $result->getValue()->report?->summary);
        self::assertSame('Truncation check skipped: file has no video stream.', $result->getMessage());
        self::assertSame(\App\Core\Models\LogLevel::Verbose, $result->getLogLevel());
        self::assertNull($result->getCategory());
        self::assertSame([], $this->windows);
    }

    public function testMetadataFailureDoesNotRunTheFrameProbe(): void
    {
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::commandFailure('Cannot read streams.'));
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->expects(self::never())->method('isTruncated');
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $logger = self::createStub(LoggerInterface::class);
        $task = new CheckVideoTruncation($config, $logger, new ResultHandler($logger), $ffmpeg, new TaskRunOptions(), $service);

        $result = $task->processItem(new TaskRunFile('/library/audio.mkv'));

        self::assertTrue($result->isFailure());
        self::assertSame('Could not read the MediaInfo', FileReport::failure($result)->summary);
        self::assertSame('Cannot read streams.', FileReport::failure($result)->details[0]->text);
    }


    /**
 * @param Result<bool> $probeResult
 * @param array<string, mixed> $options
 * @return Result<mixed>
 */
    private function runTask(Result $probeResult, bool $dryRun = false, array $options = [], ?MediaInfoRecord $record = null): Result
    {
        $ffmpeg = self::createStub(FfmpegProcessor::class);
        $ffmpeg->method('isTruncated')->willReturnCallback(function (TaskRunFile $item, float $seconds = 5.0) use ($probeResult): Result {
            $this->windows[] = $seconds;
            return $probeResult;
        });
        $taskRunOptions = new TaskRunOptions();
        $taskRunOptions->initialize($options);

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $runOptions->method('isIgnoreErrors')->willReturn(false);
        $runOptions->method('getDelaySeconds')->willReturn(0);

        $task = new CheckVideoTruncation(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $ffmpeg,
            $taskRunOptions,
            $this->mediaInfo($record),
        );

        return $task->processItem(new TaskRunFile('/library/Show/S01E01.mkv'));
    }

    /**
 * The dry-run test below proves the task stops early. It cannot prove the opposite
 * direction. That a REAL run hands the processor this run's flags. FfmpegProcessor
 * is a container singleton one worker reuses across jobs, so a missing setIsDryRun()
 * inherits the previous job's answer rather than defaulting to off. This task only
 * probes, but it shares that processor with the ones that rewrite files.
 */
    public function testTheRunFlagsReachTheProcessor(): void
    {
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->method('isTruncated')->willReturn(Result::successWithBool(false, 'intact'));
        $ffmpeg->expects($this->once())->method('setIsDryRun')->with(false);
        $ffmpeg->expects($this->once())->method('setIsIgnoreErrors')->with(true);

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn(false);
        $runOptions->method('isIgnoreErrors')->willReturn(true);
        $runOptions->method('getDelaySeconds')->willReturn(9);

        $task = new CheckVideoTruncation(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $ffmpeg,
            new TaskRunOptions(),
            $this->mediaInfo(),
        );

        self::assertUnchanged($task->processItem(new TaskRunFile('/library/Show/S01E01.mkv')));
    }

    /** Supplies the stream metadata for the task's video guard. */
    private function mediaInfo(?MediaInfoRecord $record = null): MediaInfoService
    {
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturn(
            Result::successWithObject($record ?? new MediaInfoRecord(videoTracks: [new MediaInfoVideo()])),
        );

        return $service;
    }

    public function testTruncatedFileIsMatched(): void
    {
        $result = $this->runTask(Result::successWithBool(true, 'truncated'));

        self::assertTrue($result->isSuccess(), 'a truncated file is a finder match');
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertTrue($result->getValue()->matched, 'the outcome must carry the matched effect');
        self::assertSame('The video is truncated, because no frame decodes 5 s before the end the file states', $result->getValue()->report?->summary);
        self::assertSame([], $result->getValue()->report->details);
    }

    public function testIntactFileIsAPlainNoOp(): void
    {
        $result = $this->runTask(Result::successWithBool(false, 'intact'));

        self::assertUnchanged($result, 'an intact file yields no finding');
        // A real "nothing wrong here" no-op, not the dry-run gate's no-op.
        self::assertFalse($result->isDryRunNoOp());
        // The result answers the question the task asks, and the measurement follows it.
        $outcome = self::assertSucceeded($result);
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame('No truncation found', $outcome->report?->summary);
        self::assertSame(['A frame decodes 5 s before the end the file states'], array_map(static fn(FileReportDetail $detail): string => $detail->text, $outcome->report->details));
    }

    public function testProbeFailureBecomesARuntimeFailure(): void
    {
        $result = $this->runTask(Result::commandFailure('ffmpeg blew up'));

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isRuntimeFailure(), 'a probe error must surface as a runtime failure');
    }

    public function testDryRunReportsIntentWithoutProbing(): void
    {
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        // The dry-run gate returns before any probe. The processor is never touched.
        $ffmpeg->expects(self::never())->method('isTruncated');
        $mediaInfo = $this->createMock(MediaInfoService::class);
        $mediaInfo->expects(self::never())->method('getMediaInfoWithInMemoryFallback');

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn(true);

        $task = new CheckVideoTruncation(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $ffmpeg,
            new TaskRunOptions(),
            $mediaInfo,
        );

        $result = $task->processItem(new TaskRunFile('/library/Show/S01E01.mkv'));

        self::assertTrue(self::assertSucceeded($result)->isEvaluated());
        self::assertTrue(self::assertSucceeded($result)->wouldChange, 'a dry run must report the would-check effect');
    }

    public function testTheProbeWindowDefaultsToFiveSeconds(): void
    {
        self::assertUnchanged($this->runTask(Result::successWithBool(false, 'intact')));

        self::assertSame([5.0], $this->windows);
    }

    public function testTheProbeWindowOptionReachesTheProcessor(): void
    {
        self::assertUnchanged($this->runTask(Result::successWithBool(false, 'intact'), options: ['probe_seconds_from_end' => 12.5]));

        self::assertSame([12.5], $this->windows);
    }

    /** @return iterable<string, array{string, float, string}> */
    public static function reportPaths(): iterable
    {
        yield 'intact' => ['intact', 12.5, 'No truncation found'];
        yield 'truncated' => ['truncated', 10.0, 'The video is truncated, because no frame decodes 10 s before the end the file states'];
        yield 'fractional probe' => ['truncated', 0.2, 'The video is truncated, because no frame decodes 0.2 s before the end the file states'];
        yield 'clamped probe' => ['truncated', -1.0, 'The video is truncated, because no frame decodes 0.1 s before the end the file states'];
        yield 'no video' => ['audio', 10.0, 'The file has no video track'];
        yield 'dry run' => ['dry', 12.5, 'Would check the last 12.5 s for truncation'];
        yield 'probe failure' => ['failure', 10.0, 'Could not check video truncation'];
        yield 'metadata failure' => ['metadata', 10.0, 'Could not read the MediaInfo'];
    }

    #[DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $mode, float $window, string $summary): void
    {
        if ($mode === 'metadata') {
            $service = self::createStub(MediaInfoService::class);
            $service->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::commandFailure('/library/episode.mkv: metadata unavailable'));
            $ffmpeg = $this->createMock(FfmpegProcessor::class);
            $ffmpeg->expects(self::never())->method('isTruncated');
            $config = self::createStub(Config::class);
            $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
            $task = new CheckVideoTruncation($config, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class), $ffmpeg, new TaskRunOptions(), $service);
            $result = $task->processItem(new TaskRunFile('/library/episode.mkv'));
            self::assertTrue($result->isFailure());
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertSame('/library/episode.mkv: metadata unavailable', $report->details[0]->text);
            return;
        }
        $probe = $mode === 'failure' ? Result::commandFailure('/library/episode.mkv: decoder broke') : Result::successWithBool($mode === 'truncated');
        $result = $this->runTask($probe, $mode === 'dry', ['probe_seconds_from_end' => $window], $mode === 'audio' ? new MediaInfoRecord() : null);
        if ($mode === 'failure') {
            self::assertTrue($result->isRuntimeFailure());
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertSame('/library/episode.mkv: decoder broke', $report->details[0]->text);
            return;
        }
        $outcome = self::assertSucceeded($result);
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame($mode === 'audio' ? ItemResolution::Skipped : ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame([false, $mode === 'truncated', $mode === 'dry'], [$outcome->changed, $outcome->matched, $outcome->wouldChange]);
        self::assertSame($summary, $outcome->report?->summary);
        // An intact file's measurement follows its answer, and a truncated file's answer holds it.
        $details = $mode === 'intact' ? [['kind' => 'text', 'text' => 'A frame decodes ' . max(0.1, $window) . ' s before the end the file states']] : [];
        self::assertSame($details, array_map(static fn($detail): array => $detail->toArray(), $outcome->report->details));
        self::assertSame(in_array($mode, ['audio', 'dry'], true) ? [] : [max(0.1, $window)], $this->windows);
    }


    /** @param Result<mixed> $result */
    private static function assertUnchanged(Result $result, string $message = ''): void
    {
        $outcome = self::assertSucceeded($result);
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(ItemResolution::Evaluated, $outcome->resolution, $message);
        self::assertSame([false, false, false], [$outcome->changed, $outcome->matched, $outcome->wouldChange], $message);
    }

}
