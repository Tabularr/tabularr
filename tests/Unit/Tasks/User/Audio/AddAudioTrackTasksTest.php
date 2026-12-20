<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Audio;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\AddedAudioTrack;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\Tasks\AudioTracks\AbstractAddAudioTrackTask;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ReportFormatNames;
use App\Tasks\Execution\ItemsAdjustment;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\ChosenItemsPlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Tasks\User\Audio\AddAc3TrackFromDtsOrTrueHd;
use App\Tasks\User\Audio\AddStereoAacTrack;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Add Stereo AAC Track and Add AC3 Track from DTS or TrueHD pick a video's main audio track, add a
 * track encoded from it after the file's own, check the new file, and leave a file that already
 * plays everywhere as it was.
 */
final class AddAudioTrackTasksTest extends TestCase
{
    /** @var list<array{count: int, added: list<AddedAudioTrack>}> */
    private array $writes = [];

    private int $installs = 0;

    private int $cleanups = 0;

    private ?TaskPlanRegistry $plans = null;

    /** @var list<string> */
    private array $finishedOutput = ['install'];

    /** Whether the setting that names formats as the media table does is on. */
    private bool $friendlyLabels = false;

    private static function audio(int $order, string $language, string $format, int $channels, ?bool $default = null, string $title = '', string $commercial = '', int $rate = 48000, float $duration = 100.0): MediaInfoAudio
    {
        return new MediaInfoAudio(
            streamOrder: $order,
            streamKindOrder: $order - 1,
            format: $format,
            formatCommercialIfAny: $commercial === '' ? null : $commercial,
            duration: $duration,
            channels: $channels,
            samplingRate: $rate,
            title: $title,
            language: $language,
            default: $default,
        );
    }

    /**
     * @param class-string<AbstractAddAudioTrackTask> $class
     * @param list<MediaInfoAudio> $audio
     * @param array<string, mixed> $options
     * @param list<\App\MediaInfo\Models\MediaInfoText> $text
     * @return Result<ProcessOutcome>
     */
    private function process(string $class, array $audio, array $options = [], bool $dry = false, ?MediaInfoRecord $written = null, string $container = 'mkv', array $text = []): Result
    {
        $this->writes = [];
        $utils = new LanguageUtils();
        $normalizer = new TrackLanguageNormalizer($utils);
        $logger = new SpyLogger();
        $run = self::createStub(RunOptions::class);
        $run->method('isDryRun')->willReturn($dry);
        $run->method('getFinishedOutputValue')->willReturn($this->finishedOutput[0]);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($run);
        $config->method('settingBool')->willReturnCallback(fn(string $key): bool => $key === 'ui.mediainfo_friendly_labels' && $this->friendlyLabels);
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(streamOrder: 0)], audioTracks: $audio, textTracks: $text);
        $media = self::createStub(MediaInfoService::class);
        $media->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($record));
        $media->method('getMediaInfoForPathInMemory')->willReturnCallback(function () use ($written, $audio): Result {
            return Result::successWithObject($written ?? new MediaInfoRecord(
                videoTracks: [new MediaInfoVideo(streamOrder: 0)],
                audioTracks: [...$audio, ...array_map(
                    fn(AddedAudioTrack $track, int $offset): MediaInfoAudio => self::audio(count($audio) + 1 + $offset, 'en', $track->encoder === 'aac' ? 'AAC' : 'AC-3', $track->channels),
                    $this->writes[0]['added'] ?? [],
                    array_keys($this->writes[0]['added'] ?? []),
                )],
            ));
        });
        $ffmpeg = self::createStub(FfmpegProcessor::class);
        $ffmpeg->method('addAudioTracks')->willReturnCallback(function (TaskRunFile $file, int $count, array $added): Result {
            $this->writes[] = ['count' => $count, 'added' => array_values(array_filter($added, static fn(mixed $track): bool => $track instanceof AddedAudioTrack))];

            return Result::success();
        });
        $ffmpeg->method('getTempFile')->willReturn('/library/.tmp/Movie.out.mkv');
        $ffmpeg->method('finalize')->willReturnCallback(function (): Result {
            $this->installs++;

            return Result::successWithString('/library/Movie.mkv');
        });
        $ffmpeg->method('cleanup')->willReturnCallback(function (): void {
            $this->cleanups++;
        });
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $task = new $class(
            $config,
            $logger,
            new ResultHandler($logger),
            $media,
            new TrackSnapshotService($normalizer),
            $ffmpeg,
            new TrackRoleDetector(),
            $normalizer,
            $utils,
            $taskOptions,
            $this->plans ?? new TaskPlanRegistry(),
        );
        $file = new TaskRunFile('/library/Movie.' . $container);

        return $task->processItem($file);
    }

    private static function outcome(mixed $result): ProcessOutcome
    {
        self::assertInstanceOf(Result::class, $result);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    public function testAStereoAacTrackIsMadeFromTheDefaultTrackAndAddedAfterTheOthers(): void
    {
        $outcome = self::outcome($this->process(AddStereoAacTrack::class, [
            self::audio(1, 'fr', 'AC-3', 6),
            self::audio(2, 'en', 'DTS', 6, default: true, title: 'DTS-HD MA 5.1', commercial: 'DTS-HD Master Audio'),
        ]));

        self::assertTrue($outcome->changed);
        self::assertCount(1, $this->writes);
        self::assertSame(2, $this->writes[0]['count'], 'the new track comes after the two audio tracks the file has');
        $added = $this->writes[0]['added'][0];
        self::assertSame(1, $added->sourceAudioIndex, 'the Default track, the second audio track, is the main one');
        self::assertSame('aac', $added->encoder);
        self::assertSame(2, $added->channels);
        self::assertSame(AddStereoAacTrack::DEFAULT_BITRATE_KBPS, $added->bitrateKbps);
        self::assertSame('eng', $added->language, 'the new track takes its source language as the three letters both containers hold');
        self::assertSame('', $added->title, 'the source title DTS-HD MA 5.1 would name the new track wrongly, so it takes none');
        self::assertSame('', $added->filter);
        self::assertFalse($added->isDefault);
        self::assertSame(1, $this->installs);
        self::assertNotNull($outcome->report);
        self::assertSame('Added 1 stereo AAC track', $outcome->report->summary);
        self::assertSame(FileReportTagTone::Added, $outcome->report->details[0]->tone);
    }

    public function testTheFirstTrackIsTheMainOneWhenNoneIsDefaultAndACommentaryNeverIs(): void
    {
        self::outcome($this->process(AddStereoAacTrack::class, [
            self::audio(1, 'en', 'AC-3', 2, title: "Director's Commentary"),
            self::audio(2, 'en', 'E-AC-3', 6),
        ]));

        self::assertSame(1, $this->writes[0]['added'][0]->sourceAudioIndex);
    }

    public function testAFileWhoseMainTrackIsAlreadyStereoAacKeepsItsTracks(): void
    {
        $outcome = self::outcome($this->process(AddStereoAacTrack::class, [self::audio(1, 'en', 'AAC', 2, default: true)]));

        self::assertFalse($outcome->changed);
        self::assertSame([], $this->writes);
        self::assertSame('The main audio track is already a stereo AAC track', $outcome->report?->summary);
    }

    public function testAFileWithAStereoAacTrackInTheMainLanguageKeepsItsTracks(): void
    {
        $outcome = self::outcome($this->process(AddStereoAacTrack::class, [
            self::audio(1, 'en', 'DTS', 6, default: true),
            self::audio(2, 'en', 'AAC', 2),
        ]));

        self::assertSame([], $this->writes);
        self::assertSame('The file already has a stereo AAC track in English', $outcome->report?->summary);
    }

    public function testAStereoAacTrackInAnotherLanguageDoesNotCount(): void
    {
        self::outcome($this->process(AddStereoAacTrack::class, [
            self::audio(1, 'en', 'DTS', 6, default: true),
            self::audio(2, 'fr', 'AAC', 2),
        ]));

        self::assertCount(1, $this->writes);
    }

    public function testEveryLanguageGivesTheMainTrackOfEachLanguageItsOwnTrack(): void
    {
        self::outcome($this->process(AddStereoAacTrack::class, [
            self::audio(1, 'en', 'DTS', 6, default: true),
            self::audio(2, 'en', 'AC-3', 2, title: 'Commentary'),
            self::audio(3, 'de', 'AC-3', 6),
        ], ['every_language' => true]));

        self::assertSame([0, 2], array_map(static fn(AddedAudioTrack $track): int => $track->sourceAudioIndex, $this->writes[0]['added']));
        self::assertSame(['eng', 'deu'], array_map(static fn(AddedAudioTrack $track): string => $track->language, $this->writes[0]['added']));
    }

    public function testTheOptionsReachTheNewTrack(): void
    {
        self::outcome($this->process(AddStereoAacTrack::class, [self::audio(1, 'en', 'TrueHD', 8, default: true, rate: 96000)], [
            'bitrate_kbps' => 256, 'downmix' => AddStereoAacTrack::DOWNMIX_DIALOGUE, 'track_title' => 'Stereo', 'make_default' => true,
        ]));

        $added = $this->writes[0]['added'][0];
        self::assertSame(256, $added->bitrateKbps);
        self::assertSame(AddStereoAacTrack::DIALOGUE_FILTER, $added->filter);
        self::assertSame('Stereo', $added->title);
        self::assertTrue($added->isDefault);
        self::assertSame(48000, $added->sampleRate, 'a 96 kHz source is written at 48 kHz');
    }

    public function testAnAc3TrackIsMadeFromTrueHdAndASevenPointOneTrackIsMixedToFivePointOne(): void
    {
        $outcome = self::outcome($this->process(AddAc3TrackFromDtsOrTrueHd::class, [
            self::audio(1, 'en', 'MLP FBA', 8, default: true, commercial: 'Dolby TrueHD with Dolby Atmos'),
        ]));

        $added = $this->writes[0]['added'][0];
        self::assertSame('ac3', $added->encoder);
        self::assertSame(6, $added->channels);
        self::assertSame(640, $added->bitrateKbps);
        self::assertSame('Added 1 AC3 track', $outcome->report?->summary);
    }

    public function testAnAc3TrackIsMadeFromAStereoDtsTrackWithTwoChannels(): void
    {
        self::outcome($this->process(AddAc3TrackFromDtsOrTrueHd::class, [self::audio(1, 'ja', 'DTS', 2, default: true)]));

        self::assertSame(2, $this->writes[0]['added'][0]->channels);
        self::assertSame('jpn', $this->writes[0]['added'][0]->language);
    }

    public function testAFileWhoseMainTrackIsNotDtsOrTrueHdKeepsItsTracks(): void
    {
        $outcome = self::outcome($this->process(AddAc3TrackFromDtsOrTrueHd::class, [
            self::audio(1, 'en', 'AAC', 6, default: true),
            self::audio(2, 'en', 'DTS', 6),
        ]));

        self::assertSame([], $this->writes);
        self::assertSame('The main audio track is AAC, which this task does not add a track for', $outcome->report?->summary);
    }

    /**
     * The skip names the main track's format as the media table does while that setting is on, MP3
     * for MediaInfo's "MPEG Audio" of Layer 3, because one stored sentence serves every file it names.
     */
    public function testTheSkipNamesTheMainTracksFormatAsTheMediaTableDoes(): void
    {
        $mp3 = new MediaInfoAudio(streamOrder: 1, streamKindOrder: 0, format: 'MPEG Audio', formatProfile: 'Layer 3', duration: 100.0, channels: 2, samplingRate: 48000, language: 'en', default: true);

        $this->friendlyLabels = true;
        $named = self::outcome($this->process(AddAc3TrackFromDtsOrTrueHd::class, [$mp3]))->report;
        $this->friendlyLabels = false;
        $raw = self::outcome($this->process(AddAc3TrackFromDtsOrTrueHd::class, [$mp3]))->report;

        self::assertSame('The main audio track is MP3, which this task does not add a track for', $named?->summary);
        self::assertSame('The main audio track is MPEG Audio, which this task does not add a track for', $raw?->summary);
    }

    /** Choose New Tracks names each track by MediaInfo's format and lists the formats, so a page names them as the media table does. */
    public function testChooseNewTracksListsTheFormatsOfItsTracks(): void
    {
        $outcome = self::outcome($this->process(AddStereoAacTrack::class, [
            self::audio(1, 'en', 'MLP FBA', 8, default: true),
            self::audio(2, 'fr', 'DTS', 6),
        ], dry: true));

        self::assertNotNull($outcome->report);
        self::assertSame(['Stereo AAC track from English, Audio 1, MLP FBA', 'Stereo AAC track from French, Audio 2, DTS'], array_column(ItemsAdjustment::itemsOf($outcome->report->adjustment), 'label'));
        self::assertSame(['Stereo AAC track from English, Audio 1, TrueHD', 'Stereo AAC track from French, Audio 2, DTS'], array_column(ItemsAdjustment::itemsOf(ReportFormatNames::shown($outcome->report, true)->adjustment), 'label'));
    }

    public function testAnEac3TrackInTheLanguageDoesNotStandInForAc3(): void
    {
        self::outcome($this->process(AddAc3TrackFromDtsOrTrueHd::class, [
            self::audio(1, 'en', 'DTS', 6, default: true),
            self::audio(2, 'en', 'E-AC-3', 6),
        ]));
        self::assertCount(1, $this->writes);

        $outcome = self::outcome($this->process(AddAc3TrackFromDtsOrTrueHd::class, [
            self::audio(1, 'en', 'DTS', 6, default: true),
            self::audio(2, 'en', 'AC-3', 6),
        ]));
        self::assertSame('The file already has an AC3 track in English', $outcome->report?->summary);
    }

    public function testADryRunWritesNothingAndSaysWhatItWouldAddWithTheNewTracksToChoose(): void
    {
        $outcome = self::outcome($this->process(AddAc3TrackFromDtsOrTrueHd::class, [
            self::audio(1, 'en', 'DTS', 6, default: true),
            self::audio(2, 'de', 'DTS', 6),
        ], dry: true));

        self::assertSame([], $this->writes);
        self::assertSame(0, $this->installs);
        self::assertTrue($outcome->wouldChange);
        self::assertSame('Would add 1 AC3 track', $outcome->report?->summary);
        self::assertNotNull($outcome->report);
        $adjustment = $outcome->report->adjustment;
        self::assertTrue($adjustment[ItemsAdjustment::KEEPING_NONE_IS_ORIGINAL] ?? false);
        $items = ItemsAdjustment::itemsOf($adjustment);
        self::assertSame(
            [['stream:1', true], ['stream:2', false]],
            array_map(static fn(array $item): array => [$item['id'], $item['kept']], $items),
        );
        self::assertStringStartsWith('AC3 track from English, Audio 1, DTS', $items[0]['label']);
    }

    public function testChooseNewTracksAddsTheTracksThePersonKept(): void
    {
        $this->plans = new TaskPlanRegistry();
        $plan = ChosenItemsPlan::fromArray(['version' => 1, 'entries' => [
            ['media_file_id' => 42, 'path' => '/library/Movie.mkv', 'items' => [['id' => 'stream:1', 'kept' => false], ['id' => 'stream:2', 'kept' => true]]],
        ]])->getValue();
        $this->plans->initialize($plan, ['/library/Movie.mkv' => $plan->entries()[0]]);

        self::outcome($this->process(AddAc3TrackFromDtsOrTrueHd::class, [
            self::audio(1, 'en', 'DTS', 6, default: true),
            self::audio(2, 'de', 'DTS', 6),
        ]));

        self::assertSame([1], array_map(static fn(AddedAudioTrack $track): int => $track->sourceAudioIndex, $this->writes[0]['added']));
    }

    public function testWaitWhenUnsureHoldsAGuessedMainTrackAndInstallsADefaultOne(): void
    {
        $this->finishedOutput = ['wait-when-unsure'];
        $guessed = self::outcome($this->process(AddStereoAacTrack::class, [
            self::audio(1, 'en', 'DTS', 6),
            self::audio(2, 'fr', 'AC-3', 6),
        ]));
        self::assertNotNull($guessed->reviewReason);
        self::assertStringContainsString(NameMark::fromStars('no audio track is marked *Default*'), $guessed->reviewReason);
        // The row of Staged Files leaves out the report's sentence that is the reason, so the
        // cause is said once.
        self::assertSame([$guessed->reviewReason], array_values(array_filter(array_map(static fn(FileReportDetail $detail): string => $detail->text, $guessed->report->details ?? []))));

        $sure = self::outcome($this->process(AddStereoAacTrack::class, [
            self::audio(1, 'en', 'DTS', 6, default: true),
            self::audio(2, 'fr', 'AC-3', 6),
        ]));
        self::assertNull($sure->reviewReason);
    }

    public function testANewFileThatLostATrackIsDeletedAndTheOriginalStays(): void
    {
        $result = $this->process(AddStereoAacTrack::class, [self::audio(1, 'en', 'DTS', 6, default: true)], written: new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0)],
            audioTracks: [self::audio(1, 'en', 'DTS', 6)],
        ));

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('The new file does not hold every track', $result->getMessage());
        self::assertSame(0, $this->installs);
        self::assertSame(1, $this->cleanups);
    }

    public function testANewFileThatLostASubtitleIsDeleted(): void
    {
        $audio = [self::audio(1, 'en', 'DTS', 6, default: true)];
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(streamOrder: 0)], audioTracks: [...$audio, self::audio(2, 'en', 'AAC', 2)]);
        $result = $this->process(AddStereoAacTrack::class, $audio, written: $record, text: [new \App\MediaInfo\Models\MediaInfoText(streamOrder: 3, language: 'en')]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('1 subtitle tracks, and the new file 1, 2, and 0', $result->getMessage());
        self::assertSame(0, $this->installs);
    }

    public function testANewTrackShorterThanItsSourceFailsTheRun(): void
    {
        $result = $this->process(AddStereoAacTrack::class, [self::audio(1, 'en', 'DTS', 6, default: true)], written: new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0)],
            audioTracks: [self::audio(1, 'en', 'DTS', 6), self::audio(2, 'en', 'AAC', 2, duration: 60.0)],
        ));

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('The new audio track does not run as long as its source', $result->getMessage());
        self::assertSame(0, $this->installs);
    }

    public function testAnAviIsSkippedBecauseItsContainerTakesNoNewTrack(): void
    {
        $outcome = self::outcome($this->process(AddStereoAacTrack::class, [self::audio(1, 'en', 'AC-3', 6, default: true)], container: 'avi'));

        self::assertTrue($outcome->isSkipped());
        self::assertSame([], $this->writes);
    }
}
