<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Convert;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\DetailedMediaInfoNeed;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\TrackEdit\Compiler\TrackTitleTransformer;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackPropertyRecorder;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Tasks\User\Convert\NameTracksFromMediaInfo;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\RunOptionsFactory;

/**
 * Name Tracks from MediaInfo titles each audio and subtitle track from what MediaInfo reads of
 * it, through the templates and tokens Edit Tracks titles tracks with, and leaves a track whose
 * title already matches, a kind of track whose template is blank, and a titled track when the run
 * titles only untitled ones.
 */
#[AllowMockObjectsWithoutExpectations]
final class NameTracksFromMediaInfoTest extends TestCase
{
    /** @var list<array{track: string, title: string}> */
    private array $mkvTitles = [];

    /** @var list<array<array-key, mixed>> */
    private array $ffmpegUpdates = [];

    /** @var array<array-key, array<string, bool|string|null>> The track properties mkvmerge reads from the file. */
    private array $flagsInTheFile = [];

    public function testTheDefaultTemplatesTitleTheAudioAndSubtitleTracksAndLeaveTheVideo(): void
    {
        $outcome = $this->runOn('Movie.mkv', self::remux());

        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate, 'A changed file asks the media servers for a library scan of its title.');
        self::assertSame([
            ['track' => '201', 'title' => 'English 5.1 DTS-HD MA'],
            ['track' => '202', 'title' => 'English 2.0 DD Commentary'],
            ['track' => '301', 'title' => 'English SDH'],
        ], $this->mkvTitles);
        self::assertSame('Titled 3 tracks', $outcome->report?->summary);
        self::assertSame([
            'Audio 1: Main Audio → English 5.1 DTS-HD MA',
            'Audio 2: no title → English 2.0 DD Commentary',
            'Subtitle 1: English [GRP] → English SDH',
        ], self::tags($outcome));
    }

    public function testAFileWhoseTracksHaveTheirTitlesIsLeft(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(),
            audioTracks: [new MediaInfoAudio(streamOrder: 1, uniqueId: '201', format: 'AAC', channels: 2, language: 'en', title: 'English 2.0 AAC')],
        );

        $outcome = $this->runOn('Movie.mkv', $record);

        self::assertFalse($outcome->changed);
        self::assertSame('Every track already has its title', $outcome->report?->summary);
        self::assertSame([], $this->mkvTitles);
    }

    public function testTracksWithNoTitleLeavesEveryTitledTrack(): void
    {
        $this->runOn('Movie.mkv', self::remux(), ['tracks_to_name' => NameTracksFromMediaInfo::TRACKS_UNTITLED]);

        self::assertSame([['track' => '202', 'title' => 'English 2.0 DD Commentary']], $this->mkvTitles);
    }

    public function testABlankTemplateKeepsTheTitlesOfItsKind(): void
    {
        $this->runOn('Movie.mkv', self::remux(), ['audio_title_template' => '']);

        self::assertSame([['track' => '301', 'title' => 'English SDH']], $this->mkvTitles);
    }

    public function testAVideoTemplateTitlesTheVideoTrack(): void
    {
        $this->runOn('Movie.mkv', self::remux(), ['video_title_template' => '{resolution} {codec}', 'audio_title_template' => '', 'subtitle_title_template' => '']);

        self::assertSame([['track' => '101', 'title' => '1080p HEVC']], $this->mkvTitles);
    }

    /** Every container but an MKV is copied by FFmpeg, which names each track by its stream order. */
    public function testAnMp4IsCopiedWithTheNewTitles(): void
    {
        $outcome = $this->runOn('Movie.mp4', self::remux(), ['subtitle_title_template' => '']);

        self::assertTrue($outcome->needsUpdate, 'A changed file asks the media servers for a library scan of its title.');
        self::assertSame([], $this->mkvTitles);
        self::assertSame([1, 2], array_column($this->ffmpegUpdates, 'streamIndex'));
        self::assertSame(['English 5.1 DTS-HD MA', 'English 2.0 DD Commentary'], array_column($this->ffmpegUpdates, 'newTitle'));
    }

    public function testADryRunSaysWhatItWouldTitleAndWritesNothing(): void
    {
        $outcome = $this->runOn('Movie.mkv', self::remux(), dryRun: true);

        self::assertTrue($outcome->wouldChange);
        self::assertSame('Would title 3 tracks', $outcome->report?->summary);
        self::assertSame([], $this->mkvTitles);
    }

    /**
     * A role that only the old title gives, such as an SDH subtitle or a commentary whose flag is
     * not set, keeps its word in the new title, because the new title would otherwise lose the only
     * thing that tells a person what the track is.
     */
    public function testARoleOnlyTheTitleGivesKeepsItsWord(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(mediainfoVersion: '26.05'),
            audioTracks: [
                new MediaInfoAudio(streamOrder: 1, streamKindOrder: 0, uniqueId: '201', format: 'AC-3', channels: 6, language: 'en', title: 'English'),
                new MediaInfoAudio(streamOrder: 2, streamKindOrder: 1, uniqueId: '202', format: 'AC-3', channels: 2, language: 'en', title: "Director's Commentary"),
                new MediaInfoAudio(streamOrder: 3, streamKindOrder: 2, uniqueId: '203', format: 'AC-3', channels: 2, language: 'en', title: 'Audio Description'),
            ],
            textTracks: [new MediaInfoText(streamOrder: 4, streamKindOrder: 0, uniqueId: '301', format: 'UTF-8', title: 'English SDH', language: 'en')],
        );

        $this->runOn('Movie.mkv', $record);

        self::assertSame([
            ['track' => '201', 'title' => 'English 5.1 AC-3'],
            ['track' => '202', 'title' => 'English 2.0 AC-3 Commentary'],
            ['track' => '203', 'title' => 'English 2.0 AC-3 AD'],
        ], $this->mkvTitles, 'the SDH subtitle keeps its title, and the commentary and the description keep their words');
    }

    /**
     * A subtitle whose old title marks it forced, as "(forced)" or a signs track does, keeps Forced
     * in the new title as the other roles keep their words, although the run sets no forced flag.
     * Six such tracks on lab guest 1462 lost the word. A full track that names its signs is not forced.
     */
    public function testATitleThatMarksATrackForcedKeepsTheWord(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(mediainfoVersion: '26.05'),
            textTracks: [
                new MediaInfoText(streamOrder: 1, streamKindOrder: 0, uniqueId: '301', format: 'UTF-8', title: 'English (forced)', language: 'en'),
                new MediaInfoText(streamOrder: 2, streamKindOrder: 1, uniqueId: '302', format: 'UTF-8', title: 'Signs', language: 'en'),
                new MediaInfoText(streamOrder: 3, streamKindOrder: 2, uniqueId: '303', format: 'UTF-8', title: 'Full Subtitles with Signs', language: 'en'),
                new MediaInfoText(streamOrder: 4, streamKindOrder: 3, uniqueId: '304', format: 'UTF-8', title: 'Forced SDH', language: 'en'),
            ],
        );

        $this->runOn('Movie.mkv', $record);

        self::assertSame([
            ['track' => '301', 'title' => 'English Forced'],
            ['track' => '302', 'title' => 'English Forced'],
            ['track' => '303', 'title' => 'English'],
            ['track' => '304', 'title' => 'English Forced SDH'],
        ], $this->mkvTitles);
    }

    /**
     * MediaInfo before 26.05 reads no flag of a Matroska track, so the flags come from the file, and
     * a flagged SDH subtitle and commentary keep their words under an older MediaInfo.
     */
    public function testAnOlderMediaInfoReadsTheFlagsFromTheFile(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(mediainfoVersion: '24.01'),
            audioTracks: [new MediaInfoAudio(streamOrder: 1, streamKindOrder: 0, uniqueId: '202', format: 'AC-3', channels: 2, language: 'en', title: 'Bonus')],
            textTracks: [new MediaInfoText(streamOrder: 2, streamKindOrder: 0, uniqueId: '301', format: 'UTF-8', title: 'English [GRP]', language: 'en')],
        );
        $this->flagsInTheFile = [
            '202' => ['commentary' => true, 'hearing_impaired' => false],
            '301' => ['commentary' => false, 'hearing_impaired' => true],
        ];

        $this->runOn('Movie.mkv', $record);

        self::assertSame([
            ['track' => '202', 'title' => 'English 2.0 AC-3 Commentary'],
            ['track' => '301', 'title' => 'English SDH'],
        ], $this->mkvTitles);
    }

    /** A fast read can name the core of a DTS-HD MA track alone, so a title that names the format waits for the detailed one. */
    public function testATitleThatNamesTheAudioFormatWaitsForDetailedMediaInfo(): void
    {
        $file = new TaskRunFile('/library/Movie.mkv');

        self::assertNotEquals(DetailedMediaInfoNeed::none(), $this->task([], false, self::remux())->detailedMediaInfoNeed($file));
        self::assertEquals(DetailedMediaInfoNeed::none(), $this->task(['audio_title_template' => '{language_name} {channels}'], false, self::remux())->detailedMediaInfoNeed($file));
    }

    /**
     * A Blu-ray remux: an HEVC video, a DTS-HD MA track titled by hand, an untitled commentary in
     * Dolby Digital, and an SDH subtitle titled by its release group.
     */
    private static function remux(): MediaInfoRecord
    {
        return new MediaInfoRecord(
            general: new MediaInfoGeneral(mediainfoVersion: '26.05'),
            videoTracks: [new MediaInfoVideo(streamOrder: 0, uniqueId: '101', format: 'HEVC', width: 1920, height: 1080)],
            audioTracks: [
                new MediaInfoAudio(streamOrder: 1, streamKindOrder: 0, uniqueId: '201', format: 'DTS', formatCommercialIfAny: 'DTS-HD Master Audio', channels: 6, title: 'Main Audio', language: 'en'),
                new MediaInfoAudio(streamOrder: 2, streamKindOrder: 1, uniqueId: '202', format: 'AC-3', formatCommercialIfAny: 'Dolby Digital', channels: 2, language: 'en', serviceKind: 'C'),
            ],
            textTracks: [new MediaInfoText(streamOrder: 3, streamKindOrder: 0, uniqueId: '301', format: 'UTF-8', title: 'English [GRP]', language: 'en', serviceKind: 'HI')],
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runOn(string $video, MediaInfoRecord $record, array $options = [], bool $dryRun = false): ProcessOutcome
    {
        $result = $this->task($options, $dryRun, $record)->processItem(new TaskRunFile('/library/' . $video));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function task(array $options, bool $dryRun, MediaInfoRecord $record): NameTracksFromMediaInfo
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => $dryRun]));
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $mediainfo = self::createStub(MediaInfoService::class);
        $mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($record, 'ok'));

        $mkvPropEdit = $this->createMock(MkvPropEditProcessor::class);
        $mkvPropEdit->method('setTrackTitle')->willReturnCallback(function (string $track, string $title) use (&$mkvPropEdit): MkvPropEditProcessor {
            $this->mkvTitles[] = ['track' => $track, 'title' => $title];

            return $mkvPropEdit;
        });
        $mkvPropEdit->method('applyTrackProperties')->willReturn(Result::success());
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->method('updateTrackTitles')->willReturnCallback(function (TaskRunFile $file, array $updates): Result {
            $this->ffmpegUpdates = array_values(array_map(static fn(mixed $update): array => is_array($update) ? $update : [], $updates));

            return Result::success();
        });
        $ffmpeg->method('finalize')->willReturn(Result::success());
        $recorder = self::createStub(TrackPropertyRecorder::class);
        $recorder->method('read')->willReturnCallback(fn(): Result => Result::successWithArray($this->flagsInTheFile));
        $languageUtils = new LanguageUtils();

        return new NameTracksFromMediaInfo(
            $config,
            self::createStub(LoggerInterface::class),
            new ResultHandler(FileTransferFactory::silentLogger()),
            $mediainfo,
            new TrackSnapshotService(new TrackLanguageNormalizer($languageUtils)),
            new TrackTitleTransformer(),
            $languageUtils,
            $ffmpeg,
            $mkvPropEdit,
            $recorder,
            $taskOptions,
            new TrackRoleDetector(),
        );
    }

    /** @return list<string> */
    private static function tags(ProcessOutcome $outcome): array
    {
        $tags = [];
        foreach ($outcome->report->details ?? [] as $detail) {
            foreach ($detail->kind === FileReportDetail::TAGS ? $detail->items : [] as $item) {
                $tags[] = $item['text'];
            }
        }

        return $tags;
    }
}
