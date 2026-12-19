<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Audio;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaManager\Models\MediaManagerFileRecord;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\MediaProcessing\SpokenLanguage\HeardLanguage;
use App\MediaProcessing\SpokenLanguage\SpokenLanguageListener;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ReportFormatNames;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\TrackEdit\TrackEditApplier;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackPropertyRecorder;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Tasks\TrackEdit\TrackSourceMatcher;
use App\Tasks\TrackEdit\UndeterminedLanguageFinder;
use App\Tasks\User\Audio\MarkCommentaryTracks;
use App\Tasks\User\Audio\SetUndeterminedAudioLanguages;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Logging\SpyLogger;

/**
 * Mark Commentary Tracks and Set Languages of Undetermined Audio Tracks write one flag or one
 * language through Edit Tracks' applier, in place for an MKV, and list each track they leave with
 * the reason.
 */
final class TrackPropertyTasksTest extends TestCase
{
    /** @var list<string> the mkvpropedit setters the run queued, as "uid flag=value" */
    private array $set = [];

    private int $applied = 0;

    /** @var list<string> */
    private array $ffmpegEdits = [];

    /** @var array<array-key, array<string, bool|string|null>> the flags the file itself holds, as mkvmerge reads them */
    private array $inTheFile = [];

    private static function audio(int $order, string $language, string $title = '', ?bool $default = null, string $serviceKind = '', string $format = 'AC-3'): MediaInfoAudio
    {
        return new MediaInfoAudio(streamOrder: $order, streamKindOrder: $order - 1, uniqueId: (string) (100 + $order), format: $format, channels: 6, title: $title, language: $language, serviceKind: $serviceKind === '' ? null : $serviceKind, default: $default, forced: false);
    }

    /**
     * @param list<MediaInfoAudio> $audio
     * @param list<MediaInfoText> $text
     */
    private static function record(array $audio, array $text = [], string $version = '26.05'): MediaInfoRecord
    {
        return new MediaInfoRecord(
            general: new MediaInfoGeneral(mediainfoVersion: $version),
            videoTracks: [new MediaInfoVideo(streamOrder: 0, uniqueId: '100', default: true, forced: false)],
            audioTracks: $audio,
            textTracks: $text,
        );
    }

    private function applier(bool $dry): TrackEditApplier
    {
        $mkv = self::createStub(MkvPropEditProcessor::class);
        $mkv->method('setTrackCommentary')->willReturnCallback(function (string $key, bool $on) use ($mkv): MkvPropEditProcessor {
            $this->set[] = $key . ' commentary=' . ($on ? '1' : '0');

            return $mkv;
        });
        $mkv->method('setTrackLanguage')->willReturnCallback(function (string $key, string $language) use ($mkv): MkvPropEditProcessor {
            $this->set[] = $key . ' language=' . $language;

            return $mkv;
        });
        $mkv->method('applyTrackProperties')->willReturnCallback(function () use ($dry): Result {
            $this->applied++;

            return $dry ? Result::dryRunNoOp('Dry run.') : Result::success();
        });
        $ffmpeg = self::createStub(FfmpegProcessor::class);
        $ffmpeg->method('applyTrackEdits')->willReturnCallback(function (TaskRunFile $file, array $args) use ($dry): Result {
            $this->ffmpegEdits = array_values(array_map(static fn(mixed $arg): string => is_string($arg) ? $arg : '', $args));

            return $dry ? Result::dryRunNoOp('Dry run.') : Result::success();
        });
        $recorder = self::createStub(TrackPropertyRecorder::class);
        $recorder->method('read')->willReturnCallback(fn(): Result => Result::successWithArray($this->inTheFile));
        $normalizer = new TrackLanguageNormalizer(new LanguageUtils());

        return new TrackEditApplier($mkv, self::createStub(MkvMergeProcessor::class), $ffmpeg, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class), $recorder, $normalizer, new TrackSourceMatcher($normalizer));
    }

    /** @return array{Config, SpyLogger} */
    private static function config(bool $dry): array
    {
        $run = self::createStub(RunOptions::class);
        $run->method('isDryRun')->willReturn($dry);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($run);

        return [$config, new SpyLogger()];
    }

    private static function files(?string $original): MediaFileRepository
    {
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findFileById')->willReturn(FileLookup::found(new MediaFile(42, 1, 1, '/library/Movie.mkv', 'Movie.mkv', 'mkv', 100, null, 0, null, null, '', originalLanguage: $original)));

        return $files;
    }

    private static function file(string $name): TaskRunFile
    {
        $file = new TaskRunFile('/library/' . $name);
        $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => 42]);

        return $file;
    }

    /**
     * @param array<string, mixed> $options
     * @return Result<ProcessOutcome>
     */
    private function mark(MediaInfoRecord $record, array $options = [], bool $dry = false, string $name = 'Movie.mkv'): Result
    {
        $this->set = [];
        [$config, $logger] = self::config($dry);
        $media = self::createStub(MediaInfoService::class);
        $media->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($record));
        $utils = new LanguageUtils();
        $options_ = new TaskRunOptions();
        $options_->initialize($options);
        $recorder = self::createStub(TrackPropertyRecorder::class);
        $recorder->method('read')->willReturnCallback(fn(): Result => Result::successWithArray($this->inTheFile));
        $task = new MarkCommentaryTracks($config, $logger, new ResultHandler($logger), $media, new TrackSnapshotService(new TrackLanguageNormalizer($utils)), self::files(null), $this->applier($dry), $recorder, $utils, $options_, \Tests\Support\Tasks\LiveFileQueryFactory::create());

        return $task->processItem(self::file($name));
    }

    /**
     * @param list<string> $managerLanguages
     * @param array<string, mixed> $options
     * @return Result<ProcessOutcome>
     */
    private function setLanguages(MediaInfoRecord $record, ?string $original, array $managerLanguages, array $options = [], bool $dry = false, string $name = 'Movie (2001).mkv', ?HeardLanguage $heard = null): Result
    {
        return $this->setLanguagesTask($record, $original, $managerLanguages, $options, $dry, $heard, new SpyLogger())->processItem(self::file($name));
    }

    /**
     * @param list<string> $managerLanguages
     * @param array<string, mixed> $options
     */
    private function setLanguagesTask(MediaInfoRecord $record, ?string $original, array $managerLanguages, array $options, bool $dry, ?HeardLanguage $heard, SpyLogger $logger): SetUndeterminedAudioLanguages
    {
        $this->set = [];
        [$config] = self::config($dry);
        $media = self::createStub(MediaInfoService::class);
        $media->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($record));
        $utils = new LanguageUtils();
        $normalizer = new TrackLanguageNormalizer($utils);
        $managers = self::createStub(MediaManagerSatelliteRepository::class);
        $managers->method('findFileByMediaFileId')->willReturn($managerLanguages === [] ? null : new MediaManagerFileRecord(1, 42, 1, 'radarr', '7', null, null, $managerLanguages, null, null, null, [], 0, false, null, '', ''));
        $options_ = new TaskRunOptions();
        $options_->initialize($options);
        $task = new SetUndeterminedAudioLanguages(
            $config,
            $logger,
            new ResultHandler($logger),
            $media,
            new TrackSnapshotService($normalizer),
            self::files($original),
            $managers,
            new UndeterminedLanguageFinder($normalizer, $utils, new TrackRoleDetector()),
            $this->applier($dry),
            $utils,
            $options_,
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
            self::listener($heard),
        );

        return $task;
    }

    /** A speech language model that is not installed, or one that hears `$heard` in every track. */
    private static function listener(?HeardLanguage $heard): SpokenLanguageListener
    {
        $listener = self::createStub(SpokenLanguageListener::class);
        $listener->method('isInstalled')->willReturn($heard !== null);
        if ($heard !== null) {
            $listener->method('listen')->willReturn(Result::successWithObject($heard));
        }

        return $listener;
    }

    private static function outcome(mixed $result): ProcessOutcome
    {
        self::assertInstanceOf(Result::class, $result);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    /** @return list<string> */
    private static function lines(ProcessOutcome $outcome): array
    {
        return array_values(array_filter(array_map(static fn($detail): string => $detail->text, $outcome->report->details ?? [])));
    }

    /**
     * The task monitor names a track's format as the media table does, TrueHD for MediaInfo's
     * "MLP FBA", in the row of the tracks a run marked and in the line of a track it left, while
     * the stored report keeps MediaInfo's own format.
     */
    public function testTheMonitorNamesAMarkedTracksFormatAsTheMediaTableDoes(): void
    {
        $report = self::outcome($this->mark(self::record([
            self::audio(1, 'en', 'English', default: true, format: 'MLP FBA'),
            self::audio(2, 'en', "Director's Commentary", default: false, format: 'MLP FBA'),
        ])))->report;
        self::assertNotNull($report);

        $shown = ReportFormatNames::shown($report, true);

        self::assertSame("Audio 2, TrueHD, Director's Commentary", $shown->details[0]->items[0]['title']);
        self::assertSame("Audio 2, MLP FBA, Director's Commentary", $report->details[0]->items[0]['title']);
    }

    /** A language a run set is named with the track's format as the media table names it. */
    public function testTheMonitorNamesTheFormatOfATrackWhoseLanguageWasSet(): void
    {
        $report = self::outcome($this->setLanguages(self::record([self::audio(1, 'und', format: 'MLP FBA')]), 'Japanese', ['Japanese']))->report;
        self::assertNotNull($report);

        self::assertStringStartsWith('Audio 1, TrueHD.', ReportFormatNames::shown($report, true)->details[0]->items[0]['title']);
    }

    public function testACommentaryTrackBesideTheFilmsOwnIsMarkedWhereItStands(): void
    {
        $outcome = self::outcome($this->mark(self::record([
            self::audio(1, 'en', 'English', default: true, format: 'DTS'),
            self::audio(2, 'en', "Director's Commentary", default: false),
        ])));

        self::assertTrue($outcome->changed);
        self::assertSame(['102 commentary=1'], $this->set);
        self::assertSame(1, $this->applied);
        self::assertSame('Marked 1 audio track as commentary', $outcome->report?->summary);
    }

    /**
     * A file can hold its subtitles before its audio, and MediaInfo lists each kind on its own, so
     * the edit names the tracks in the file's own order, which Edit Tracks reads as nothing moved
     * and writes in place rather than as a new copy.
     */
    public function testAFileWhoseSubtitlesComeFirstIsStillEditedWhereItStands(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(mediainfoVersion: '26.05'),
            videoTracks: [new MediaInfoVideo(streamOrder: 0, uniqueId: '100', default: true, forced: false)],
            audioTracks: [self::audio(2, 'en', 'English', default: true), self::audio(3, 'en', 'Commentary', default: false)],
            textTracks: [new MediaInfoText(streamOrder: 1, streamKindOrder: 0, uniqueId: '101', format: 'UTF-8', title: '', language: 'en', default: false, forced: false)],
        );

        self::outcome($this->mark($record));

        self::assertSame(['103 commentary=1'], $this->set);
    }

    /**
     * MediaInfo before 26.05 reads no flag of a Matroska track, so on lab guest 1392 a second run
     * reported "Marked 2 tracks" where it wrote one. The task reads the file's own flags then, and
     * counts only the tracks it marks.
     */
    public function testAFlagMediaInfoCannotReadIsReadFromTheFileBeforeTheCount(): void
    {
        $this->inTheFile = ['102' => ['commentary' => true], '103' => ['commentary' => false]];
        $record = self::record(
            [self::audio(1, 'en', 'English', default: true), self::audio(2, 'en', 'Commentary', default: false)],
            [new MediaInfoText(streamOrder: 3, streamKindOrder: 0, uniqueId: '103', format: 'UTF-8', title: 'Commentary', language: 'en', default: false, forced: false)],
            '25.04',
        );

        $outcome = self::outcome($this->mark($record, ['include_subtitles' => true]));
        self::assertSame('Marked 1 track as commentary', $outcome->report?->summary);
        self::assertSame(['103 commentary=1'], $this->set);

        $this->inTheFile['103']['commentary'] = true;
        $already = self::outcome($this->mark($record, ['include_subtitles' => true]));
        self::assertSame('Every commentary track is already marked', $already->report?->summary);
        $this->inTheFile = [];
    }

    public function testEveryLanguagesWordFindsItsCommentaryInAnyCase(): void
    {
        self::assertTrue(MarkCommentaryTracks::namesACommentary('Audiokommentar des Regisseurs', MarkCommentaryTracks::DEFAULT_TITLE_WORDS));
        self::assertTrue(MarkCommentaryTracks::namesACommentary('COMMENTAIRE AUDIO', MarkCommentaryTracks::DEFAULT_TITLE_WORDS));
        self::assertFalse(MarkCommentaryTracks::namesACommentary('English 5.1', MarkCommentaryTracks::DEFAULT_TITLE_WORDS));
    }

    public function testTheDefaultTrackTheOnlyTrackAndANegatedTitleAreLeftAndListed(): void
    {
        $default = self::outcome($this->mark(self::record([
            self::audio(1, 'en', 'Commentary', default: true),
            self::audio(2, 'en', 'English', default: false),
        ])));
        self::assertFalse($default->changed);
        self::assertSame([], $this->set);
        self::assertSame(NameMark::fromStars("A *Default* track's title names a commentary"), $default->report?->summary);
        self::assertStringContainsString(NameMark::fromStars('because it is the *Default* audio track'), implode("\n", self::lines($default)));
        self::assertSame(NameMark::fromStars('*Edit Tracks* marks a track as a commentary.'), array_last(self::lines($default)));

        $only = self::outcome($this->mark(self::record([self::audio(1, 'en', 'Commentary')])));
        self::assertSame("The only audio track's title names a commentary", $only->report?->summary);
        self::assertStringContainsString('because it is the only audio track', implode("\n", self::lines($only)));

        $both = self::outcome($this->mark(self::record([
            self::audio(1, 'en', 'Commentary', default: true),
            self::audio(2, 'en', 'No Commentary', default: false),
        ])));
        self::assertSame('Left 2 tracks whose titles name a commentary, for 2 different reasons', $both->report?->summary);

        $negated = self::outcome($this->mark(self::record([
            self::audio(1, 'en', 'English', default: true),
            self::audio(2, 'en', 'English - No Commentary', default: false),
        ])));
        self::assertSame([], $this->set);
        self::assertStringContainsString('because its title says it has no commentary', implode("\n", self::lines($negated)));
    }

    public function testATrackAlreadyFlaggedIsNotWrittenAgain(): void
    {
        $outcome = self::outcome($this->mark(self::record([
            self::audio(1, 'en', 'English', default: true),
            self::audio(2, 'en', 'Commentary', default: false, serviceKind: 'C'),
        ])));

        self::assertSame([], $this->set);
        self::assertSame('Every commentary track is already marked', $outcome->report?->summary);
    }

    public function testSubtitleTracksAreMarkedOnlyWhenAsked(): void
    {
        $record = self::record(
            [self::audio(1, 'en', 'English', default: true), self::audio(2, 'en', 'Commentary', default: false)],
            [new MediaInfoText(streamOrder: 3, streamKindOrder: 0, uniqueId: '103', format: 'UTF-8', title: 'Commentary', language: 'en', default: false, forced: false)],
        );
        self::outcome($this->mark($record));
        self::assertSame(['102 commentary=1'], $this->set);

        $outcome = self::outcome($this->mark($record, ['include_subtitles' => true]));
        self::assertSame(['102 commentary=1', '103 commentary=1'], $this->set);
        self::assertSame('Marked 2 tracks as commentary', $outcome->report?->summary);
    }

    public function testADryRunSaysWhatItWouldMarkAndWritesNothing(): void
    {
        $outcome = self::outcome($this->mark(self::record([
            self::audio(1, 'en', 'English', default: true),
            self::audio(2, 'en', 'Commentary', default: false),
        ]), dry: true));

        self::assertTrue($outcome->wouldChange);
        self::assertFalse($outcome->changed);
        self::assertSame('Would mark 1 audio track as commentary', $outcome->report?->summary);
    }

    public function testAnMp4IsMarkedThroughFfmpegsCommentaryDisposition(): void
    {
        $outcome = self::outcome($this->mark(self::record([
            self::audio(1, 'en', 'English', default: true),
            self::audio(2, 'en', 'Commentary', default: false),
        ]), name: 'Movie.mp4'));

        self::assertTrue($outcome->changed);
        self::assertContains('+comment', $this->ffmpegEdits);
    }

    public function testAnAviIsSkipped(): void
    {
        $outcome = self::outcome($this->mark(self::record([
            self::audio(1, 'en', 'English', default: true),
            self::audio(2, 'en', 'Commentary', default: false),
        ]), name: 'Movie.avi'));

        self::assertTrue($outcome->isSkipped());
        self::assertSame([], $this->set);
    }

    public function testTheOnlyTrackTakesTheOriginalLanguageTheMediaManagerConfirms(): void
    {
        $outcome = self::outcome($this->setLanguages(self::record([self::audio(1, 'und', format: 'AAC')]), 'Japanese', ['Japanese']));

        self::assertTrue($outcome->changed);
        self::assertSame(['101 language=ja'], $this->set);
        self::assertSame('Set the language of 1 audio track to Japanese', $outcome->report?->summary);
    }

    public function testATrackNothingConfirmsIsListedWithItsLanguageAndSetOnlyWhenAsked(): void
    {
        $left = self::outcome($this->setLanguages(self::record([self::audio(1, '', format: 'AAC')]), 'Japanese', []));
        self::assertFalse($left->changed);
        self::assertSame([], $this->set);
        self::assertSame("Nothing confirms that the undetermined audio is in the title's original language", $left->report?->summary);
        self::assertStringContainsString('It may be in Japanese, the title\'s original language, but no media manager lists', implode("\n", self::lines($left)));
        self::assertStringContainsString(NameMark::of('Allow Unconfirmed Languages') . ' sets the original language on such a track.', implode("\n", self::lines($left)));

        $set = self::outcome($this->setLanguages(self::record([self::audio(1, '', format: 'AAC')]), 'Japanese', [], ['set_unconfirmed' => true]));
        self::assertSame(['101 language=ja'], $this->set);
        self::assertStringContainsString('which nothing confirms', implode("\n", self::lines($set)));
    }

    /** Tracks left for different causes keep the general reason, which counts the tracks and the causes. */
    public function testTwoTracksLeftForDifferentCausesAreCounted(): void
    {
        $outcome = self::outcome($this->setLanguages(self::record([self::audio(1, 'und', format: 'AAC'), self::audio(2, 'und', 'Commentary', format: 'AAC')]), 'Japanese', ['German']));

        self::assertSame([], $this->set);
        self::assertSame('Left 2 undetermined audio tracks, for 2 different reasons', $outcome->report?->summary);
    }

    public function testADubTheMediaManagerNamesIsNeverSetEvenWhenAsked(): void
    {
        $outcome = self::outcome($this->setLanguages(self::record([self::audio(1, 'und')]), 'English', ['German'], ['set_unconfirmed' => true]));

        self::assertSame([], $this->set);
        self::assertStringContainsString('The title\'s original language is English, but the media manager lists the file in German.', implode("\n", self::lines($outcome)));
    }

    public function testAFileWithoutUndeterminedTracksIsLeft(): void
    {
        $outcome = self::outcome($this->setLanguages(self::record([self::audio(1, 'en')]), 'English', ['English']));

        self::assertSame('No audio track is undetermined', $outcome->report?->summary);
    }

    /** The model hears a language other than the title's original one, which confirms it, as a dub's would be. */
    public function testALanguageTheModelHearsIsSetWhenItIsNotTheOriginalOne(): void
    {
        $outcome = self::outcome($this->setLanguages(self::record([self::audio(1, 'und', format: 'AAC')]), 'Japanese', [], heard: HeardLanguage::heard('ko', ['ko', 'ko', 'ko'])));

        self::assertSame(['101 language=ko'], $this->set);
        self::assertSame('Set the language of 1 audio track to Korean', $outcome->report?->summary);
        self::assertStringContainsString('Tabularr heard this language in the track', (string) $outcome->report->toJson());
    }

    /** The model confirms the original language where no media manager lists the file. */
    public function testTheModelConfirmsTheOriginalLanguageWhereNothingElseDoes(): void
    {
        self::outcome($this->setLanguages(self::record([self::audio(1, '', format: 'AAC')]), 'Japanese', [], heard: HeardLanguage::heard('ja', ['ja', 'ja'])));

        self::assertSame(['101 language=ja'], $this->set);
    }

    /** A track where the model and the media manager name different languages is left, and its line names both. */
    public function testATrackWhereTheModelAndTheMediaManagerDisagreeIsLeftWithBoth(): void
    {
        $outcome = self::outcome($this->setLanguages(self::record([self::audio(1, 'und', format: 'AAC')]), 'Japanese', ['Japanese'], ['set_unconfirmed' => true], heard: HeardLanguage::heard('de', ['de', 'de', 'de'])));

        self::assertSame([], $this->set);
        self::assertStringContainsString('Left Audio 1', implode("\n", self::lines($outcome)));
        self::assertStringContainsString('undetermined. Tabularr heard German in it, but the media manager lists the file in Japanese.', implode("\n", self::lines($outcome)));
    }

    /** A track the model hears nothing clear in keeps the library's answer, and its line says why. */
    public function testATrackTheModelCannotHearKeepsTheLibrarysAnswer(): void
    {
        $left = self::outcome($this->setLanguages(self::record([self::audio(1, '', format: 'AAC')]), 'Japanese', [], heard: HeardLanguage::nothing('none of 7 stretches of the track held enough speech')));
        self::assertSame([], $this->set);
        self::assertStringContainsString('Tabularr could not hear its language, because none of 7 stretches of the track held enough speech.', implode("\n", self::lines($left)));

        self::outcome($this->setLanguages(self::record([self::audio(1, 'und', format: 'AAC')]), 'Japanese', ['Japanese'], heard: HeardLanguage::nothing('its stretches sounded like different languages')));
        self::assertSame(['101 language=ja'], $this->set, 'the media manager still confirms the original language');
    }

    public function testADryRunWouldSetTheConfirmedLanguage(): void
    {
        $outcome = self::outcome($this->setLanguages(self::record([self::audio(1, 'und')]), 'French', ['French'], dry: true));

        self::assertTrue($outcome->wouldChange);
        self::assertSame('Would set the language of 1 audio track to French', $outcome->report?->summary);
    }

    /**
     * A run without the speech language model says once, before its first file, that installing it
     * confirms more tracks, however many batches the run makes of its files.
     */
    public function testARunWithoutTheModelSaysSoOnceForEveryBatch(): void
    {
        $logger = new SpyLogger();
        $task = $this->setLanguagesTask(self::record([self::audio(1, 'und')]), 'English', [], [], false, null, $logger);
        $beforeBatch = new \ReflectionMethod($task, 'beforeBatch');

        $beforeBatch->invoke($task, new BatchContext([]));
        $beforeBatch->invoke($task, new BatchContext([]));
        $beforeBatch->invoke($task, new BatchContext([]));

        $notes = array_filter($logger->entries, static fn(array $entry): bool => $entry['message'] === SetUndeterminedAudioLanguages::NO_MODEL_NOTE);
        self::assertCount(1, $notes);
    }
}
