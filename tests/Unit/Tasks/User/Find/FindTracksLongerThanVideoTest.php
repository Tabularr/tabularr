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
use App\Tasks\Batch\Results\BlockedReasons;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\TrackLabels;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Find\FindTracksLongerThanVideo;
use App\Tasks\User\Fix\RepairDurationMismatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\TaskKeys;

/**
 * A file matches when a track of the kind Tracks to Compare names ends more than the tolerance
 * after the longest video track. A track at the tolerance, a track with no duration, a track of
 * the other kind and a file with no video duration do not match, and the result task is Repair
 * Duration Mismatch.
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
        self::assertSame('Every audio and subtitle track ends within 10.0 s of the video', $outcome->report?->summary);
    }

    /**
     * One file with a long audio track and a long subtitle track, under each choice of Tracks
     * to Compare and with the option left out.
     *
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function trackChoices(): iterable
    {
        yield 'left out' => [[], ['Audio 1 +55.0 s', 'Subtitle 1 +20.0 s']];
        yield 'Audio and Subtitles' => [['tracks_to_compare' => 'both'], ['Audio 1 +55.0 s', 'Subtitle 1 +20.0 s']];
        yield 'Audio' => [['tracks_to_compare' => 'audio'], ['Audio 1 +55.0 s']];
        yield 'Subtitles' => [['tracks_to_compare' => 'subtitles'], ['Subtitle 1 +20.0 s']];
        yield 'a value the option does not offer' => [['tracks_to_compare' => 'video'], ['Audio 1 +55.0 s', 'Subtitle 1 +20.0 s']];
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string> $long
     */
    #[DataProvider('trackChoices')]
    public function testTracksToCompareNamesOnlyTheChosenKind(array $options, array $long): void
    {
        $outcome = $this->decide(self::record([3600.0], [3655.0], [3620.0]), $options);

        self::assertTrue($outcome->matched);
        self::assertSame([['Past the video', FileReportTagTone::Found, $long]], self::tags($outcome));
    }

    public function testWithAudioALongSubtitleTrackNeverListsTheFile(): void
    {
        $outcome = $this->decide(self::record([3600.0], [3600.0, null], [3700.0, null]), ['tracks_to_compare' => 'audio']);

        self::assertFalse($outcome->matched);
        self::assertSame('Every track that has a duration ends within 10.0 s of the video', $outcome->report?->summary);
        self::assertSame([['No duration to check', FileReportTagTone::Fact, ['Audio 2']]], self::tags($outcome));
    }

    public function testWithSubtitlesALongAudioTrackNeverListsTheFile(): void
    {
        $outcome = $this->decide(self::record([3600.0], [3700.0, null], [3600.0, null]), ['tracks_to_compare' => 'subtitles']);

        self::assertFalse($outcome->matched);
        self::assertSame('Every track that has a duration ends within 10.0 s of the video', $outcome->report?->summary);
        self::assertSame([['No duration to check', FileReportTagTone::Fact, ['Subtitle 2']]], self::tags($outcome));
    }

    /**
     * A preset or a schedule saved before the option existed carries the task's other options
     * only, and a run of it takes the declared default over the task's own defaults, as
     * TaskOptionApplier merges them, so it still compares both kinds.
     */
    public function testASavedPresetWithoutTheOptionStillComparesBothKinds(): void
    {
        /** @var array<string, mixed> $defaults */
        $defaults = (new TaskRegistry())->all()[TaskKeys::of(FindTracksLongerThanVideo::class)]->getDefaultOptions();
        self::assertSame('both', $defaults['tracks_to_compare'] ?? null);

        $saved = ['tolerance_seconds' => 10, 'skip_processed' => false];
        $outcome = $this->decide(self::record([3600.0], [3655.0], [3620.0]), array_merge($defaults, $saved));

        self::assertSame([['Past the video', FileReportTagTone::Found, ['Audio 1 +55.0 s', 'Subtitle 1 +20.0 s']]], self::tags($outcome));
    }

    public function testTheToleranceOptionChangesTheDecision(): void
    {
        self::assertTrue($this->decide(self::record([3600.0], [3602.0], []), ['tolerance_seconds' => 1])->matched);
        self::assertFalse($this->decide(self::record([3600.0], [3655.0], []), ['tolerance_seconds' => 60])->matched);
    }

    /**
     * A track with no duration was not compared, so the file is no file whose every track ends within
     * the video: the reason says every track that has a duration does, names the others, and is one the
     * task monitor lists under Blocked, because nobody knows where those tracks end.
     */
    public function testATrackWithNoDurationIsNamedAndNeverMatches(): void
    {
        $outcome = $this->decide(self::record([3600.0], [null, 3605.0], [0.0]));

        self::assertFalse($outcome->matched);
        self::assertSame('Every track that has a duration ends within 10.0 s of the video', $outcome->report?->summary);
        self::assertTrue(BlockedReasons::contain(FindTracksLongerThanVideo::class, (string) $outcome->report?->summary), 'A track that was not compared keeps the file from reading as one that needed nothing.');
        self::assertFalse(BlockedReasons::contain(FindTracksLongerThanVideo::class, 'Every audio and subtitle track ends within 10.0 s of the video'), 'The control: a file whose every track was compared needed nothing.');
        self::assertSame([['No duration to check', FileReportTagTone::Fact, ['Audio 1', 'Subtitle 1']]], self::tags($outcome));
    }

    /**
     * A file whose every compared track has no duration has nothing to compare either, so
     * "Every audio track ends within" would be true of no track, and the file is skipped with
     * the tracks it could not check named.
     *
     * @param array<string, mixed> $options
     * @param list<string> $undated
     */
    #[DataProvider('noComparedTrackWithADuration')]
    public function testAFileWhoseEveryComparedTrackHasNoDurationIsSkipped(MediaInfoRecord $record, array $options, array $undated): void
    {
        $outcome = $this->decide($record, $options);

        self::assertTrue($outcome->isSkipped());
        self::assertFalse($outcome->matched);
        self::assertSame('No track to compare has a duration', $outcome->report?->summary);
        self::assertSame([['No duration to check', FileReportTagTone::Fact, $undated]], self::tags($outcome));
    }

    /** @return iterable<string, array{MediaInfoRecord, array<string, mixed>, list<string>}> */
    public static function noComparedTrackWithADuration(): iterable
    {
        yield 'both' => [self::record([3600.0], [null], [0.0]), [], ['Audio 1', 'Subtitle 1']];
        yield 'audio' => [self::record([3600.0], [null, null], [3655.0]), ['tracks_to_compare' => 'audio'], ['Audio 1', 'Audio 2']];
        yield 'subtitles' => [self::record([3600.0], [3655.0], [null]), ['tracks_to_compare' => 'subtitles'], ['Subtitle 1']];
    }

    public function testAFileWithNoVideoDurationIsSkipped(): void
    {
        $outcome = $this->decide(self::record([null], [3655.0], []));

        self::assertTrue($outcome->isSkipped());
        self::assertSame('The file has no video duration', $outcome->report?->summary);
    }

    /**
     * A file with no track of the chosen kind has nothing to compare, so "Every subtitle track
     * ends within" would be true of no track, and the file is skipped instead.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('noTrackOfTheChosenKind')]
    public function testAFileWithNoTrackOfTheChosenKindIsSkipped(MediaInfoRecord $record, array $options, string $summary): void
    {
        $outcome = $this->decide($record, $options);

        self::assertTrue($outcome->isSkipped());
        self::assertSame($summary, $outcome->report?->summary);
    }

    /** @return iterable<string, array{MediaInfoRecord, array<string, mixed>, string}> */
    public static function noTrackOfTheChosenKind(): iterable
    {
        yield 'subtitles' => [self::record([3600.0], [3655.0], []), ['tracks_to_compare' => 'subtitles'], 'The file has no subtitle track'];
        yield 'audio' => [self::record([3600.0], [], [3655.0]), ['tracks_to_compare' => 'audio'], 'The file has no audio track'];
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
