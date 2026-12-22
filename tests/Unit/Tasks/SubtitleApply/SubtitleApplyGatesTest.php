<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleApply;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\SubtitleLanguageFromName;
use App\Library\Cleanup\TrashFileMover;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextManifest;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use App\MediaProcessing\Subtitles\Inventory\MatchEvidence;
use App\MediaProcessing\Subtitles\Inventory\MatchEvidenceKind;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Plans\VideoSubtitlePlan;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyGates;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\MoveToTrash;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\ConvertAssToSrt;
use App\Tasks\User\Subtitles\ConvertSubtitles;
use App\Tasks\User\Subtitles\ConvertVttToSrt;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use App\Tasks\User\Subtitles\FixEmbeddedSubtitles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use App\Tasks\User\Subtitles\RenameSubtitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Subtitles\StyledAssCheckFactory;
use Tests\Support\Subtitles\SubtitleCleanerFactory;
use Tests\Support\Subtitles\SubtitleSourceBuilder;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Unit\MediaProcessing\Subtitles\Analysis\StyledAssCheckTest;

/**
 * The gates step 2 lists under "Can't be processed", asked of the real cleaner and the real
 * task definitions.
 */
final class SubtitleApplyGatesTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private SubtitleApplyGates $gates;
    private TaskRegistry $registry;
    private string $cacheDirectory;

    protected function setUp(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 4));
        [, $cleaner] = SubtitleCleanerFactory::pipeline($config, self::createStub(DisplayUtils::class));
        $this->cacheDirectory = $this->createTemporaryDirectory('gates-cache');
        $this->gates = new SubtitleApplyGates($cleaner, new SubtitleLanguageFromName(new LanguageUtils(), new LanguageMatcher(new LanguageUtils())), new TaskRunFileFactory(), self::createStub(TrashFileMover::class), StyledAssCheckFactory::over($this->cacheDirectory));
        $this->registry = new TaskRegistry();
    }

    public function testAnEnglishOrUntaggedSubtitleIsCleaned(): void
    {
        self::assertNull($this->clean(self::external('/tv/Show/Show - S01E04.en.srt')));
        self::assertNull($this->clean(self::external('/tv/Show/Show - S01E04.srt')));
        self::assertNull($this->clean(self::external('/tv/Show/Show - S01E04.en.ass')));
    }

    public function testAForeignSubtitleIsRefusedUnlessItsLanguageIsSelected(): void
    {
        $french = self::external('/tv/Show/Show - S01E04.fr.srt');

        self::assertSame('This subtitle is French and its language is outside Subtitle Languages to Clean.', $this->clean($french));
        self::assertNull($this->clean($french, ['cleaning_languages' => []]));
        self::assertNull($this->clean($french, ['cleaning_languages' => '']));
        self::assertNull($this->clean($french, ['cleaning_languages' => 'fra']));
        self::assertNotNull($this->clean($french, ['cleaning_languages' => ['es']]));
        self::assertNotNull($this->clean(self::external('/tv/Show/Show - S01E04.srt'), ['cleaning_languages' => ['en']]));
        self::assertNull($this->clean(self::external('/tv/Show/Show - S01E04.srt'), ['cleaning_languages' => ['und']]));
    }

    public function testAMiddleEnglishSubtitleIsCleanedByDefaultAndNamedWhenAListLeavesItOut(): void
    {
        $middleEnglish = self::external('/tv/Show/Show - S01E04.enm.srt');

        self::assertNull($this->clean($middleEnglish));
        self::assertSame(
            'This subtitle is Middle English and its language is outside Subtitle Languages to Clean.',
            $this->clean($middleEnglish, ['cleaning_languages' => ['en', 'und']]),
        );
    }

    public function testAFileTheTasksExtensionsExcludeIsRefusedWithTheList(): void
    {
        self::assertSame('Clean Subtitle Files works on SRT, ASS, and SSA files.', $this->clean(self::external('/tv/Show/Show - S01E04.en.vtt', SubtitleFormat::WebVtt)));
        self::assertSame('Fix Subtitle Files works on SRT and WebVTT files.', $this->fix(self::external('/tv/Show/Show - S01E04.en.ass', SubtitleFormat::Ass)));
        self::assertNull($this->fix(self::external('/tv/Show/Show - S01E04.en.srt')));
        self::assertSame(
            'Clean Subtitle Files works on ASS files.',
            $this->clean(self::external('/tv/Show/Show - S01E04.en.srt'), ['include_extensions' => ['.ASS']]),
        );
        self::assertNull($this->clean(self::external('/tv/Show/Show - S01E04.en.srt'), ['include_extensions' => 'ass, srt']));
    }

    public function testFixKeepsAForeignSubtitleBecauseOnlyItsCleaningIsLanguageBound(): void
    {
        self::assertNull($this->fix(self::external('/tv/Show/Show - S01E04.fr.srt')));
    }

    public function testAnImageBasedSubtitleHasNoTextForAnyAction(): void
    {
        $pgs = self::embedded(SubtitleFormat::Pgs, 'en');

        self::assertSame(SubtitleApplyGates::IMAGE_BASED, $this->clean($pgs));
        self::assertSame(SubtitleApplyGates::IMAGE_BASED, $this->fix($pgs));
        self::assertSame(SubtitleApplyGates::IMAGE_BASED, $this->clean(self::external('/tv/Show/Show.en.sup', SubtitleFormat::Pgs)));
    }

    public function testNameTakesAnImageBasedSubtitleAndATrackInAContainerEditTracksWrites(): void
    {
        $editTracks = $this->registry->get(TaskKeys::of(EditTracks::class));
        $renameSubtitles = $this->registry->get(TaskKeys::of(RenameSubtitles::class));
        $avi = self::source(SubtitleOrigin::Embedded, '/tv/Show/Show - S01E04.avi', SubtitleFormat::Srt, 'en');

        self::assertNull($this->gates->refusal(SubtitleApplyAction::Name, self::embedded(SubtitleFormat::Pgs, 'en'), $editTracks, []));
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Name, self::external('/tv/Show/Show.en.sup', SubtitleFormat::Pgs), $renameSubtitles, []));
        self::assertSame(SubtitleApplyGates::TRACK_EDIT_CONTAINER, $this->gates->refusal(SubtitleApplyAction::Name, $avi, $editTracks, []));
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Name, $avi, $editTracks, ['convert_to_mkv' => true]), 'The person agreed to convert the AVI.');
        self::assertSame('This task is not available.', $this->gates->refusal(SubtitleApplyAction::Name, $avi, null, []));
    }

    public function testAnEmbeddedTrackWaitsForAVideoTaskThatTakesAPlan(): void
    {
        $english = self::embedded(SubtitleFormat::Srt, 'en');

        self::assertSame('Embedded tracks can\'t be fixed here yet.', $this->gates->refusal(SubtitleApplyAction::Fix, $english, null, []));
        self::assertSame(
            'Embedded tracks can\'t be cleaned here yet.',
            $this->gates->refusal(SubtitleApplyAction::Clean, $english, $this->withoutPlan(), []),
        );
    }

    public function testAnEmbeddedTrackIsJudgedByItsTagOnceTheVideoTaskTakesAPlan(): void
    {
        $definition = $this->videoTaskTakingAPlan();

        self::assertNull($this->gates->refusal(SubtitleApplyAction::Clean, self::embedded(SubtitleFormat::Srt, 'eng'), $definition, []));
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Clean, self::embedded(SubtitleFormat::Ass, 'und'), $definition, []));
        self::assertSame(
            'This subtitle is Spanish and its language is outside Subtitle Languages to Clean.',
            $this->gates->refusal(SubtitleApplyAction::Clean, self::embedded(SubtitleFormat::Srt, 'spa'), $definition, []),
        );
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Clean, self::embedded(SubtitleFormat::Srt, 'spa'), $definition, ['cleaning_languages' => []]));
    }

    /** Edit opens each text format, in a file and in a track, and reads no other. */
    public function testEditTakesEveryTextFormat(): void
    {
        $files = $this->registry->get(TaskKeys::of(\App\Tasks\User\Subtitles\EditSubtitleFiles::class));
        $tracks = $this->registry->get(TaskKeys::of(\App\Tasks\User\Subtitles\EditEmbeddedSubtitles::class));

        foreach ([SubtitleFormat::Srt, SubtitleFormat::Ass, SubtitleFormat::Ssa, SubtitleFormat::WebVtt] as $format) {
            self::assertNull($this->gates->refusal(SubtitleApplyAction::Edit, self::external('/tv/Show/Show.en.' . $format->sidecarExtension(), $format), $files, []), $format->value);
            self::assertNull($this->gates->refusal(SubtitleApplyAction::Edit, self::embedded($format, 'en'), $tracks, []), $format->value);
        }
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Edit, self::embedded(SubtitleFormat::TimedText, 'en'), $tracks, []));
        self::assertSame(SubtitleApplyGates::IMAGE_BASED, $this->gates->refusal(SubtitleApplyAction::Edit, self::embedded(SubtitleFormat::Pgs, 'en'), $tracks, []));
    }

    /** The Clean preview names a track as its video task names the extracted file, per 2F. */
    public function testAnExtractedTrackIsNamedByItsVideoItsStreamAndItsLanguage(): void
    {
        self::assertSame('Show - S01E04_track2_[spa].ass', SubtitleApplyGates::extractedTrackName(self::embedded(SubtitleFormat::Ass, 'spa'), 'ass'));
    }

    /**
     * A video task extracts only the track formats it processes, so a track in another one
     * is listed as not processable rather than launched and left alone.
     */
    public function testAnEmbeddedTrackInAFormatTheVideoTaskSkipsIsRefused(): void
    {
        $clean = $this->registry->get(TaskKeys::of(CleanEmbeddedSubtitles::class));
        $fix = $this->registry->get(TaskKeys::of(FixEmbeddedSubtitles::class));

        self::assertSame(
            'Clean Embedded Subtitles works on SRT and ASS tracks.',
            $this->gates->refusal(SubtitleApplyAction::Clean, self::embedded(SubtitleFormat::WebVtt, 'en'), $clean, []),
        );
        self::assertSame(
            'Clean Embedded Subtitles works on ASS tracks.',
            $this->gates->refusal(SubtitleApplyAction::Clean, self::embedded(SubtitleFormat::Srt, 'en'), $clean, ['subtitle_formats' => ['ass']]),
        );
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Clean, self::embedded(SubtitleFormat::Srt, 'en'), $clean, ['subtitle_formats' => []]));
        self::assertSame(
            'Fix Embedded Subtitles works on SRT tracks.',
            $this->gates->refusal(SubtitleApplyAction::Fix, self::embedded(SubtitleFormat::Ass, 'en'), $fix, []),
        );
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Fix, self::embedded(SubtitleFormat::TimedText, 'fr'), $fix, []));
    }

    public function testConvertUsesTheTargetAndTheActualVideoTaskFormat(): void
    {
        $external = $this->registry->get(TaskKeys::of(ConvertSubtitles::class));
        $assVideo = $this->registry->get(TaskKeys::of(ConvertAssToSrt::class));
        $vttVideo = $this->registry->get(TaskKeys::of(ConvertVttToSrt::class));

        self::assertNull($this->gates->refusal(SubtitleApplyAction::Convert, self::external('/tv/Show.en.srt'), $external, ['target_format' => 'ass']));
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Convert, self::external('/tv/Show.en.ass', SubtitleFormat::Ass), $external, ['target_format' => 'srt']));
        self::assertSame(
            'The file is already ASS.',
            $this->gates->refusal(SubtitleApplyAction::Convert, self::external('/tv/Show.en.ass', SubtitleFormat::Ass), $external, ['target_format' => 'ass']),
        );
        self::assertSame(
            'Only an SRT file converts to ASS.',
            $this->gates->refusal(SubtitleApplyAction::Convert, self::external('/tv/Show.en.vtt', SubtitleFormat::WebVtt), $external, ['target_format' => 'ass']),
        );
        self::assertNull(
            $this->gates->refusal(SubtitleApplyAction::Convert, self::external('/tv/Show.en.ssa', SubtitleFormat::Ssa), $external, ['target_format' => 'srt']),
            'An SSA converts to SRT, as an upload converts it.',
        );
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Convert, self::embedded(SubtitleFormat::Ass, 'en'), $assVideo, ['target_format' => 'srt']));
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Convert, self::embedded(SubtitleFormat::WebVtt, 'en'), $vttVideo, ['target_format' => 'srt']));
        self::assertSame(
            'Embedded tracks cannot be converted to ASS.',
            $this->gates->refusal(SubtitleApplyAction::Convert, self::embedded(SubtitleFormat::Ass, 'en'), $assVideo, ['target_format' => 'ass']),
        );
        self::assertSame(
            'Convert ASS Subtitles to SRT Tracks works on ASS tracks.',
            $this->gates->refusal(SubtitleApplyAction::Convert, self::embedded(SubtitleFormat::WebVtt, 'en'), $assVideo, ['target_format' => 'srt']),
        );
    }

    public function testConvertRefusesAnExistingTargetWithTheTasksConflictReason(): void
    {
        $folder = $this->createTemporaryDirectory('convert-gate-conflict');
        $source = $folder . '/Episode.en.srt';
        file_put_contents($source, "1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        file_put_contents($folder . '/Episode.en.ass', 'existing');

        self::assertSame(
            'The target subtitle already exists.',
            $this->gates->refusal(
                SubtitleApplyAction::Convert,
                self::external($source),
                $this->registry->get(TaskKeys::of(ConvertSubtitles::class)),
                ['target_format' => 'ass'],
            ),
        );
    }

    public function testUppercaseFormatsAndContainersUseTheSameGates(): void
    {
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Convert, self::external('/tv/Show.en.SRT'), $this->registry->get(TaskKeys::of(ConvertSubtitles::class)), ['target_format' => 'ASS']));
        self::assertNull($this->fix(self::external('/tv/Show.en.SRT')));
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Name, self::source(SubtitleOrigin::Embedded, '/tv/Show.MKV', SubtitleFormat::Srt, 'en'), $this->registry->get(TaskKeys::of(EditTracks::class)), []));
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Extract, self::source(SubtitleOrigin::Embedded, '/tv/Show.MKV', SubtitleFormat::Srt, 'en'), $this->registry->get(TaskKeys::of(ExtractSubtitles::class)), []));
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Embed, self::external('/tv/Show.en.SRT'), $this->registry->get(TaskKeys::of(EmbedSubtitles::class)), [], '/tv/Show.MKV'));
    }

    public function testEmptyExtensionTokensDoNotChangeTheAllowedListOrItsDescription(): void
    {
        self::assertSame('Clean Subtitle Files works on ASS files.', $this->clean(self::external('/tv/Show.en.srt'), ['include_extensions' => ['', ' .ASS ', '']]));
        self::assertNull($this->clean(self::external('/tv/Show.en.srt'), ['include_extensions' => ['', ' .SRT ', '']]));
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Name, self::external('/tv/Show.en.srt'), $this->registry->get(TaskKeys::of(RenameSubtitles::class)), ['include_extensions' => ['mkv']]));
    }

    public function testAnUnsupportedEmbedContainerNeedsConversionEvenWithNoExtensionFilter(): void
    {
        $source = self::external('/tv/Show.en.srt');
        $definition = $this->registry->get(TaskKeys::of(EmbedSubtitles::class));

        self::assertSame(SubtitleApplyGates::EMBED_CONTAINER, $this->gates->refusal(SubtitleApplyAction::Embed, $source, $definition, ['include_extensions' => []], '/tv/Show.avi'));
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Embed, $source, $definition, ['include_extensions' => [], 'convert_to_mkv' => true], '/tv/Show.avi'));
        $defaults = new TaskDefinition(TaskKeys::of(EmbedSubtitles::class), '', 'Embed Subtitles', '', true, false, 1, 'files', [], ['include_extensions' => [], 'convert_to_mkv' => true]);
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Embed, $source, $defaults, [], '/tv/Show.avi'));
        self::assertSame(SubtitleApplyGates::EMBED_CONTAINER, $this->gates->refusal(SubtitleApplyAction::Embed, $source, $defaults, ['convert_to_mkv' => false], '/tv/Show.avi'));
    }

    public function testCustomTaskDefaultsApplyUntilTheRunOverridesThem(): void
    {
        $definition = new TaskDefinition(TaskKeys::of(CleanEmbeddedSubtitles::class), CleanEmbeddedSubtitles::class, 'Clean Embedded Subtitles', '', true, false, 1, 'files', [], ['cleaning_languages' => ['fr'], 'subtitle_formats' => ['ass']], planClass: VideoSubtitlePlan::class);
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Clean, self::embedded(SubtitleFormat::Ass, 'fr'), $definition, []));
        self::assertSame('Clean Embedded Subtitles works on ASS tracks.', $this->gates->refusal(SubtitleApplyAction::Clean, self::embedded(SubtitleFormat::Srt, 'fr'), $definition, []));
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Clean, self::embedded(SubtitleFormat::Srt, 'en'), $definition, ['subtitle_formats' => ['srt'], 'cleaning_languages' => ['en']]));
    }

    public function testAnUnknownStreamOrderUsesZeroInTheExtractedName(): void
    {
        self::assertSame('Show_track0_[].srt', SubtitleApplyGates::extractedTrackName(self::external('/tv/Show.srt'), 'srt'));
    }

    public function testConvertRefusesAStyledTrackOnceItsTextIsExtractedUnlessConvertStyledIsOn(): void
    {
        $video = $this->createTemporaryFile('gates-video', 'Show - S01E04.mkv');
        file_put_contents($video, 'video bytes');
        $source = SubtitleSourceBuilder::embedded(4, $video, SubtitleFormat::Ass);
        $task = $this->registry->get(TaskKeys::of(ConvertAssToSrt::class));

        self::assertNull($this->gates->refusal(SubtitleApplyAction::Convert, $source, $task, []), 'Not yet extracted, the task decides as it runs.');

        $store = new EmbeddedTextStore($this->cacheDirectory);
        $key = EmbeddedTextKey::forFile(4, $video);
        self::assertNotNull($key);
        $track = new EmbeddedTextTrack(2, '111', 'S_TEXT/ASS', EmbeddedTextTrackKind::Text, 't2.ass', 'ass');
        $store->ensureEntryDirectory($key);
        file_put_contents($store->trackPath($key, $track), StyledAssCheckTest::STYLED_ASS);
        self::assertSucceeded($store->writeManifest(EmbeddedTextManifest::fromExtraction($key, [$track], 1)));

        self::assertSame(
            NameMark::fromStars('The track uses ASS effects SRT has no form for. *Convert Styled ASS Tracks* is off.'),
            $this->gates->refusal(SubtitleApplyAction::Convert, $source, $task, []),
        );
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Convert, $source, $task, ['convert_styled' => true]));
        $defaults = new TaskDefinition(TaskKeys::of(ConvertAssToSrt::class), '', 'Convert ASS Subtitles to SRT Tracks', '', true, false, 1, 'files', [], ['convert_styled' => true], planClass: VideoSubtitlePlan::class);
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Convert, $source, $defaults, []));
        $withoutDefault = new TaskDefinition(TaskKeys::of(ConvertAssToSrt::class), '', 'Convert ASS Subtitles to SRT Tracks', '', true, false, 1, 'files', [], [], planClass: VideoSubtitlePlan::class);
        self::assertSame(NameMark::fromStars('The track uses ASS effects SRT has no form for. *Convert Styled ASS Tracks* is off.'), $this->gates->refusal(SubtitleApplyAction::Convert, $source, $withoutDefault, []));
        self::assertSame(NameMark::fromStars('The track uses ASS effects SRT has no form for. *Convert Styled ASS Tracks* is off.'), $this->gates->refusal(SubtitleApplyAction::Convert, $source, $defaults, ['convert_styled' => []]));
        self::assertNull(
            $this->gates->refusal(SubtitleApplyAction::Clean, $source, $this->videoTaskTakingAPlan(), ['subtitle_formats' => ['ass']]),
            'Only Convert skips a styled track.',
        );
    }

    public function testExtractTakesAnEmbeddedTrackOfAnMkvInAFormatItHasANameFor(): void
    {
        $extract = $this->registry->get(TaskKeys::of(ExtractSubtitles::class));

        self::assertNull($this->gates->refusal(SubtitleApplyAction::Extract, self::embedded(SubtitleFormat::Srt, 'en'), $extract, []));
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Extract, self::embedded(SubtitleFormat::Pgs, 'en'), $extract, []), 'A PGS track becomes a .sup file.');
        self::assertSame(SubtitleApplyGates::EXTRACT_EXTERNAL, $this->gates->refusal(SubtitleApplyAction::Extract, self::external('/tv/Show/Show - S01E04.en.srt'), $extract, []));
        self::assertSame(SubtitleApplyGates::EXTRACT_FORMAT, $this->gates->refusal(SubtitleApplyAction::Extract, self::embedded(SubtitleFormat::Dvb, 'en'), $extract, []));
        self::assertSame(
            SubtitleApplyGates::EXTRACT_CONTAINER,
            $this->gates->refusal(SubtitleApplyAction::Extract, self::source(SubtitleOrigin::Embedded, '/tv/Show/Show - S01E04.mp4', SubtitleFormat::TimedText, 'en'), $extract, []),
            'mkvextract opens Matroska only.',
        );
    }

    public function testEmbedTakesAnExternalFileIntoAVideoItsTaskWrites(): void
    {
        $embed = $this->registry->get(TaskKeys::of(EmbedSubtitles::class));
        $mkv = '/tv/Show/Show - S01E04.mkv';
        $mp4 = '/tv/Show/Show - S01E04.mp4';
        $sup = self::external('/tv/Show/Show - S01E04.en.sup', SubtitleFormat::Pgs);

        self::assertNull($this->gates->refusal(SubtitleApplyAction::Embed, self::external('/tv/Show/Show - S01E04.en.srt'), $embed, [], $mkv));
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Embed, $sup, $embed, [], $mkv));
        self::assertSame(SubtitleApplyGates::EMBED_EMBEDDED, $this->gates->refusal(SubtitleApplyAction::Embed, self::embedded(SubtitleFormat::Srt, 'en'), $embed, [], $mkv));
        self::assertSame(SubtitleApplyGates::EMBED_MP4_IMAGE, $this->gates->refusal(SubtitleApplyAction::Embed, $sup, $embed, [], $mp4));
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Embed, $sup, $embed, ['convert_to_mkv' => true], $mp4), 'Convert to MKV takes an image file.');
        self::assertSame(
            NameMark::fromStars('Only MKV, MP4, and M4V keep their container. Turn on *Convert Video to MKV* to embed into this video.'),
            $this->gates->refusal(SubtitleApplyAction::Embed, self::external('/tv/Show/Show - S01E04.en.srt'), $embed, [], '/tv/Show/Show - S01E04.avi'),
        );
        self::assertNull(
            $this->gates->refusal(SubtitleApplyAction::Embed, self::external('/tv/Show/Show - S01E04.en.srt'), $embed, ['convert_to_mkv' => true], '/tv/Show/Show - S01E04.avi'),
            'Convert to MKV takes an AVI.',
        );
        self::assertSame(
            'Embed Subtitles works on SRT, ASS, SSA, WebVTT, SUP, IDX, and USF files.',
            $this->gates->refusal(SubtitleApplyAction::Embed, self::external('/tv/Show/Show - S01E04.en.smi', SubtitleFormat::Other), $embed, [], $mkv),
        );
    }

    public function testMoveToTrashAsksTheTrashForAFileAndEditTracksForATrack(): void
    {
        $mover = self::createStub(TrashFileMover::class);
        $mover->method('refusalFor')->willReturn('Trash is disabled.');
        $gates = new SubtitleApplyGates(
            self::createStub(SubtitleCleaner::class),
            new SubtitleLanguageFromName(new LanguageUtils(), new LanguageMatcher(new LanguageUtils())),
            new TaskRunFileFactory(),
            $mover,
            StyledAssCheckFactory::empty(),
        );
        $editTracks = $this->registry->get(TaskKeys::of(EditTracks::class));

        self::assertSame('Trash is disabled.', $gates->refusal(SubtitleApplyAction::Trash, self::external('/tv/Show/Show - S01E04.en.srt'), $this->registry->get(TaskKeys::of(MoveToTrash::class)), []));
        self::assertNull($this->gates->refusal(SubtitleApplyAction::Trash, self::external('/tv/Show/Show - S01E04.en.sup', SubtitleFormat::Pgs), $this->registry->get(TaskKeys::of(MoveToTrash::class)), []));
        self::assertNull($gates->refusal(SubtitleApplyAction::Trash, self::embedded(SubtitleFormat::Pgs, 'en'), $editTracks, []), 'An image track is removed like any other.');
        self::assertSame(
            SubtitleApplyGates::TRACK_EDIT_CONTAINER,
            $gates->refusal(SubtitleApplyAction::Trash, self::source(SubtitleOrigin::Embedded, '/tv/Show/Show - S01E04.avi', SubtitleFormat::Srt, 'en'), $editTracks, []),
        );
        self::assertSame('This task is not available.', $gates->refusal(SubtitleApplyAction::Trash, self::embedded(SubtitleFormat::Srt, 'en'), null, []));
    }

    /** @param array<string, mixed> $options */
    private function clean(SubtitleSource $source, array $options = []): ?string
    {
        return $this->gates->refusal(SubtitleApplyAction::Clean, $source, $this->registry->get(TaskKeys::of(CleanSubtitleFiles::class)), $options);
    }

    /** @param array<string, mixed> $options */
    private function fix(SubtitleSource $source, array $options = []): ?string
    {
        return $this->gates->refusal(SubtitleApplyAction::Fix, $source, $this->registry->get(TaskKeys::of(FixSubtitleFiles::class)), $options);
    }

    private function withoutPlan(): TaskDefinition
    {
        return new TaskDefinition(TaskKeys::of(CleanEmbeddedSubtitles::class), CleanEmbeddedSubtitles::class, 'Clean Embedded Subtitles', '', true, false, 1, 'files', [], ['cleaning_languages' => ['en', 'eng', 'und']]);
    }

    private function videoTaskTakingAPlan(): TaskDefinition
    {
        return new TaskDefinition(
            TaskKeys::of(CleanEmbeddedSubtitles::class),
            CleanEmbeddedSubtitles::class,
            'Clean Embedded Subtitles',
            '',
            true,
            false,
            1,
            'files',
            [],
            ['cleaning_languages' => ['en', 'eng', 'und']],
            planClass: VideoSubtitlePlan::class,
        );
    }

    private static function external(string $path, SubtitleFormat $format = SubtitleFormat::Srt): SubtitleSource
    {
        return self::source(SubtitleOrigin::External, $path, $format, '');
    }

    private static function embedded(SubtitleFormat $format, string $language): SubtitleSource
    {
        return self::source(SubtitleOrigin::Embedded, '/tv/Show/Show - S01E04.mkv', $format, $language);
    }

    private static function source(SubtitleOrigin $origin, string $path, SubtitleFormat $format, string $language): SubtitleSource
    {
        $external = $origin === SubtitleOrigin::External;

        return new SubtitleSource(
            origin: $origin,
            videoId: 4,
            path: $path,
            fileName: $external ? basename($path) : '',
            nameSuffix: '',
            uniqueId: $external ? null : '333',
            streamOrder: $external ? null : 2,
            title: '',
            language: $language,
            languageCode: '',
            forced: false,
            hearingImpaired: false,
            commentary: false,
            default: false,
            format: $format,
            formatName: '',
            cueCount: null,
            fingerprint: $external ? null : new SourceFingerprint(1000, 1_790_000_000),
            evidence: $external ? new MatchEvidence(MatchEvidenceKind::ExactStem) : null,
            subtitleFileId: null,
        );
    }
}
