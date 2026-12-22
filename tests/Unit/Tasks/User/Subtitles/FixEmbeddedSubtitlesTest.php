<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Fixing\EmbeddedFixOutcome;
use App\MediaProcessing\Subtitles\Fixing\EmbeddedSubtitleFixer;
use App\MediaProcessing\Subtitles\Fixing\FixPreview;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\ContainerTrackFailure;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\PlannedTracks;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Results\BlockedReasons;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\VideoSubtitlePlan;
use App\Tasks\SubtitleApply\VideoSubtitlePlanAdmission;
use App\Tasks\User\Subtitles\FixBuiltInPresets;
use App\Tasks\User\Subtitles\FixEmbeddedSubtitles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\FixPreviewFactory;
use Tests\Support\Subtitles\VideoSubtitlePlanAdmissionFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Unit\MediaProcessing\Subtitles\Fixing\SubFixerGoldenTest;

/**
 * Fix Embedded Subtitles: Fix Subtitle Files' options, the Fix preview's engine on each extracted
 * track, and the plan path the Edit Subtitles Apply takes.
 *
 * The extraction and the re-mux are the workflow's, which `SubtitlesWorkflowTest` covers,
 * so the workflow here hands the task's fix one track and reports what it returned.
 */
#[AllowMockObjectsWithoutExpectations]
final class FixEmbeddedSubtitlesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private Config&Stub $config;
    private RunOptions&Stub $runOptions;
    private SubtitlesWorkflow&MockObject $workflow;
    private SubtitleTrackProvider&Stub $trackProvider;
    private MkvMergeProvider&Stub $mkvMerge;
    private ContainerSubtitleTracks&Stub $containerTracks;
    private TaskRunOptions $taskRunOptions;
    private FixPreview $preview;

    protected function setUp(): void
    {
        $this->config = self::createStub(Config::class);
        $this->runOptions = self::createStub(RunOptions::class);
        $this->config->method('runOptions')->willReturn($this->runOptions);
        $this->config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $this->workflow = $this->createMock(SubtitlesWorkflow::class);
        $this->trackProvider = self::createStub(SubtitleTrackProvider::class);
        $this->mkvMerge = self::createStub(MkvMergeProvider::class);
        $this->containerTracks = self::createStub(ContainerSubtitleTracks::class);
        $this->taskRunOptions = new TaskRunOptions();

        $previewConfig = self::createStub(Config::class);
        $previewConfig->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $previewConfig->method('runOptions')->willReturn(new RunOptions([]));
        $this->preview = (new FixPreviewFactory($previewConfig, self::createStub(DisplayUtils::class)))->preview;
    }

    /**
     * The two Fix tasks share one schema and one set of defaults, so a preset or a preview
     * means the same for both. The video task adds its MP4 switch after them.
     */
    public function testTheOptionsAreFixSubtitleFilesOwnPlusTheMp4Switch(): void
    {
        $registry = new TaskRegistry();
        $video = $registry->get(TaskKeys::of(FixEmbeddedSubtitles::class));
        $sidecar = $registry->get(TaskKeys::of(FixSubtitleFiles::class));

        self::assertNotNull($video);
        self::assertNotNull($sidecar);
        self::assertSame(FixEmbeddedSubtitles::class, $video->getClassName());
        $schema = array_values($video->getOptionsSchema());
        $trackFields = count(\App\Tasks\TrackSelection\TrackTaskOption::FIELDS);
        [$roles, $excluded, $positions] = \App\Tasks\TrackSelection\TrackTaskOption::FIELDS;
        self::assertSame([$roles, [...$excluded, 'folded' => true], [...$positions, 'folded' => true]], array_slice($schema, 0, $trackFields));
        $schema = array_slice($schema, $trackFields);
        $shared = count(FixSubtitleFiles::OPTIONS_SCHEMA);
        self::assertSame(FixSubtitleFiles::OPTIONS_SCHEMA, array_slice($schema, 0, $shared));
        self::assertSame(array_values($sidecar->getOptionsSchema()), array_slice($schema, 0, $shared));
        self::assertSame([FixEmbeddedSubtitles::MP4_OVERLAP_REMOVAL], array_column(array_slice($schema, $shared), 'key'));
        self::assertSame([true], array_column(array_slice($schema, $shared), 'folded'));
        self::assertTrue($video->getDefaultOptions()[FixEmbeddedSubtitles::MP4_OVERLAP_REMOVAL]);
        self::assertArrayNotHasKey(FixEmbeddedSubtitles::MP4_OVERLAP_REMOVAL, $sidecar->getDefaultOptions());
        foreach (FixSubtitleFiles::FIX_DEFAULTS as $key => $value) {
            self::assertSame($value, $video->getDefaultOptions()[$key] ?? null, $key);
            self::assertSame($value, $sidecar->getDefaultOptions()[$key] ?? null, $key);
        }
        self::assertSame(ContainerFormat::EXTENSIONS, $video->getDefaultOptions()['include_extensions']);
        self::assertSame(VideoSubtitlePlan::class, $video->getPlanClass());
        self::assertFalse($video->requiresPlan(), 'The Task Picker still runs it.');
    }

    /** Each track is fixed by the engine the Fix panel previews with, so the track written is the After text shown. */
    public function testEachTrackIsFixedAsTheFixPreviewShowsIt(): void
    {
        $fixture = SubFixerGoldenTest::fixtures()[0];
        $source = (string) file_get_contents(SubFixerGoldenTest::inputPath($fixture));
        $track = $this->extractedTrack(2, 'eng');
        $options = ['clean_first' => true, 'shorten_long_duration' => true, 'extend_short_lines' => true];
        $this->taskRunOptions->initialize($options);

        $fixed = $this->fixOneTrack($track, $source, EmbeddedFixOutcome::embedded([SubtitleTrackSummary::of($track)], [], '/media/.tmp/x.mkv'));

        $expected = $this->preview->fromText($source, $track->getSubtitleFile()->getBaseName(), $options)->getValue();
        self::assertTrue($expected['wouldWrite'], 'The fixture has something to fix.');
        self::assertTrue($fixed['fix']->isSuccess(), $fixed['fix']->getMessage());
        self::assertSame($expected['afterText'], $fixed['fix']->getValue());

        self::assertTrue($fixed['result']->isSuccess(), $fixed['result']->getMessage());
        $outcome = $fixed['result']->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate);
        self::assertSame('Fixed 1 subtitle', $outcome->report?->summary);
    }

    /**
     * With Subtitle Cleaning on and Finished Output at Wait When Unsure, a track whose clean removed
     * a cue at exactly the Removal Score Threshold holds the video with the reason Clean Embedded
     * Subtitles gives, and the hold is set before the install, which reads it.
     */
    public function testWaitWhenUnsureHoldsAVideoWhoseCleanRemovedACueAtTheThreshold(): void
    {
        [$outcome, $heldAtInstall] = $this->fixAtWaitWhenUnsure('www.example.com');

        self::assertTrue($heldAtInstall, 'The install reads the hold.');
        self::assertSame(
            NameMark::fromStars('*Finished Output* is *Wait When Unsure*, and the cleaner removed the cue at 0:01 of track 2, eng, "www.example.com", whose score is exactly the Removal Score Threshold of 3 points, so the fixed file waits in *Staged Files*.'),
            $outcome->reviewReason,
        );
    }

    public function testWaitWhenUnsureInstallsAVideoWhoseCleanRemovedNoCueAtTheThreshold(): void
    {
        // This ad scores far above the threshold, so the clean is sure of it.
        [$outcome, $heldAtInstall] = $this->fixAtWaitWhenUnsure('Support us and become VIP member to remove all ads from www.OpenSubtitles.org');

        self::assertFalse($heldAtInstall);
        self::assertNull($outcome->reviewReason);
        self::assertTrue($outcome->changed);
    }

    /**
     * Fixes one English track whose first cue is `$ad`, or none, with Subtitle Cleaning on and
     * Finished Output at Wait When Unsure, and answers the outcome and whether the item held its
     * output when the workflow installed it.
     *
     * @return array{ProcessOutcome, bool}
     */
    private function fixAtWaitWhenUnsure(string $ad): array
    {
        $this->runOptions->method('getFinishedOutputValue')->willReturn('wait-when-unsure');
        $this->taskRunOptions->initialize(['clean_first' => true, 'shorten_long_duration' => true]);
        $track = $this->extractedTrack(2, 'eng');
        $text = ($ad === '' ? '' : "1\n00:00:01,000 --> 00:00:03,000\n" . $ad . "\n\n")
            . "2\n00:00:05,000 --> 00:00:07,000\nWhere were you last night?\n\n3\n00:00:08,000 --> 00:00:09,000\nI was at home, reading the paper by the fire.\n";
        $this->primeMkvTracks([$track]);
        $this->containerTracks->method('read')->willReturn(Result::successWithObject(new SubtitleTrackCollection([$track])));
        $this->workflow->expects($this->once())->method('extractFixEmbed')->willReturnCallback(
            static function (TaskRunFile $file, SubtitleTrackCollection $tracks, ?PlannedTracks $plan, callable $fixTrack, bool $finalize = true) use ($track, $text): Result {
                self::assertFalse($finalize, 'At Wait When Unsure the task installs once it knows whether it holds.');
                $fixed = $fixTrack($track, $text);
                self::assertInstanceOf(Result::class, $fixed);
                self::assertTrue($fixed->isSuccess(), $fixed->getMessage());

                return Result::successWithObject(EmbeddedFixOutcome::embedded([SubtitleTrackSummary::of($track)], [], '/media/.tmp/x.mkv'));
            },
        );
        $heldAtInstall = null;
        $this->workflow->expects($this->once())->method('finalize')->willReturnCallback(
            static function (TaskRunFile $file, SubtitleTrackCollection $tracks, string $temp, ?int $copiesBefore) use (&$heldAtInstall): Result {
                self::assertSame(0, $copiesBefore, 'An install that fails takes back the copies of the tracks the fix kept.');
                $heldAtInstall = $file->holdsOutput();

                return Result::success();
            },
        );

        $result = $this->task()->processItem(new TaskRunFile('/media/Show - S01E04.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return [$outcome, $heldAtInstall === true];
    }

    /**
     * An MP4 shows one cue at a time, so a sound description the fix moves to the top beside
     * its dialogue is merged into it, as the preview for an MP4 shows. An MKV keeps both cues.
     */
    public function testAnMp4TrackIsFixedWithNoOverlappingCues(): void
    {
        $text = "1\n00:00:13,230 --> 00:00:14,598\nIT WAS MY FIRST SLIPUP\n\n"
            . "2\n00:00:14,623 --> 00:00:16,625\nIN NINE YEARS OF MIKING YOU.\n[phone rings]\n\n"
            . "3\n00:00:16,668 --> 00:00:18,515\nI'LL GET IT.\n\n";
        // Move SDH to Top makes the overlap, and Advanced One-Line Reshape turns it on.
        $this->taskRunOptions->initialize(FixBuiltInPresets::ONE_LINE_RESHAPE);
        $mp4Track = $this->extractedTrack(0, 'en');
        $mkvTrack = $this->extractedTrack(2, 'eng');

        $mp4 = $this->fixOneTrack($mp4Track, $text, video: '/media/Show - S01E04.mp4');
        $mkv = $this->fixOneTrack($mkvTrack, $text);

        self::assertTrue($mp4['fix']->isSuccess(), $mp4['fix']->getMessage());
        $expected = $this->preview->fromText($text, $mp4Track->getSubtitleFile()->getBaseName(), FixBuiltInPresets::ONE_LINE_RESHAPE, true)->getValue();
        self::assertSame($expected['afterText'], $mp4['fix']->getValue());
        self::assertStringContainsString("[phone rings]\nIN NINE YEARS OF MIKING YOU.", (string) $mp4['fix']->getValue());
        self::assertStringNotContainsString('{\an8}', (string) $mp4['fix']->getValue());

        self::assertTrue($mkv['fix']->isSuccess(), $mkv['fix']->getMessage());
        self::assertStringContainsString("{\\an8}[phone rings]", (string) $mkv['fix']->getValue(), 'an MKV keeps the cue at the top beside its dialogue');
    }

    /** With the switch off, an MP4 whose fixed track would overlap fails rather than lose the cues. */
    public function testWithOverlapRemovalOffAnOverlappingMp4TrackFailsTheVideo(): void
    {
        $text = "1\n00:00:14,623 --> 00:00:16,625\nIN NINE YEARS OF MIKING YOU.\n[phone rings]\n\n"
            . "2\n00:00:16,668 --> 00:00:18,515\nI'LL GET IT.\n\n";
        $this->taskRunOptions->initialize([...FixBuiltInPresets::ONE_LINE_RESHAPE, FixEmbeddedSubtitles::MP4_OVERLAP_REMOVAL => false]);

        $fixed = $this->fixOneTrack($this->extractedTrack(0, 'en'), $text, video: '/media/Show - S01E04.mp4');

        self::assertTrue($fixed['fix']->isFailure());
        self::assertSame(EmbeddedSubtitleFixer::OVERLAP_REMOVAL_DISABLED, FileReport::failure($fixed['result'])->summary);
        self::assertSame(
            'The fixed track would have overlapping cues, which an MP4 cannot show. Remove MP4 cue overlaps is off',
            $fixed['fix']->getMessage(),
        );
    }

    /**
     * A track whose cues the fix leaves as they are differs from the fixed text only in the
     * layout mkvextract writes, so the video is not rewritten, and the preview says so too.
     */
    public function testATrackWhoseCuesStayTheSameIsLeftAsItIs(): void
    {
        $text = "\u{FEFF}1\r\n00:00:01,000 --> 00:00:03,000\r\nThe fog came in early.\r\n\r\n"
            . "2\r\n00:00:04,000 --> 00:00:06,000\r\nLight the lamp.\r\n\r\n";
        $this->taskRunOptions->initialize(['clean_first' => false]);
        $name = $this->extractedTrack(2, 'eng')->getSubtitleFile()->getBaseName();
        $preview = $this->preview->fromText($text, $name, ['clean_first' => false])->getValue();
        self::assertFalse($preview['wouldWrite'], 'The fixed text differs from the source in its layout alone.');

        $fixed = $this->fixOneTrack($this->extractedTrack(2, 'eng'), $text);

        self::assertTrue($fixed['fix']->isNoOp(), $fixed['fix']->getMessage());
        self::assertSame('Nothing to fix.', $fixed['fix']->getMessage());
    }

    /** A fix that would leave no cue is refused, as Fix Subtitle Files refuses to write it. */
    public function testATrackTheFixWouldEmptyIsLeftAsItIs(): void
    {
        // Restyle Punctuation and Capitals removes a smiley alone, which empties the track.
        $this->taskRunOptions->initialize(['restyle_text' => true]);
        $fixed = $this->fixOneTrack($this->extractedTrack(2, 'eng'), "1\n00:00:01,000 --> 00:00:02,000\n:)\n\n");

        self::assertTrue($fixed['fix']->isNoOp());
        self::assertSame(FixPreview::REFUSED_EMPTY, $fixed['fix']->getMessage());
    }

    /** A track of one cue is fixed, as Fix Subtitle Files fixes the same subtitle as a file. */
    public function testATrackOfOneCueIsFixed(): void
    {
        $this->taskRunOptions->initialize(['extend_short_lines' => true]);
        $fixed = $this->fixOneTrack($this->extractedTrack(2, 'eng'), "1\n00:00:01,000 --> 00:00:01,300\nOnly line.\n\n");

        self::assertTrue($fixed['fix']->isSuccess(), $fixed['fix']->getMessage());
        self::assertStringContainsString("00:00:01,000 --> 00:00:02,000\nOnly line.", (string) $fixed['fix']->getValue());
    }

    /** The extracted name carries the track's language, so the clean's English-only gate reads it as a sidecar's name. */
    public function testTheCleanGateReadsTheTracksLanguageFromItsName(): void
    {
        $text = "1\n00:00:00,500 --> 00:00:02,000\nSubtitles by www.OpenSubtitles.org\n\n"
            . "2\n00:00:05,000 --> 00:00:07,000\nHola.\n\n3\n00:00:09,000 --> 00:00:11,000\nAdios.\n\n";
        $this->taskRunOptions->initialize(['clean_first' => true, 'cleaning_languages' => ['en', 'eng', 'und']]);

        $spanish = $this->fixOneTrack($this->extractedTrack(2, 'spa'), $text);
        $english = $this->fixOneTrack($this->extractedTrack(3, 'eng'), $text);

        $spanishAfter = $spanish['fix']->isSuccess() ? (string) $spanish['fix']->getValue() : $text;
        self::assertStringContainsString('OpenSubtitles', $spanishAfter, 'the English ad profile leaves a Spanish track alone');
        self::assertTrue($english['fix']->isSuccess(), $english['fix']->getMessage());
        self::assertStringNotContainsString('OpenSubtitles', (string) $english['fix']->getValue());
    }

    public function testAPlanHandsTheWorkflowItsTracks(): void
    {
        $video = $this->createTemporaryDirectory('fix-video-plan') . '/Show - S01E04.mkv';
        file_put_contents($video, str_repeat('v', 64));
        clearstatcache();
        $admission = VideoSubtitlePlanAdmissionFactory::forPlan(
            VideoSubtitlePlanAdmissionFactory::planFor($video, [['stream_order' => 2, 'unique_id' => '333']]),
        );
        $this->primeMkvTracks([$this->extractedTrack(2, 'fre', '333'), $this->extractedTrack(3, 'eng', '444')]);

        $planned = null;
        $this->workflow->expects($this->once())->method('extractFixEmbed')->willReturnCallback(
            static function (TaskRunFile $file, SubtitleTrackCollection $tracks, ?PlannedTracks $plan) use (&$planned): Result {
                $planned = $plan;

                return Result::successWithObject(EmbeddedFixOutcome::unchanged([['track' => new SubtitleTrackSummary(2, 'eng', 'srt'), 'reason' => 'Nothing to fix']]));
            },
        );

        $result = $this->task($admission)->processItem(new TaskRunFile($video));

        self::assertTrue($result->isSuccess());
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertFalse($result->getValue()->changed);
        self::assertInstanceOf(PlannedTracks::class, $planned);
        self::assertSame([2], $planned->streamOrders());
    }

    public function testAPlanRunSkipsAVideoThatChangedAfterItsPreview(): void
    {
        $video = $this->createTemporaryDirectory('fix-video-plan') . '/Show - S01E04.mkv';
        file_put_contents($video, str_repeat('v', 64));
        clearstatcache();
        $admission = VideoSubtitlePlanAdmissionFactory::forPlan(
            VideoSubtitlePlanAdmissionFactory::planFor($video, [['stream_order' => 2]], mtime: 1_000_000),
        );
        $this->workflow->expects($this->never())->method('extractFixEmbed');

        $result = $this->task($admission)->processItem(new TaskRunFile($video));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame(basename($video) . NameMark::fromStars(' changed after *Edit Subtitles* read it, so it was left as it is. Open it in *Edit Subtitles* again'), $outcome->report?->summary);
    }

    /** Without a plan the workflow fixes every SRT track, so no plan reaches it. */
    public function testATaskPickerRunFixesEverySrtTrack(): void
    {
        $this->primeMkvTracks([$this->extractedTrack(2, 'eng')]);
        $this->workflow->expects($this->once())->method('extractFixEmbed')
            ->with(self::anything(), self::anything(), null, self::anything())
            ->willReturn(Result::successWithObject(EmbeddedFixOutcome::unchanged([])));

        self::assertTrue($this->task()->processItem(new TaskRunFile('/media/Show - S01E04.mkv'))->isSuccess());
    }

    /** SubFixer retimes cues, so the workflow records the tracks it changed for their checks. */
    public function testTheFixAsksTheWorkflowToRecordTheTracksItRetimes(): void
    {
        $this->primeMkvTracks([$this->extractedTrack(2, 'eng')]);
        $retimes = null;
        $this->workflow->expects($this->once())->method('extractFixEmbed')->willReturnCallback(
            static function (TaskRunFile $file, SubtitleTrackCollection $tracks, ?PlannedTracks $plan, callable $fix, bool $finalize = true, bool $retimesTracks = false) use (&$retimes): Result {
                $retimes = $retimesTracks;

                return Result::successWithObject(EmbeddedFixOutcome::unchanged([]));
            },
        );

        $result = $this->task()->processItem(new TaskRunFile('/media/Show - S01E04.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($retimes);
    }

    /** An MP4's tracks come from the container track reader, never from mkvmerge. */
    public function testAnMp4ReadsItsTracksFromTheContainerReader(): void
    {
        $this->containerTracks->method('read')->willReturn(Result::successWithObject(new SubtitleTrackCollection([$this->extractedTrack(0, 'en')])));
        $this->mkvMerge->method('getMetadataResult')->willThrowException(new \LogicException('An MP4 has no mkvmerge metadata.'));
        $this->workflow->expects($this->once())->method('extractFixEmbed')->willReturn(Result::successWithObject(EmbeddedFixOutcome::unchanged([['track' => new SubtitleTrackSummary(2, 'eng', 'srt'), 'reason' => 'Nothing to fix']])));

        self::assertTrue($this->task()->processItem(new TaskRunFile('/media/Show - S01E04.mp4'))->isSuccess());
    }

    /** A stored MediaInfo older than the MP4 is a declared skip, never a run on the wrong tracks. */
    public function testStaleMediaInfoSkipsTheVideo(): void
    {
        $this->containerTracks->method('read')->willReturn(
            Result::invalidMetadataFailure('stale')->withFailureReason(ContainerTrackFailure::StaleMediaInfo),
        );
        $this->workflow->expects($this->never())->method('extractFixEmbed');

        $result = $this->task()->processItem(new TaskRunFile('/media/Show - S01E04.mp4'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame('The stored media information is older than the file', $outcome->report?->summary);
    }

    public function testADryRunReportsWhatARealRunWouldFix(): void
    {
        $this->primeMkvTracks([$this->extractedTrack(2, 'eng')]);
        $this->workflow->method('extractFixEmbed')->willReturn(Result::successWithObject(
            EmbeddedFixOutcome::dryRun([new SubtitleTrackSummary(2, 'eng', 'srt')], []),
            'Dry run: subtitles would be fixed and re-embedded (1 of 1 tracks).',
        ));

        $result = $this->task()->processItem(new TaskRunFile('/media/Show - S01E04.mkv'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->wouldChange);
        self::assertFalse($outcome->changed);
        self::assertSame('Would fix 1 subtitle', $outcome->report?->summary);
    }

    public function testAVideoWithNoSubtitleTrackIsANoOp(): void
    {
        $this->primeMkvTracks([]);
        $this->workflow->expects($this->never())->method('extractFixEmbed');

        self::assertTrue($this->task()->processItem(new TaskRunFile('/media/Show - S01E04.mkv'))->isSuccess());
    }

    public function testTheSearchQuerySelectsVideosWithAnSrtTrack(): void
    {
        $query = $this->task()->getSearchQuery();

        self::assertSame(SearchMode::QUERY, $this->task()->getDefaultSearchMode());
        self::assertNotNull($query);
        $values = array_column($query->bindings, 0);
        foreach (['S_TEXT/UTF8', 'TX3G', 'TEXT', 'TIMED TEXT'] as $name) {
            self::assertContains($name, $values);
        }
        self::assertNotContains('S_TEXT/ASS', $values);
    }

    /**
     * Runs the task on one track of the video and has the workflow call the task's fix on it
     * with the given text. An MP4's track comes from the stored MediaInfo record.
     *
     * @return array{fix: Result<string>, result: Result<mixed>}
     */
    private function fixOneTrack(SubtitleTrack $track, string $text, ?EmbeddedFixOutcome $outcome = null, string $video = '/media/Show - S01E04.mkv'): array
    {
        // Fresh doubles, so a test that fixes two tracks configures each run once.
        $this->workflow = $this->createMock(SubtitlesWorkflow::class);
        $this->trackProvider = self::createStub(SubtitleTrackProvider::class);
        $this->mkvMerge = self::createStub(MkvMergeProvider::class);
        $this->containerTracks = self::createStub(ContainerSubtitleTracks::class);
        $this->primeMkvTracks([$track]);
        $this->containerTracks->method('read')->willReturn(Result::successWithObject(new SubtitleTrackCollection([$track])));
        $fix = null;
        $this->workflow->method('extractFixEmbed')->willReturnCallback(
            static function (TaskRunFile $file, SubtitleTrackCollection $tracks, ?PlannedTracks $plan, callable $fixTrack) use ($track, $text, $outcome, &$fix): Result {
                $called = $fixTrack($track, $text);
                self::assertInstanceOf(Result::class, $called);
                $fix = $called;
                // A failed fix stops the video, as the real workflow does.
                if ($called->isFailure()) {
                    return Result::commandFailure("Could not fix the subtitle track\nTrack 0")->withCause($called);
                }

                return $outcome === null
                    ? Result::successWithObject(EmbeddedFixOutcome::unchanged([['track' => new SubtitleTrackSummary(2, 'eng', 'srt'), 'reason' => 'Nothing to fix']]))
                    : Result::successWithObject($outcome);
            },
        );

        $result = $this->task()->processItem(new TaskRunFile($video));
        self::assertInstanceOf(Result::class, $fix);
        self::assertSame($fix->isFailure(), $result->isFailure(), 'the video fails exactly when its track fix fails');

        return ['fix' => $fix, 'result' => $result];
    }

    /** A track as mkvmerge describes it, pointed at the name the extractor gives it. */
    private function extractedTrack(int $streamOrder, string $language, string $uid = ''): SubtitleTrack
    {
        $track = new SubtitleTrack();
        $track->setId($streamOrder);
        $track->setStreamOrder($streamOrder);
        $track->setUid($uid);
        $track->setLanguage($language);
        $track->setExtension('srt');
        $track->setSubtitleFile((new TaskRunFileFactory())->createSubtitleFile(
            '/tmp/.Show - S01E04_track' . $streamOrder . '_[' . $language . '].srt',
        ));

        return $track;
    }

    /** @param list<SubtitleTrack> $tracks */
    private function primeMkvTracks(array $tracks): void
    {
        $this->mkvMerge->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->trackProvider->method('getTrackCollection')->willReturn(Result::successWithObject(new SubtitleTrackCollection($tracks)));
    }

    private function task(?VideoSubtitlePlanAdmission $admission = null): FixEmbeddedSubtitles
    {
        return new FixEmbeddedSubtitles(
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
            new EmbeddedSubtitleFixer($this->preview, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class)),
            $admission ?? VideoSubtitlePlanAdmissionFactory::withoutPlan(),
            new \App\Tasks\TrackSelection\SubtitleTrackSelectionFactory($this->taskRunOptions, new \App\Tasks\TrackSelection\TrackSelector(new \App\Tasks\TrackEdit\TrackRoleDetector(), new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils()), new \App\Core\Utils\LanguageUtils())),
        );
    }

    /** @return iterable<string, array{string, string, bool, bool, bool, list<array{string, FileReportTagTone}>}> */
    public static function reportPaths(): iterable
    {
        yield 'no tracks' => ['empty', 'No subtitle track', false, false, false, []];
        yield 'no srt' => ['miss', 'No SRT subtitle track to fix', false, false, false, []];
        yield 'unchanged' => ['unchanged', '1 subtitle would lose too many cues', false, false, false, [['Would lose too many cues', FileReportTagTone::Kept]]];
        yield 'changed' => ['changed', 'Fixed 1 subtitle', true, false, false, [['Fixed', FileReportTagTone::Changed], ['Would lose too many cues', FileReportTagTone::Kept]]];
        yield 'dry' => ['dry', 'Would fix 1 subtitle', false, true, false, [['Would fix', FileReportTagTone::Changed], ['Would lose too many cues', FileReportTagTone::Kept]]];
        yield 'read failure' => ['read', 'Could not read the subtitle tracks', false, false, true, []];
        yield 'workflow failure' => ['workflow', 'Could not fix the subtitles', false, false, true, []];
    }

    /** @return iterable<string, array{list<string>, string, bool, list<string>}> */
    public static function leftTracks(): iterable
    {
        yield 'one that needs no fix' => [['Nothing to fix.'], '1 subtitle needs no fix', false, ['No fix needed']];
        yield 'two that need no fix' => [['Nothing to fix.', SubtitlesWorkflow::SAME_AS_VIDEO], '2 subtitles need no fix', false, ['No fix needed']];
        yield 'two empty' => [[SubtitlesWorkflow::TRACK_IS_EMPTY, SubtitlesWorkflow::TRACK_IS_EMPTY], '2 subtitles are empty', false, ['Empty']];
        yield 'two whose fix was refused' => [[FixPreview::REFUSED_EMPTY, 'The fix would keep 5 of 20 cues.'], '2 subtitles would lose too many cues', true, ['Would lose too many cues']];
        yield 'one that needs no fix and one empty' => [['Nothing to fix.', SubtitlesWorkflow::TRACK_IS_EMPTY], '2 subtitles were left as they were, for 2 different reasons', false, ['No fix needed', 'Empty']];
        yield 'one of each' => [['Nothing to fix.', SubtitlesWorkflow::TRACK_IS_EMPTY, 'The fix would keep 5 of 20 cues.'], '3 subtitles were left as they were, for 3 different reasons, and some need a look', true, ['No fix needed', 'Would lose too many cues', 'Empty']];
    }

    /**
     * A video whose every track was left for one cause gives that cause, and one whose tracks were
     * left for different causes counts the tracks and the causes. A track whose fix was refused is
     * never called one that needs no fix, and its video is blocked.
     *
     * @param list<string> $reasons
     * @param list<string> $labels
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('leftTracks')]
    public function testAVideoWhoseTracksWereLeftNamesEveryCause(array $reasons, string $summary, bool $blocked, array $labels): void
    {
        $this->primeMkvTracks([$this->extractedTrack(2, 'eng')]);
        $left = [];
        foreach ($reasons as $index => $reason) {
            $left[] = ['track' => new SubtitleTrackSummary($index + 2, 'eng', 'srt'), 'reason' => $reason];
        }
        $this->workflow->method('extractFixEmbed')->willReturn(Result::successWithObject(EmbeddedFixOutcome::unchanged($left)));

        $report = $this->task()->processItem(new TaskRunFile('/private/Movie.mkv'))->getValue()?->report;

        self::assertNotNull($report);
        self::assertSame($summary, $report->summary);
        self::assertSame($labels, array_map(static fn(FileReportDetail $detail): string => $detail->label, array_values(array_filter($report->details, static fn(FileReportDetail $detail): bool => $detail->label !== ''))));
        self::assertSame($blocked, BlockedReasons::contain(FixEmbeddedSubtitles::class, $report->summary));
    }

    /** @param list<array{string, FileReportTagTone}> $tags */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $path, string $summary, bool $changed, bool $dry, bool $failure, array $tags): void
    {
        $source = '/private/Movie.mkv';
        $this->mkvMerge->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->trackProvider->method('getTrackCollection')->willReturn($path === 'read' ? Result::commandFailure('tool detail')
            : Result::successWithObject(new SubtitleTrackCollection($path === 'empty' ? [] : [$this->extractedTrack(2, 'eng')])));
        $left = [['track' => new SubtitleTrackSummary(3, 'fra', 'srt'), 'reason' => FixPreview::REFUSED_EMPTY]];
        $fixed = [new SubtitleTrackSummary(2, 'eng', 'srt')];
        $fix = match ($path) {
            'changed' => EmbeddedFixOutcome::embedded($fixed, $left, '/private/output.mkv'),
            'dry' => EmbeddedFixOutcome::dryRun($fixed, $left),
            'miss' => EmbeddedFixOutcome::unchanged([]),
            default => EmbeddedFixOutcome::unchanged($left),
        };
        $this->workflow->method('extractFixEmbed')->willReturn($path === 'workflow' ? Result::commandFailure('tool detail') : Result::successWithObject($fix));
        $result = $this->task()->processItem(new TaskRunFile($source));

        if ($failure) {
            self::assertTrue($result->isFailure());
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString($source, $report->summary);
            self::assertStringNotContainsString('tool detail', $report->summary);
            return;
        }
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame($changed, $outcome->changed);
        self::assertSame($dry, $outcome->wouldChange);
        self::assertFalse($outcome->matched);
        self::assertNotNull($outcome->report);
        self::assertSame($summary, $outcome->report->summary);
        $actual = [];
        foreach ($outcome->report->details as $detail) {
            if ($detail->kind === FileReportDetail::TAGS) {
                $actual[] = [$detail->label, $detail->tone];
                self::assertNotEmpty($detail->items);
            }
        }
        self::assertSame($tags, $actual);

        if ($path !== 'empty' && $path !== 'miss') {
            self::assertNotEmpty($outcome->report->details);
            $existing = array_values(array_filter($outcome->report->details, static fn(FileReportDetail $detail): bool => $detail->kind === FileReportDetail::TAGS));
            $lastKey = array_key_last($existing);
            self::assertNotNull($lastKey);
            $last = $existing[$lastKey];
            self::assertSame(FixPreview::REFUSED_EMPTY, $last->items[0]['title']);
        }
    }

}
