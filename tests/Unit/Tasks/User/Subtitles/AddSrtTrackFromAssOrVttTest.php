<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Conversion\AddedSrtTrackName;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConversionOutcome;
use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackSelection\SubtitleTrackSelectionFactory;
use App\Tasks\TrackSelection\TrackSelector;
use App\Tasks\User\Subtitles\AddSrtTrackFromAssOrVtt;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Add SRT Tracks from ASS or VTT Subtitles hands the workflow both formats and the run's choices, adds
 * rather than replaces, and leaves a source whose SRT track an earlier run added.
 */
final class AddSrtTrackFromAssOrVttTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private Config&Stub $config;
    private SubtitlesWorkflow&Stub $workflow;
    private SubtitleTrackProvider&Stub $trackProvider;
    private TaskRunOptions $taskRunOptions;

    protected function setUp(): void
    {
        $this->config = self::createStub(Config::class);
        $this->config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => true]));
        $this->workflow = self::createStub(SubtitlesWorkflow::class);
        $this->trackProvider = self::createStub(SubtitleTrackProvider::class);
        $this->trackProvider->method('hasTracks')->willReturn(true);
        $this->taskRunOptions = new TaskRunOptions();
        $this->taskRunOptions->initialize([]);
    }

    /** Both formats go to the workflow, and by default the new track does not take the Default flag. */
    public function testTheWorkflowAddsBothFormatsAndKeepsTheDefaultWhereItWas(): void
    {
        $ass = self::track(2, 'ass', 'English');
        $vtt = self::track(3, 'vtt', '');
        $this->primeTracks([$ass, $vtt]);
        $handed = null;
        $this->workflow->method('extractConvertAddBeside')->willReturnCallback(
            function (TaskRunFile $file, SubtitleTrackCollection $tracks, array $from, array $languages, bool $styled, bool $clean, ?SubtitleCleaningOptions $options, bool $takesDefault) use (&$handed, $ass, $vtt): Result {
                $handed = [$from, $languages, $styled, $clean, $takesDefault, $tracks->count()];

                return Result::successWithObject(SubtitleConversionOutcome::dryRun([SubtitleTrackSummary::of($ass), SubtitleTrackSummary::of($vtt)], []));
            },
        );

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertSame([['ass', 'ssa', 'vtt'], ['en', 'enm'], false, false, false, 2], $handed);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->wouldChange);
        self::assertSame('Would add 2 SRT tracks', $outcome->report?->summary);
    }

    public function testUseAsDefaultTrackHandsTheDefaultToTheNewTrack(): void
    {
        $this->taskRunOptions->initialize(['make_default' => true]);
        $this->primeTracks([self::track(2, 'ass', 'English')]);
        $takes = null;
        $this->workflow->method('extractConvertAddBeside')->willReturnCallback(
            function (TaskRunFile $file, SubtitleTrackCollection $tracks, array $from, array $languages, bool $styled, bool $clean, ?SubtitleCleaningOptions $options, bool $takesDefault) use (&$takes): Result {
                $takes = $takesDefault;

                return Result::successWithObject(SubtitleConversionOutcome::unchanged([]));
            },
        );

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($takes);
    }

    /**
     * A source whose SRT track an earlier run added, the same language and the title this run
     * would give, is left with the reason, and nothing is extracted for it.
     */
    public function testASourceThatAlreadyHasItsSrtTrackIsLeftWithTheReason(): void
    {
        $ass = self::track(2, 'ass', 'English');
        $added = self::track(3, 'srt', 'English (Converted from ASS)');
        $this->primeTracks([$ass, $added]);
        $handed = null;
        $this->workflow->method('extractConvertAddBeside')->willReturnCallback(
            function (TaskRunFile $file, SubtitleTrackCollection $tracks) use (&$handed): Result {
                $handed = array_map(static fn(SubtitleTrack $track): string => $track->getExtension(), iterator_to_array($tracks));

                return Result::successWithObject(SubtitleConversionOutcome::unchanged([]));
            },
        );

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertSame(['srt'], array_values($handed ?? []), 'The ASS track that has its SRT track is not handed on.');
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame('1 subtitle already has its SRT track', $outcome->report?->summary);
    }

    /** Another title or another language is another track, which a person made, so the source still gets its own. */
    public function testAnSrtTrackOfAnotherTitleOrLanguageIsNotTheSourcesOwn(): void
    {
        $ass = self::track(2, 'ass', 'English');
        $plain = self::track(3, 'srt', 'English');
        $french = self::track(4, 'srt', 'English (Converted from ASS)', 'fre');

        self::assertFalse(AddedSrtTrackName::alreadyIn($ass, 'ASS', new SubtitleTrackCollection([$ass, $plain, $french])));
        self::assertTrue(AddedSrtTrackName::alreadyIn(self::track(5, 'vtt', ''), 'WebVTT', new SubtitleTrackCollection([self::track(6, 'srt', 'Converted from WebVTT')])));
    }

    private static function track(int $id, string $extension, string $title, string $language = 'eng'): SubtitleTrack
    {
        $track = new SubtitleTrack();
        $track->setId($id);
        $track->setStreamOrder($id);
        $track->setExtension($extension);
        $track->setLanguage($language);
        $track->setTitle($title);

        return $track;
    }

    /** @param list<SubtitleTrack> $tracks */
    private function primeTracks(array $tracks): void
    {
        $mkvMerge = self::createStub(MkvMergeProvider::class);
        $mkvMerge->method('getMetadataResult')->willReturn(Result::successWithArray(['tracks' => []]));
        $this->mkvMerge = $mkvMerge;
        $this->trackProvider->method('getTrackCollection')->willReturn(Result::successWithObject(new SubtitleTrackCollection($tracks)));
    }

    private ?MkvMergeProvider $mkvMerge = null;

    private function task(): AddSrtTrackFromAssOrVtt
    {
        $languages = new LanguageUtils();

        return new AddSrtTrackFromAssOrVtt(
            $this->config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->workflow,
            $this->trackProvider,
            $this->mkvMerge ?? self::createStub(MkvMergeProvider::class),
            self::createStub(SubtitleHelper::class),
            self::createStub(ContainerSubtitleTracks::class),
            LiveFileQueryFactory::create(),
            $this->taskRunOptions,
            new LanguageMatcher($languages),
            $languages,
            new SubtitleTrackSelectionFactory($this->taskRunOptions, new TrackSelector(new TrackRoleDetector(), new LanguageMatcher($languages), $languages)),
        );
    }
}
