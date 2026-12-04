<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\TrackLabels;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Find\FindTracksLongerThanVideo;
use App\Tasks\User\Fix\RepairDurationMismatch;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\RunOptionsFactory;

/**
 * A file matches when an audio or subtitle track ends more than the tolerance after the longest
 * video track. A track at the tolerance, a track with no duration and a file with no video
 * duration do not match, and the result task is Repair Duration Mismatch.
 */
final class FindTracksLongerThanVideoTest extends TestCase
{
    public function testATrackPastTheToleranceMatchesAndNamesEveryLongTrack(): void
    {
        $outcome = $this->decide(self::record([3600.0, 3590.0], [3655.0, 3600.0], [3620.0]));

        self::assertTrue($outcome->matched);
        self::assertSame('2 tracks run past the video, the longest by 55.0 s', $outcome->report?->summary);
        self::assertSame([['Past the video', FileReportTagTone::Found, ['Audio 1 +55.0 s', 'Subtitle 1 +20.0 s']]], self::tags($outcome));
    }

    public function testATrackAtTheToleranceStaysWithinTheVideo(): void
    {
        $outcome = $this->decide(self::record([3600.0], [3610.0], [3605.0]));

        self::assertFalse($outcome->matched);
        self::assertSame('Every track ends within 10.0 s of the video', $outcome->report?->summary);
    }

    public function testTheToleranceOptionChangesTheDecision(): void
    {
        self::assertTrue($this->decide(self::record([3600.0], [3602.0], []), ['tolerance_seconds' => 1])->matched);
        self::assertFalse($this->decide(self::record([3600.0], [3655.0], []), ['tolerance_seconds' => 60])->matched);
    }

    public function testATrackWithNoDurationIsNamedAndNeverMatches(): void
    {
        $outcome = $this->decide(self::record([3600.0], [null], [0.0]));

        self::assertFalse($outcome->matched);
        self::assertSame([['No duration to check', FileReportTagTone::Fact, ['Audio 1', 'Subtitle 1']]], self::tags($outcome));
    }

    public function testAFileWithNoVideoDurationIsSkipped(): void
    {
        $outcome = $this->decide(self::record([null], [3655.0], []));

        self::assertTrue($outcome->isSkipped());
        self::assertSame('The file has no video duration', $outcome->report?->summary);
    }

    public function testAMediaInfoFailureIsReturned(): void
    {
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::databaseFailure('unavailable'));

        self::assertTrue($this->task($service, [])->processItem(new TaskRunFile(__FILE__))->isFailure());
    }

    public function testItOffersRepairDurationMismatchForItsResults(): void
    {
        $attribute = (new \ReflectionClass(FindTracksLongerThanVideo::class))->getAttributes(\App\Tasks\Contracts\Task::class)[0]->newInstance();

        self::assertSame([RepairDurationMismatch::class], $attribute->resultTasks);
    }

    /** @param array<string, mixed> $options */
    private function decide(MediaInfoRecord $record, array $options = []): ProcessOutcome
    {
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($record, 'ok'));
        $file = new TaskRunFile(__FILE__);
        $batch = new BatchContext([$file]);
        $this->task($service, $options)->processBatch($batch);
        $outcome = $batch->getOutcome($file);
        self::assertNotNull($outcome);

        return $outcome;
    }

    /** @param array<string, mixed> $options */
    private function task(MediaInfoService $service, array $options): FindTracksLongerThanVideo
    {
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with([]));

        return new FindTracksLongerThanVideo(
            $config,
            self::createStub(LoggerInterface::class),
            new ResultHandler(FileTransferFactory::silentLogger()),
            $service,
            new TrackLabels(new LanguageUtils()),
            $runOptions,
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
        );
    }

    /**
     * @param list<?float> $video
     * @param list<?float> $audio
     * @param list<?float> $text
     */
    private static function record(array $video, array $audio, array $text): MediaInfoRecord
    {
        return new MediaInfoRecord(
            videoTracks: array_map(static fn(?float $duration): MediaInfoVideo => new MediaInfoVideo(duration: $duration), $video),
            audioTracks: array_map(static fn(?float $duration): MediaInfoAudio => new MediaInfoAudio(duration: $duration), $audio),
            textTracks: array_map(static fn(?float $duration): MediaInfoText => new MediaInfoText(duration: $duration), $text),
        );
    }

    /** @return list<array{string, FileReportTagTone, list<string>}> */
    private static function tags(ProcessOutcome $outcome): array
    {
        $tags = [];
        foreach ($outcome->report->details ?? [] as $detail) {
            if ($detail->kind === FileReportDetail::TAGS) {
                $tags[] = [$detail->label, $detail->tone, array_column($detail->items, 'text')];
            }
        }

        return $tags;
    }
}
