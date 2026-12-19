<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConversionOutcome;
use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;
use App\MediaProcessing\Subtitles\Conversion\TrackLeftReason;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\ContainerTrackFailure;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\PlannedTracks;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\VideoSubtitlePlan;
use App\Tasks\SubtitleApply\VideoSubtitlePlanAdmission;
use App\Tasks\User\Subtitles\ConvertAssToSrt;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\VideoSubtitlePlanAdmissionFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Direct unit tests for ConvertAssToSrt::processItem().
 *
 * Asserts the exact conversion handed to the workflow ('ass' -> 'srt'), the per-file
 * filter's format ('ass'), and the Result subtype for every branch. Unlike its VTT
 * sibling, this task forwards raw provider/workflow Results rather than re-wrapping
 * them, so the propagated messages are asserted directly.
 */
final class ConvertAssToSrtTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private Config&Stub $config;
    private SubtitlesWorkflow&Stub $workflow;
    private SubtitleTrackProvider&Stub $trackProvider;
    private MkvMergeProvider&Stub $mkvMerge;
    private ContainerSubtitleTracks&Stub $containerTracks;
    private TaskRunOptions $taskRunOptions;

    protected function setUp(): void
    {
        $this->config = self::createStub(Config::class);
        $this->workflow = self::createStub(SubtitlesWorkflow::class);
        $this->trackProvider = self::createStub(SubtitleTrackProvider::class);
        $this->mkvMerge = self::createStub(MkvMergeProvider::class);
        $this->containerTracks = self::createStub(ContainerSubtitleTracks::class);
        $this->taskRunOptions = new TaskRunOptions();
    }

    /**
     * The language list the panel shows reaches the pipeline, and the cleaning gate rides
     * with it.
     *
     * The pipeline carries its own `eng|en` default for the tracks it touches, and the
     * task used to call it without passing anything. A run asked for another language
     * therefore found its tracks in SQL, extracted them and then converted none of them.
     */
    public function testTheLanguageListAndTheCleaningGateReachThePipeline(): void
    {
        $this->taskRunOptions->initialize(['languages' => ['es', 'spa'], 'cleaning_languages' => []]);
        $this->primeMkvTracks($this->collectionWithOneTrack());
        $this->trackProvider->method('hasTracks')->willReturn(true);

        $capturedLanguages = null;
        $capturedOptions = null;
        $this->workflow->method('extractConvertCleanEmbed')->willReturnCallback(
            function (
                $item,
                $tracks,
                $from,
                $to,
                $extToClean,
                $langToClean,
                ?SubtitleCleaningOptions $options = null,
            ) use (&$capturedLanguages, &$capturedOptions): Result {
                $capturedLanguages = $langToClean;
                $capturedOptions = $options;

                return $this->converted();
            },
        );

        self::assertTrue($this->task()->processItem(new TaskRunFile('/library/Movie.mkv'))->isSuccess());

        self::assertSame(['es', 'spa'], $capturedLanguages);
        self::assertInstanceOf(SubtitleCleaningOptions::class, $capturedOptions);
        self::assertSame([], $capturedOptions->languages);
    }

    /** A filesystem run, where no query selected the file, so the task's own PHP filter runs. */
    private function runOnTheFilesystem(): void
    {
        $this->config->method('runOptions')->willReturn(\Tests\Support\RunOptionsFactory::with(['file_source' => \App\Tasks\Batch\Models\FileSource::DISK]));
    }

    private function task(?VideoSubtitlePlanAdmission $admission = null): ConvertAssToSrt
    {
        return new ConvertAssToSrt(
            $this->config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->workflow,
            $this->trackProvider,
            $this->mkvMerge,
            self::createStub(SubtitleHelper::class),
            $this->containerTracks,
            LiveFileQueryFactory::create(),
            $this->taskRunOptions,
            $admission ?? VideoSubtitlePlanAdmissionFactory::withoutPlan(),
            new LanguageMatcher(new LanguageUtils()),
            new LanguageUtils(),
            new \App\Tasks\TrackSelection\SubtitleTrackSelectionFactory($this->taskRunOptions, new \App\Tasks\TrackSelection\TrackSelector(new \App\Tasks\TrackEdit\TrackRoleDetector(), new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils()), new \App\Core\Utils\LanguageUtils())),
        );
    }

    /** A plan names the tracks to convert, so its track is converted whatever the run's languages. */
    public function testAPlanHandsThePipelineItsTracksInPlaceOfTheLanguages(): void
    {
        $this->taskRunOptions->initialize(['track_roles' => ['forced'], 'excluded_track_roles' => ['default'], 'track_positions' => ['99']]);
        $video = $this->createTemporaryDirectory('convert-plan') . '/Movie.mkv';
        file_put_contents($video, str_repeat('v', 64));
        clearstatcache();
        $admission = VideoSubtitlePlanAdmissionFactory::forPlan(
            VideoSubtitlePlanAdmissionFactory::planFor($video, [['stream_order' => 3, 'unique_id' => '77']]),
        );
        $track = new SubtitleTrack();
        $track->setId(3);
        $track->setStreamOrder(3);
        $track->setUid('77');
        $track->setExtension('ass');
        $track->setLanguage('fre');
        $this->primeMkvTracks(new SubtitleTrackCollection([$track]));

        $planned = null;
        $this->workflow->method('extractConvertCleanEmbed')->willReturnCallback(
            function (TaskRunFile $file, SubtitleTrackCollection $tracks, string $from, string $to, ?array $ext, array $lang, ?SubtitleCleaningOptions $options, bool $clean, bool $styled, ?PlannedTracks $plan) use (&$planned): Result {
                $planned = $plan;

                return $this->converted();
            },
        );

        $result = $this->task($admission)->processItem(new TaskRunFile($video));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertInstanceOf(PlannedTracks::class, $planned);
        self::assertSame([3], $planned->streamOrders());
    }

    public function testAPlanRunSkipsAVideoThePlanDoesNotName(): void
    {
        $dir = $this->createTemporaryDirectory('convert-plan');
        file_put_contents($dir . '/Planned.mkv', 'v');
        file_put_contents($dir . '/Other.mkv', 'v');
        clearstatcache();
        $admission = VideoSubtitlePlanAdmissionFactory::forPlan(
            VideoSubtitlePlanAdmissionFactory::planFor($dir . '/Planned.mkv', [['stream_order' => 3]]),
        );

        $result = $this->task($admission)->processItem(new TaskRunFile($dir . '/Other.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame('Not named by the plan', $outcome->report?->summary);
    }

    /** The containers the rewrite refuses are not selected by a Task Picker run. */
    public function testTheDefaultExtensionsAreTheContainersTheRewriteWrites(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(ConvertAssToSrt::class));

        self::assertNotNull($definition);
        self::assertSame('Convert Embedded ASS to SRT', $definition->getLabel());
        self::assertSame(ContainerFormat::EXTENSIONS, $definition->getDefaultOptions()['include_extensions']);
        self::assertSame(VideoSubtitlePlan::class, $definition->getPlanClass());
        self::assertFalse($definition->requiresPlan());
    }

    /** @return Result<SubtitleConversionOutcome> */
    private function converted(): Result
    {
        return Result::successWithObject(SubtitleConversionOutcome::embedded(
            [new SubtitleTrackSummary(3, 'eng', 'ass', 'Signs'), new SubtitleTrackSummary(5, 'en', 'ass')],
            [],
            '/library/.tmp/Movie.abcd1234.mkv',
        ), 'converted');
    }

    private function collectionWithOneTrack(): SubtitleTrackCollection
    {
        $track = new SubtitleTrack();
        $track->setExtension('ass');
        $track->setLanguage('eng');
        return new SubtitleTrackCollection([$track]);
    }

    private function primeMkvTracks(SubtitleTrackCollection $tracks): void
    {
        $this->mkvMerge->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->trackProvider->method('getTrackCollection')
            ->willReturn(Result::successWithObject($tracks));
    }

    /** The MKV branch forwards the provider's failure Result verbatim. */
    public function testMkvTrackFailureIsForwardedVerbatim(): void
    {
        $this->mkvMerge->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->trackProvider->method('getTrackCollection')
            ->willReturn(Result::commandFailure('provider blew up'));

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isFailure());
        self::assertSame(
            ['Could not read the subtitle tracks', 'provider blew up'],
            [FileReport::failure($result)->summary, FileReport::failure($result)->details[0]->text ?? ''],
        );
    }

    public function testNonMkvMediaInfoFailureIsForwardedVerbatim(): void
    {
        $this->containerTracks->method('read')->willReturn(Result::commandFailure('mediainfo blew up'));

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mp4'));

        self::assertTrue($result->isFailure());
        self::assertSame(
            ['Could not read the subtitle tracks', 'mediainfo blew up'],
            [FileReport::failure($result)->summary, FileReport::failure($result)->details[0]->text ?? ''],
        );
    }

    public function testEmptyTracksIsARealNoOp(): void
    {
        $this->primeMkvTracks(new SubtitleTrackCollection([]));

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertSame('No subtitle track', $this->unchangedSummary($result));
    }

    public function testNonMkvEmptyTracksIsARealNoOp(): void
    {
        $this->containerTracks->method('read')
            ->willReturn(Result::successWithObject(new SubtitleTrackCollection([])));

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mp4'));

        self::assertSame('No subtitle track', $this->unchangedSummary($result));
    }

    /** A stored MediaInfo older than the video is a declared skip, never a run on the wrong tracks. */
    public function testStaleMediaInfoSkipsTheVideo(): void
    {
        $this->containerTracks->method('read')->willReturn(
            Result::invalidMetadataFailure('stale')->withFailureReason(ContainerTrackFailure::StaleMediaInfo),
        );

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mp4'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame('The stored media information is older than the file', $outcome->report?->summary);
    }

    /** No matching ass tracks short-circuits to a real no-op, and the filter asks for ass. */
    public function testNoMatchingAssTracksIsARealNoOpAndFiltersOnAss(): void
    {
        $this->runOnTheFilesystem();
        $this->primeMkvTracks($this->collectionWithOneTrack());

        $capturedFilters = null;
        $this->trackProvider->method('hasTracks')
            ->willReturnCallback(function ($tracks, $filters) use (&$capturedFilters): bool {
                $capturedFilters = $filters;
                return false;
            });

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertSame('No English or Middle English ASS subtitle', $this->unchangedSummary($result));
        self::assertIsArray($capturedFilters);
        self::assertSame(['ass'], $capturedFilters['ext']);
        self::assertSame(['en', 'enm'], $capturedFilters['language']);
    }

    /** Happy path converts ass -> srt and returns a changed outcome. */
    public function testConvertsAssToSrtAndReturnsChangedOutcome(): void
    {
        $this->primeMkvTracks($this->collectionWithOneTrack());
        $this->trackProvider->method('hasTracks')->willReturn(true);

        $capturedFrom = null;
        $capturedTo = null;
        $this->workflow->method('extractConvertCleanEmbed')
            ->willReturnCallback(function ($item, $tracks, $from, $to) use (&$capturedFrom, &$capturedTo): Result {
                $capturedFrom = $from;
                $capturedTo = $to;
                return $this->converted();
            });

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertSame('ass', $capturedFrom);
        self::assertSame('srt', $capturedTo);

        // One tag per converted track, with its title on hover.
        self::assertNotNull($outcome->report);
        self::assertSame('Converted 2 ASS subtitles to SRT', $outcome->report->summary);
        self::assertCount(2, $outcome->report->details);
        self::assertSame(FileReportDetail::TEXT, $outcome->report->details[1]->kind);
        self::assertStringContainsString('Tabularr picked subtitle 1 (English, ASS)', $outcome->report->details[1]->text);
        $tags = $outcome->report->details[0];
        self::assertSame(FileReportDetail::TAGS, $tags->kind);
        self::assertSame('Converted', $tags->label);
        self::assertSame([
            ['text' => 'Track 3, eng, ASS', 'title' => 'Signs'],
            ['text' => 'Track 5, en, ASS', 'title' => ''],
        ], $tags->items);
    }

    /**
     * A dry run books the file as would-change and reports the tracks a real run would
     * convert, so the monitor shows them before anything is re-muxed.
     */
    public function testADryRunReportsTheTracksARealRunWouldConvert(): void
    {
        $this->primeMkvTracks($this->collectionWithOneTrack());
        $this->trackProvider->method('hasTracks')->willReturn(true);
        $this->workflow->method('extractConvertCleanEmbed')->willReturn(Result::successWithObject(
            SubtitleConversionOutcome::dryRun([new SubtitleTrackSummary(3, 'eng', 'ass')], []),
            'Dry run: subtitles would be converted, cleaned and re-embedded (1 of 1 tracks).',
        ));

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess());
        self::assertStringContainsString('Dry run', $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertFalse($outcome->changed);
        self::assertTrue($outcome->wouldChange);
        self::assertNotNull($outcome->report);
        self::assertSame('Would convert 1 ASS subtitle to SRT', $outcome->report->summary);
        self::assertSame('Would convert', $outcome->report->details[0]->label);
        self::assertSame([['text' => 'Track 3, eng, ASS', 'title' => '']], $outcome->report->details[0]->items);
    }

    /** A file whose only change was a cleaned subtitle says so rather than claiming a conversion. */
    public function testARunThatOnlyCleanedReportsTheCleanedTracks(): void
    {
        $this->primeMkvTracks($this->collectionWithOneTrack());
        $this->trackProvider->method('hasTracks')->willReturn(true);
        $this->workflow->method('extractConvertCleanEmbed')->willReturn(Result::successWithObject(
            SubtitleConversionOutcome::embedded([], [new SubtitleTrackSummary(4, 'eng', 'srt')], '/library/.tmp/Movie.abcd1234.mkv'),
        ));

        $outcome = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'))->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertNotNull($outcome->report);
        self::assertSame('Cleaned 1 subtitle', $outcome->report->summary);
        self::assertSame('Cleaned', $outcome->report->details[0]->label);
        self::assertSame([['text' => 'Track 4, eng, SRT', 'title' => '']], $outcome->report->details[0]->items);
    }

    /** A workflow failure reports the task's cause, with the workflow's message as output. */
    public function testAWorkflowFailureReportsItsCauseAndKeepsTheMessageAsOutput(): void
    {
        $this->primeMkvTracks($this->collectionWithOneTrack());
        $this->trackProvider->method('hasTracks')->willReturn(true);
        $this->workflow->method('extractConvertCleanEmbed')
            ->willReturn(Result::commandFailure('embed failed'));

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isFailure());
        self::assertSame(
            ['Could not convert the subtitles', 'embed failed'],
            [FileReport::failure($result)->summary, FileReport::failure($result)->details[0]->text ?? ''],
        );
    }

    /** Every styled ASS track left as it was names the option that would convert it. */
    public function testStyledTracksLeftAsTheyWereNameTheOption(): void
    {
        $this->primeMkvTracks($this->collectionWithOneTrack());
        $this->trackProvider->method('hasTracks')->willReturn(true);
        $styled = static fn(int $id): array => ['track' => new SubtitleTrackSummary($id, 'eng', 'ass'), 'reason' => TrackLeftReason::Styled];
        $this->workflow->method('extractConvertCleanEmbed')->willReturn(Result::successWithObject(
            SubtitleConversionOutcome::unchanged([$styled(2), $styled(3)]),
        ));

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertSame(NameMark::fromStars('2 ASS subtitles are styled; *Convert Styled ASS Tracks* is off'), $this->unchangedSummary($result));
    }

    /** A workflow that found no track to look at says which tracks the task wanted. */
    public function testAWorkflowWithNoCandidateNamesTheWantedTracks(): void
    {
        $this->primeMkvTracks($this->collectionWithOneTrack());
        $this->trackProvider->method('hasTracks')->willReturn(true);
        $this->workflow->method('extractConvertCleanEmbed')->willReturn(Result::successWithObject(SubtitleConversionOutcome::unchanged([])));

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertSame('No English or Middle English ASS subtitle', $this->unchangedSummary($result));
    }

    public function testCustomLanguagesOptionReachesTheFilter(): void
    {
        $this->runOnTheFilesystem();
        $this->taskRunOptions->initialize(['languages' => ['jpn']]);
        $this->primeMkvTracks($this->collectionWithOneTrack());

        $capturedFilters = null;
        $this->trackProvider->method('hasTracks')
            ->willReturnCallback(function ($tracks, $filters) use (&$capturedFilters): bool {
                $capturedFilters = $filters;
                return false;
            });

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertSame('No Japanese ASS subtitle', $this->unchangedSummary($result));
        self::assertIsArray($capturedFilters);
        self::assertSame(['jpn'], $capturedFilters['language']);
    }

    /**
     * The prefilter, run on a real table, finds every file the per-file check would convert.
     * The default `en` and `enm` reach `eng`, `en-US`, `en-GB`, and Middle English `enm` tracks,
     * and not French or an untagged track.
     */
    public function testTheSearchQueryFindsEveryEnglishTagOnARealTable(): void
    {
        $languages = new LanguageUtils();
        $db = new \SQLite3(':memory:');
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT, deleted_at TEXT)');
        $db->exec('CREATE TABLE mediainfo_text_tracks (id INTEGER PRIMARY KEY, media_file_id INTEGER, codec_id TEXT, format TEXT, language TEXT, language_normalized TEXT)');
        foreach (['en', 'eng', 'en-US', 'en-GB', 'enm', 'fr', null] as $id => $tag) {
            $db->exec("INSERT INTO media_files (id, file_path) VALUES ({$id}, '/m/{$id}.mkv')");
            $track = $db->prepare("INSERT INTO mediainfo_text_tracks (media_file_id, codec_id, format, language, language_normalized) VALUES (:id, 'S_TEXT/ASS', 'ASS', :language, :normalized)");
            self::assertNotFalse($track);
            $track->bindValue(':id', $id, SQLITE3_INTEGER);
            $track->bindValue(':language', $tag);
            $track->bindValue(':normalized', $languages->normalizeToIso2($tag));
            $track->execute();
        }

        $query = $this->task()->getSearchQuery();
        self::assertNotNull($query);
        $select = $db->prepare($query->sql);
        self::assertNotFalse($select, $db->lastErrorMsg());
        foreach ($query->bindings as $name => [$value, $type]) {
            $select->bindValue($name, $value, $type);
        }
        $rows = $select->execute();
        self::assertNotFalse($rows);
        $paths = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $paths[] = $row['file_path'];
        }
        $db->close();

        self::assertSame(['/m/0.mkv', '/m/1.mkv', '/m/2.mkv', '/m/3.mkv', '/m/4.mkv'], $paths);
    }

    /**
     * @param array<string, mixed> $options
     * @return array{clean: bool|null, styled: bool|null}
     */
    private function flagsReachingThePipeline(array $options): array
    {
        $this->taskRunOptions->initialize($options);
        $this->primeMkvTracks($this->collectionWithOneTrack());
        $this->trackProvider->method('hasTracks')->willReturn(true);

        $captured = ['clean' => null, 'styled' => null];
        $this->workflow->method('extractConvertCleanEmbed')->willReturnCallback(
            function ($item, $tracks, $from, $to, $extToClean = [], $langToClean = [], $cleaning = null, bool $clean = true, bool $styled = false) use (&$captured): Result {
                $captured = ['clean' => $clean, 'styled' => $styled];
                return $this->converted();
            },
        );

        self::assertTrue($this->task()->processItem(new TaskRunFile('/library/Movie.mkv'))->isSuccess());
        self::assertIsBool($captured['clean'], 'the pipeline was reached');
        return $captured;
    }

    /** Cleaning is what the Clean tasks are named for, so a conversion cleans nothing by default. */
    public function testConvertedTracksAreNotCleanedByDefault(): void
    {
        self::assertFalse($this->flagsReachingThePipeline([])['clean']);
    }

    public function testTurningCleaningOnReachesThePipeline(): void
    {
        self::assertTrue($this->flagsReachingThePipeline(['clean_subtitle_text' => true])['clean']);
    }

    public function testStyledAssIsSkippedByDefault(): void
    {
        self::assertFalse($this->flagsReachingThePipeline([])['styled']);
    }

    public function testConvertingStyledAssReachesThePipeline(): void
    {
        self::assertTrue($this->flagsReachingThePipeline(['convert_styled' => true])['styled']);
    }

    /**
     * The report summary of an evaluated outcome with no effect, after asserting it is one.
     *
     * @param Result<mixed> $result
     */
    private function unchangedSummary(Result $result): string
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isEvaluated());
        self::assertFalse($outcome->hasEffect());

        return $outcome->report->summary ?? '';
    }

    public function testPositionTwoConvertsOnlyTheSecondOfFourAssTracks(): void
    {
        $tracks = [];
        foreach ([3, 7, 9, 12] as $id) {
            $track = new SubtitleTrack();
            $track->setId($id);
            $track->setStreamOrder($id);
            $track->setLanguage('en');
            $track->setExtension('ass');
            $tracks[] = $track;
        }
        $this->primeMkvTracks(new SubtitleTrackCollection($tracks));
        $this->trackProvider->method('hasTracks')->willReturn(true);
        $this->taskRunOptions->initialize(['track_positions' => ['2'], 'clean_subtitle_text' => false]);
        $workflow = $this->createMock(SubtitlesWorkflow::class);
        $workflow->expects(self::once())->method('extractConvertCleanEmbed')->willReturnCallback(
            function (TaskRunFile $item, SubtitleTrackCollection $selected): Result {
                self::assertSame([7], array_map(static fn(SubtitleTrack $track): int => $track->getId(), $selected->toArray()));
                return $this->converted();
            },
        );
        $this->workflow = $workflow;
        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertNotNull($outcome->report);
        self::assertTrue($outcome->changed);
        self::assertStringContainsString('Tabularr picked subtitle 2 (English, ASS), because the run works on English or Middle English tracks in ASS and it is at position 2, which Required Track Positions names.', $outcome->report->toLogLine());
        self::assertStringContainsString('Tabularr did not pick subtitle 4 (English, ASS), because it is not at position 2, which Required Track Positions names.', $outcome->report->toLogLine());
    }

    public function testMissingPositionLeavesTheFileUnchangedBeforeTheWorkflow(): void
    {
        $this->primeMkvTracks($this->collectionWithOneTrack());
        $this->taskRunOptions->initialize(['track_positions' => ['2']]);
        $workflow = $this->createMock(SubtitlesWorkflow::class);
        $workflow->expects(self::never())->method('extractConvertCleanEmbed');
        $this->workflow = $workflow;
        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));
        self::assertSame(NameMark::fromStars('No subtitle track matches the *Tracks* options'), $this->unchangedSummary($result));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertNotNull($outcome->report);
        self::assertStringContainsString('Tabularr did not pick subtitle 1 (English, ASS), because it is not at position 2, which Required Track Positions names.', $outcome->report->toLogLine());
    }
}
