<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Cli\RunOptions;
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
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\PlannedTracks;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Models\FileSource;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\Plans\VideoSubtitlePlan;
use App\Tasks\SubtitleApply\VideoSubtitlePlanAdmission;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\VideoSubtitlePlanAdmissionFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

#[AllowMockObjectsWithoutExpectations]
final class CleanEmbeddedSubtitlesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var Config&Stub */
    private Config $config;

    /** @var RunOptions&MockObject */
    private RunOptions $runOptions;

    /** @var LoggerInterface&Stub */
    private LoggerInterface $logger;

    /** @var ResultHandler&Stub */
    private ResultHandler $resultHandler;

    /** @var SubtitlesWorkflow&MockObject */
    private SubtitlesWorkflow $subtitlesWorkflow;

    /** @var SubtitleTrackProvider&MockObject */
    private SubtitleTrackProvider $subtitleTrackProvider;

    /** @var MkvMergeProvider&MockObject */
    private MkvMergeProvider $mkvMergeProvider;

    /** @var SubtitleHelper&Stub */
    private SubtitleHelper $subtitleHelper;


    /** @var ContainerSubtitleTracks&MockObject */
    private ContainerSubtitleTracks $containerTracks;

    private LiveFileQuery $liveFileQuery;

    private TaskRunOptions $taskRunOptions;

    protected function setUp(): void
    {
        $this->config = self::createStub(Config::class);
        $this->runOptions = $this->createMock(RunOptions::class);
        $this->config->method('runOptions')->willReturn($this->runOptions);
        $this->logger = self::createStub(LoggerInterface::class);
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->subtitlesWorkflow = $this->createMock(SubtitlesWorkflow::class);
        $this->subtitleTrackProvider = $this->createMock(SubtitleTrackProvider::class);
        $this->mkvMergeProvider = $this->createMock(MkvMergeProvider::class);
        $this->subtitleHelper = self::createStub(SubtitleHelper::class);
        $this->containerTracks = $this->createMock(ContainerSubtitleTracks::class);
        $this->liveFileQuery = LiveFileQueryFactory::create();
        $this->taskRunOptions = new TaskRunOptions();
    }

    public function testProcessItemUsesMkvTrackLoadingAndSkipsRuntimeFilterInQueryMode(): void
    {
        $processor = $this->newProcessor();
        $taskRunFile = $this->taskRunFile('C:/media/show/file.mkv');
        $tracks = $this->singleTrackCollection();

        $this->runOptions->expects($this->once())
            ->method('getFileSource')
            ->willReturn(FileSource::DATABASE);

        $this->mkvMergeProvider->expects($this->once())
            ->method('getMetadataResult')
            ->with($taskRunFile)
            ->willReturn(Result::successWithArray(['tracks' => []]));

        $this->subtitleTrackProvider->expects($this->once())
            ->method('getTrackCollection')
            ->with($taskRunFile->getRealPath(), ['tracks' => []])
            ->willReturn(Result::successWithObject($tracks));

        $this->subtitleTrackProvider->expects($this->never())
            ->method('hasTracks');

        $this->containerTracks->expects($this->never())
            ->method('read');

        $this->subtitlesWorkflow->expects($this->once())
            ->method('extractCleanEmbed')
            ->with($taskRunFile, $tracks, self::anything(), self::anything(), self::anything(), self::anything(), true)
            ->willReturn(Result::successWithObject(SubtitleConversionOutcome::embedded([], [new SubtitleTrackSummary(2, 'eng', 'srt')], '/temp/cleaned.mkv')));

        $result = $processor->processItem($taskRunFile);

        $this->assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        $this->assertTrue($outcome->isEvaluated());
        $this->assertTrue($outcome->changed);
        $this->assertTrue($outcome->needsUpdate);
        // Content replacement is derived from the recorded FileReplacement (installed by
        // the subtitle workflow), never declared as an OutputFile.
        $this->assertSame([], $outcome->outputs);
    }

    /**
     * mkvmerge that cannot run reaches the file's failure as its cause, so the run blocks the file under
     * mkvmerge's name and Retry Blocked offers it again once mkvmerge runs.
     */
    public function testAnMkvmergeThatCannotRunIsTheCauseOfTheFilesFailure(): void
    {
        $processor = $this->newProcessor();
        $this->runOptions->method('getFileSource')->willReturn(FileSource::DATABASE);
        $refusal = Result::commandFailure('No executable exists at the path configured for mkvmerge (/opt/missing/mkvmerge). ' . \App\Core\Process\ToolAvailability::FIX_HINT)
            ->withFailureReason(\App\Core\Process\ExternalTool::MkvMerge);
        $this->mkvMergeProvider->method('getMetadataResult')
            ->willReturn(Result::commandFailure('Could not read the file with mkvmerge')->withCause($refusal));

        $result = $processor->processItem($this->taskRunFile('C:/media/show/file.mkv'));

        self::assertTrue($result->isFailure());
        $reasons = [];
        for ($cause = $result; $cause !== null; $cause = $cause->getCause()) {
            $reasons[] = $cause->getFailureReason();
        }
        self::assertContains(\App\Core\Process\ExternalTool::MkvMerge, $reasons);
    }

    public function testProcessItemUsesMediaInfoPathForNonMkv(): void
    {
        $processor = $this->newProcessor();
        $taskRunFile = $this->taskRunFile('C:/media/show/file.mp4');
        $tracks = $this->singleTrackCollection();

        $this->runOptions->expects($this->once())
            ->method('getFileSource')
            ->willReturn(FileSource::DATABASE);

        $this->mkvMergeProvider->expects($this->never())
            ->method('getMetadataResult');

        $this->containerTracks->expects($this->once())
            ->method('read')
            ->with($taskRunFile)
            ->willReturn(Result::successWithObject($tracks));

        $this->subtitlesWorkflow->expects($this->once())
            ->method('extractCleanEmbed')
            ->with($taskRunFile, $tracks)
            ->willReturn(Result::successWithObject(SubtitleConversionOutcome::embedded([], [new SubtitleTrackSummary(2, 'eng', 'srt')], '/temp/cleaned.mkv')));

        $result = $processor->processItem($taskRunFile);

        $this->assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        $this->assertTrue($outcome->isEvaluated());
        $this->assertTrue($outcome->changed);
        $this->assertTrue($outcome->needsUpdate);
        $this->assertSame([], $outcome->outputs);
    }

    public function testProcessItemAppliesRuntimeFilterInFilesystemMode(): void
    {
        $processor = $this->newProcessor();
        $taskRunFile = $this->taskRunFile('C:/media/show/file.mkv');
        $tracks = $this->singleTrackCollection();

        $this->runOptions->expects($this->once())
            ->method('getFileSource')
            ->willReturn(FileSource::DISK);

        $this->mkvMergeProvider->expects($this->once())
            ->method('getMetadataResult')
            ->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));

        $this->subtitleTrackProvider->expects($this->once())
            ->method('getTrackCollection')
            ->willReturn(Result::successWithObject($tracks));

        $this->subtitleTrackProvider->expects($this->once())
            ->method('hasTracks')
            ->with($tracks, ['language' => ['en', 'enm', 'und'], 'ext' => ['srt', 'ass']])
            ->willReturn(false);

        $this->subtitlesWorkflow->expects($this->never())
            ->method('extractCleanEmbed');

        $result = $processor->processItem($taskRunFile);

        $this->assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        $this->assertTrue($outcome->isEvaluated());
        $this->assertEmpty($outcome->outputs);
    }

    /**
 * A dry run is not a check. Rebuilding the workflow's no-op as a plain evaluated
 * outcome dropped the dry-run subtype, so the run summary read "(1 Checked)" and the
 * job's would-change column stayed 0 for a run that had just said it would clean the
 * file.
 */
    /**
     * At Wait When Unsure the task embeds first and installs after, so it holds a video whose
     * cleaner removed a cue at exactly the Removal Score Threshold, with the cue in the reason, and
     * the install then stages it.
     */
    public function testWaitWhenUnsureHoldsAVideoWhoseCleanerRemovedACueAtTheThreshold(): void
    {
        $line = new \App\MediaProcessing\Subtitles\SubtitleLine(new \App\MediaProcessing\Subtitles\SubtitleCleanerLineData());
        $line->setText('Subtitles by someone');
        $line->setStartTime(12.0);
        $this->runOptions->method('getFinishedOutputValue')->willReturn('wait-when-unsure');
        $this->runOptions->method('isDryRun')->willReturn(false);
        $taskRunFile = $this->taskRunFile('C:/media/show/file.mkv');
        $held = null;
        $this->subtitlesWorkflow->expects($this->once())->method('finalize')
            ->willReturnCallback(static function (TaskRunFile $file, SubtitleTrackCollection $tracks, string $temp, ?int $copiesBefore) use (&$held): Result {
                self::assertSame(0, $copiesBefore, 'An install that fails takes back the copies of the tracks the clean kept.');
                $held = $file->holdsOutput();

                return Result::success();
            });

        $result = $this->runWithWorkflowResult(
            Result::successWithObject(SubtitleConversionOutcome::embedded([], [new SubtitleTrackSummary(2, 'eng', 'srt')], '/temp/cleaned.mkv')
                ->withThresholdRemovals([\App\MediaProcessing\Subtitles\Cleaning\ThresholdRemovalWords::entry($line, 'track 2, eng')])),
            $taskRunFile,
            finalized: false,
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($held, 'The install reads the hold, so it is set before the install.');
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertSame(
            NameMark::fromStars('*Finished Output* is *Wait When Unsure*, and the cleaner removed the cue at 0:12 of track 2, eng, "Subtitles by someone", whose score is exactly the Removal Score Threshold of 3 points, so the cleaned file waits in *Staged Files*.'),
            $result->getValue()->reviewReason,
        );
    }

    public function testWaitWhenUnsureInstallsAVideoItIsSureOf(): void
    {
        $this->runOptions->method('getFinishedOutputValue')->willReturn('wait-when-unsure');
        $this->runOptions->method('isDryRun')->willReturn(false);
        $taskRunFile = $this->taskRunFile('C:/media/show/file.mkv');
        $this->subtitlesWorkflow->expects($this->once())->method('finalize')->willReturn(Result::success());

        $result = $this->runWithWorkflowResult(
            Result::successWithObject(SubtitleConversionOutcome::embedded([], [new SubtitleTrackSummary(2, 'eng', 'srt')], '/temp/cleaned.mkv')),
            $taskRunFile,
            finalized: false,
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($taskRunFile->holdsOutput());
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertNull($result->getValue()->reviewReason);
        self::assertTrue($result->getValue()->changed);
    }

    public function testADryRunNoOpTravelsUpWithItsSubtype(): void
    {
        $result = $this->runWithWorkflowResult(
            Result::successWithObject(SubtitleConversionOutcome::dryRun([], [new SubtitleTrackSummary(2, 'eng', 'srt')]), 'Dry run: subtitles would be cleaned and re-embedded (1 of 2 tracks).'),
        );

        self::assertTrue($result->isSuccess());
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertTrue($result->getValue()->wouldChange);
        self::assertSame('Would clean 1 subtitle', $result->getValue()->report?->summary);
    }

    /** A plain no-op stays a plain no-op: nothing needed cleaning. */
    public function testAPlainNoOpTravelsUpUnchanged(): void
    {
        $result = $this->runWithWorkflowResult(Result::successWithObject(SubtitleConversionOutcome::unchanged([['track' => new SubtitleTrackSummary(2, 'eng', 'srt'), 'reason' => \App\MediaProcessing\Subtitles\Conversion\TrackLeftReason::AlreadyClean]])));

        self::assertTrue($result->isSuccess());
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertFalse($result->getValue()->changed);
        self::assertFalse($result->getValue()->wouldChange);
        self::assertFalse($result->isDryRunNoOp());
    }

    /**
 * Run one MKV item through the task with the workflow answering as given.
 *
 * @param Result<mixed> $workflowResult
 * @return Result<mixed>
 */
    private function runWithWorkflowResult(Result $workflowResult, ?TaskRunFile $taskRunFile = null, bool $finalized = true): Result
    {
        $processor = $this->newProcessor();
        $taskRunFile ??= $this->taskRunFile('C:/media/show/file.mkv');

        $this->runOptions->method('getFileSource')->willReturn(FileSource::DATABASE);
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->subtitleTrackProvider->method('getTrackCollection')
            ->willReturn(Result::successWithObject($this->singleTrackCollection()));
        $this->subtitlesWorkflow->expects($this->once())->method('extractCleanEmbed')
            ->with(self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), $finalized)
            ->willReturn($workflowResult);

        return $processor->processItem($taskRunFile);
    }

    public function testTheTaskOffersOneLanguageSelection(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(CleanEmbeddedSubtitles::class));

        self::assertNotNull($definition);
        $keys = array_column($definition->getOptionsSchema(), 'key');
        self::assertContains('cleaning_languages', $keys);
        self::assertNotContains('subtitle_languages', $keys);
        self::assertArrayNotHasKey('subtitle_languages', $definition->getDefaultOptions());
    }

    public function testAnEmptyLanguageSelectionDoesNotRestrictTheQuery(): void
    {
        $this->taskRunOptions->initialize(['cleaning_languages' => []]);
        $query = $this->newProcessor()->getSearchQuery();

        self::assertNotNull($query);
        self::assertSame(':v1', array_search(['S_TEXT/SSA', SQLITE3_TEXT], $query->bindings, true), 'Only the formats are bound.');
        self::assertStringNotContainsString('mt.language', $query->sql);
        self::assertStringNotContainsString('1 = 0', $query->sql);
    }

    public function testAnEmptyLanguageSelectionDoesNotRestrictTheRuntimeFilter(): void
    {
        $this->taskRunOptions->initialize(['cleaning_languages' => '']);
        $this->runOptions->method('getFileSource')->willReturn(FileSource::DISK);
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $tracks = $this->singleTrackCollection();
        $this->subtitleTrackProvider->method('getTrackCollection')->willReturn(Result::successWithObject($tracks));
        $this->subtitleTrackProvider->expects($this->once())->method('hasTracks')
            ->with($tracks, ['ext' => ['srt', 'ass']])->willReturn(true);
        $this->subtitlesWorkflow->expects($this->once())->method('extractCleanEmbed')
            ->with($this->anything(), $tracks, ['srt', 'ass'], [], $this->callback(
                static fn(SubtitleCleaningOptions $options): bool => $options->languages === [],
            ))->willReturn(Result::successWithObject(SubtitleConversionOutcome::unchanged([])));

        self::assertTrue($this->newProcessor()->processItem($this->taskRunFile('C:/media/show/file.mkv'))->isSuccess());
    }

    /** The timed text of an MP4 and of a MOV has another codec id in each, and the list finds both. */
    public function testGetSearchQueryIncludesTimedText(): void
    {
        $processor = $this->newProcessor();

        $query = $processor->getSearchQuery();

        self::assertNotNull($query);
        $values = array_column($query->bindings, 0);
        foreach (['TX3G', 'TEXT', 'TIMED TEXT', 'S_TEXT/UTF8', 'S_TEXT/ASS'] as $name) {
            self::assertContains($name, $values);
        }
    }

    /** The list holds the files with a track in a format the run cleans, so WebVTT is found once a person picks it. */
    public function testTheListFollowsTheSubtitleFormatsOfTheRun(): void
    {
        $this->taskRunOptions->initialize(['subtitle_formats' => ['vtt']]);

        $query = $this->newProcessor()->getSearchQuery();

        self::assertNotNull($query);
        $values = array_column($query->bindings, 0);
        self::assertContains('S_TEXT/WEBVTT', $values);
        self::assertContains('D_WEBVTT/SUBTITLES', $values);
        self::assertNotContains('S_TEXT/UTF8', $values);
    }

    /** The query binds language values separately from its SQL. */
    public function testGetSearchQueryBindsTheSubtitleLanguagesRatherThanQuotingThem(): void
    {
        $processor = $this->newProcessor();

        $query = $processor->getSearchQuery();

        self::assertNotNull($query);
        self::assertStringNotContainsString("'en'", $query->sql, 'languages must not be quoted into the SQL');
        self::assertStringContainsString('mt.language_normalized = :v1', $query->sql);
        self::assertSame([':v1' => ['EN', SQLITE3_TEXT], ':v2' => ['enm', SQLITE3_TEXT], ':v3' => ['enm-', SQLITE3_TEXT], ':v4' => ['und', SQLITE3_TEXT], ':v5' => ['und-', SQLITE3_TEXT]], array_slice($query->bindings, 0, 5));
    }

    /** The language selection determines which files the query selects. */
    public function testTheCleaningLanguagesOptionSelectsTheFilesTheQueryLooksAt(): void
    {
        $this->taskRunOptions->initialize(['cleaning_languages' => ['es', 'spa']]);
        $processor = $this->newProcessor();

        $query = $processor->getSearchQuery();

        self::assertNotNull($query);
        self::assertSame(
            [':v1' => ['ES', SQLITE3_TEXT], ':v2' => ['S_TEXT/SSA', SQLITE3_TEXT]],
            array_slice($query->bindings, 0, 2),
            'asking for Spanish must bind Spanish, not the hardcoded English',
        );
    }

    /**
     * A code in any case reaches SQL as the uppercase ISO 639-1 code the normalized column
     * holds, so a user typing "ES" or "Spa" finds the Spanish tracks. A region asks for its other
     * spelling too, as `pt-BR` does for `pob`.
     */
    public function testTheCleaningLanguagesOptionIsNormalizedBeforeItReachesTheQuery(): void
    {
        $this->taskRunOptions->initialize(['cleaning_languages' => ['ES', ' Spa ', 'pt-BR']]);
        $processor = $this->newProcessor();

        $query = $processor->getSearchQuery();

        self::assertNotNull($query);
        self::assertSame(
            [
                ':v1' => ['ES', SQLITE3_TEXT],
                ':v2' => ['pt-br', SQLITE3_TEXT],
                ':v3' => ['pob', SQLITE3_TEXT],
            ],
            array_slice($query->bindings, 0, 3),
        );
    }

    /** A run without overrides selects English, Middle English, and untagged subtitles. */
    public function testAnUnsetCleaningLanguagesOptionSelectsEnglishAndUntaggedSubtitles(): void
    {
        $processor = $this->newProcessor();

        $query = $processor->getSearchQuery();

        self::assertNotNull($query);
        self::assertSame([':v1' => ['EN', SQLITE3_TEXT], ':v2' => ['enm', SQLITE3_TEXT], ':v3' => ['enm-', SQLITE3_TEXT], ':v4' => ['und', SQLITE3_TEXT], ':v5' => ['und-', SQLITE3_TEXT]], array_slice($query->bindings, 0, 5));
    }

    /** Filesystem selection uses the same language option as the query. */
    public function testTheCleaningLanguagesAndSubtitleTypesReachTheRuntimeFilter(): void
    {
        $this->taskRunOptions->initialize([
            'cleaning_languages' => ['es', 'spa'],
            'subtitle_formats'     => ['vtt'],
        ]);
        $processor = $this->newProcessor();
        $taskRunFile = $this->taskRunFile('C:/media/show/file.mkv');
        $tracks = $this->singleTrackCollection();

        $this->runOptions->expects($this->once())
            ->method('getFileSource')
            ->willReturn(FileSource::DISK);

        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->subtitleTrackProvider->method('getTrackCollection')
            ->willReturn(Result::successWithObject($tracks));

        $this->subtitleTrackProvider->expects($this->once())
            ->method('hasTracks')
            ->with($tracks, ['language' => ['es', 'spa'], 'ext' => ['vtt']])
            ->willReturn(false);

        $this->subtitlesWorkflow->expects($this->never())
            ->method('extractCleanEmbed');

        // The hasTracks() expectation above is the assertion; this keeps the Result
        // handled rather than dropping it on the floor.
        self::assertTrue($processor->processItem($taskRunFile)->isSuccess());
    }

    /** Extraction and cleaning receive the same language selection. */
    public function testTheLanguageSelectionReachesExtractionAndCleaning(): void
    {
        $this->taskRunOptions->initialize([
            'cleaning_languages' => ['es', 'spa'],
            'subtitle_formats'     => ['srt'],
        ]);

        $processor = $this->newProcessor();
        $taskRunFile = $this->taskRunFile('C:/media/show/file.mkv');
        $tracks = $this->singleTrackCollection();

        $this->runOptions->method('getFileSource')->willReturn(FileSource::DATABASE);
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->subtitleTrackProvider->method('getTrackCollection')->willReturn(Result::successWithObject($tracks));

        $capturedTypes = null;
        $capturedLanguages = null;
        $capturedOptions = null;
        $this->subtitlesWorkflow->method('extractCleanEmbed')->willReturnCallback(
            function (
                $item,
                $trackCollection,
                $extToClean,
                $langToClean,
                ?SubtitleCleaningOptions $options = null,
            ) use (&$capturedTypes, &$capturedLanguages, &$capturedOptions): Result {
                $capturedTypes = $extToClean;
                $capturedLanguages = $langToClean;
                $capturedOptions = $options;

                return Result::successWithObject(SubtitleConversionOutcome::embedded([], [new SubtitleTrackSummary(2, 'eng', 'srt')], '/temp/cleaned.mkv'));
            },
        );

        self::assertTrue($processor->processItem($taskRunFile)->isSuccess());

        self::assertSame(['srt'], $capturedTypes);
        self::assertSame(['es', 'spa'], $capturedLanguages);
        self::assertInstanceOf(SubtitleCleaningOptions::class, $capturedOptions);
        self::assertSame(['es', 'spa'], $capturedOptions->languages);
    }

    /**
     * A plan names the tracks, so a planned Spanish track is cleaned in a run whose
     * language list is English, and the run's own filter is never asked.
     */
    public function testAPlanCleansItsTracksWhateverTheRunsLanguages(): void
    {
        $video = $this->plannedVideo();
        $admission = VideoSubtitlePlanAdmissionFactory::forPlan(VideoSubtitlePlanAdmissionFactory::planFor($video, [
            ['stream_order' => 2, 'unique_id' => '333', 'line_overrides' => ['1000:abc' => 'keep']],
        ]));
        $this->runOptions->method('getFileSource')->willReturn(FileSource::DISK);
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->subtitleTrackProvider->method('getTrackCollection')
            ->willReturn(Result::successWithObject(self::tracks([2 => '333', 3 => '444'])));
        $this->subtitleTrackProvider->expects($this->never())->method('hasTracks');

        $planned = null;
        $this->subtitlesWorkflow->expects($this->once())->method('extractCleanEmbed')->willReturnCallback(
            static function (TaskRunFile $file, SubtitleTrackCollection $tracks, array $types, array $languages, ?SubtitleCleaningOptions $options, ?PlannedTracks $plan) use (&$planned): Result {
                $planned = $plan;

                return Result::successWithObject(SubtitleConversionOutcome::embedded(
                    [],
                    [new SubtitleTrackSummary(2, 'spa', 'srt')],
                    '/media/.tmp/show.1a2b3c4d.mkv',
                ));
            },
        );

        $result = $this->newProcessor($admission)->processItem($this->taskRunFile($video));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertInstanceOf(PlannedTracks::class, $planned);
        self::assertSame([2], $planned->streamOrders());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertSame('Cleaned 1 subtitle', $outcome->report?->summary);
        self::assertSame([['text' => 'Track 2, spa, SRT', 'title' => '']], $outcome->report->details[0]->items);
    }

    public function testAPlanRunSkipsAVideoThatChangedAfterItsPreview(): void
    {
        $video = $this->plannedVideo();
        $admission = VideoSubtitlePlanAdmissionFactory::forPlan(
            VideoSubtitlePlanAdmissionFactory::planFor($video, [['stream_order' => 2, 'unique_id' => '333']], size: 1),
        );
        $this->mkvMergeProvider->expects($this->never())->method('getMetadataResult');
        $this->subtitlesWorkflow->expects($this->never())->method('extractCleanEmbed');

        $result = $this->newProcessor($admission)->processItem($this->taskRunFile($video));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame(basename($video) . ' changed after ' . NameMark::of('Edit Subtitles') . ' read it, so it was left as it is. Open it in ' . NameMark::of('Edit Subtitles') . ' again', $outcome->report?->summary);
    }

    public function testAPlanRunSkipsAVideoWhosePlannedTrackMoved(): void
    {
        $video = $this->plannedVideo();
        $admission = VideoSubtitlePlanAdmissionFactory::forPlan(
            VideoSubtitlePlanAdmissionFactory::planFor($video, [['stream_order' => 2, 'unique_id' => '333']]),
        );
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->subtitleTrackProvider->method('getTrackCollection')
            ->willReturn(Result::successWithObject(self::tracks([2 => '999'])));
        $this->subtitlesWorkflow->expects($this->never())->method('extractCleanEmbed');

        $result = $this->newProcessor($admission)->processItem($this->taskRunFile($video));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame('A planned track is no longer where its preview found it', $outcome->report?->summary);
    }

    /** The containers the rewrite refuses are not selected by a Task Picker run. */
    public function testTheDefaultExtensionsAreTheContainersTheRewriteWrites(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(CleanEmbeddedSubtitles::class));

        self::assertNotNull($definition);
        self::assertSame(ContainerFormat::EXTENSIONS, $definition->getDefaultOptions()['include_extensions']);
        self::assertSame(VideoSubtitlePlan::class, $definition->getPlanClass());
        self::assertFalse($definition->requiresPlan());
    }

    /** A real file, so the admission's live stat has something to compare. */
    private function plannedVideo(): string
    {
        $video = $this->createTemporaryDirectory('clean-video-plan') . '/Show - S01E04.mkv';
        file_put_contents($video, str_repeat('v', 64));
        clearstatcache();

        return $video;
    }

    /**
     * @param array<int, string> $uidsByStreamOrder
     */
    private static function tracks(array $uidsByStreamOrder): SubtitleTrackCollection
    {
        $tracks = [];
        foreach ($uidsByStreamOrder as $streamOrder => $uid) {
            $track = new SubtitleTrack();
            $track->setId($streamOrder);
            $track->setStreamOrder($streamOrder);
            $track->setUid($uid);
            $track->setExtension('srt');
            $track->setLanguage('spa');
            $tracks[] = $track;
        }

        return new SubtitleTrackCollection($tracks);
    }

    private function newProcessor(?VideoSubtitlePlanAdmission $admission = null): CleanEmbeddedSubtitles
    {
        return new CleanEmbeddedSubtitles(
            $this->config,
            $this->logger,
            $this->resultHandler,
            $this->subtitlesWorkflow,
            $this->subtitleTrackProvider,
            $this->mkvMergeProvider,
            $this->subtitleHelper,
            $this->containerTracks,
            $this->liveFileQuery,
            $this->taskRunOptions,
            $admission ?? VideoSubtitlePlanAdmissionFactory::withoutPlan(),
            new LanguageMatcher(new LanguageUtils()),
            new LanguageUtils(),
            new \App\Tasks\TrackSelection\SubtitleTrackSelectionFactory($this->taskRunOptions, new \App\Tasks\TrackSelection\TrackSelector(new \App\Tasks\TrackEdit\TrackRoleDetector(), new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils()), new \App\Core\Utils\LanguageUtils())),
        );
    }

    private function taskRunFile(string $path): TaskRunFile
    {
        return new TaskRunFile($path);
    }

    private function singleTrackCollection(): SubtitleTrackCollection
    {
        $track = self::createStub(SubtitleTrack::class);

        return new SubtitleTrackCollection([$track]);
    }

    /** @return iterable<string, array{string, string, bool, bool, bool, list<array{string, FileReportTagTone}>}> */
    public static function reportPaths(): iterable
    {
        yield 'no tracks' => ['empty', 'No subtitle track', false, false, false, []];
        yield 'filter miss' => ['filter', 'No English SRT or ASS subtitle', false, false, false, []];
        yield 'workflow miss' => ['miss', 'No English SRT or ASS subtitle to clean', false, false, false, []];
        yield 'language' => ['language', NameMark::fromStars('1 subtitle is outside *Subtitle Languages to Clean*'), false, false, false, [['Outside Subtitle Languages to Clean', FileReportTagTone::Kept]]];
        yield 'already clean' => ['clean', '1 subtitle is already clean', false, false, false, [['Already clean', FileReportTagTone::Kept]]];
        yield 'empty track' => ['empty-text', '1 subtitle is empty', false, false, false, [['Empty', FileReportTagTone::Kept]]];
        yield 'same track' => ['same', '1 subtitle is the same as in the video', false, false, false, [['Same as in the video', FileReportTagTone::Kept]]];
        yield 'cleaned' => ['changed', 'Cleaned 1 subtitle', true, false, false, [['Cleaned', FileReportTagTone::Changed]]];
        yield 'would clean' => ['dry', 'Would clean 1 subtitle', false, true, false, [['Would clean', FileReportTagTone::Changed]]];
        yield 'track read failure' => ['tracks-fail', 'Could not read the subtitle tracks', false, false, true, []];
        yield 'mediainfo failure' => ['media-fail', 'Could not read the subtitle tracks', false, false, true, []];
        yield 'workflow failure' => ['workflow-fail', 'Could not clean the subtitles', false, false, true, []];
    }

    /** @param list<array{string, FileReportTagTone}> $tags */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $path, string $summary, bool $changed, bool $dry, bool $failure, array $tags): void
    {
        $this->taskRunOptions->initialize(['cleaning_languages' => ['en']]);
        $this->runOptions->method('getFileSource')->willReturn(FileSource::DISK);
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $tracks = $path === 'empty' ? new SubtitleTrackCollection() : $this->singleTrackCollection();
        $this->subtitleTrackProvider->method('getTrackCollection')->willReturn($path === 'tracks-fail'
            ? Result::commandFailure('/private/input tool detail') : Result::successWithObject($tracks));
        $this->subtitleTrackProvider->method('hasTracks')->willReturn($path !== 'filter');
        $this->containerTracks->method('read')->willReturn(Result::commandFailure('/private/input tool detail'));
        $track = new SubtitleTrackSummary(2, 'eng', 'srt');
        $reason = match ($path) {
            'language' => \App\MediaProcessing\Subtitles\Conversion\TrackLeftReason::OutsideCleaningLanguages,
            'clean' => \App\MediaProcessing\Subtitles\Conversion\TrackLeftReason::AlreadyClean,
            'empty-text' => \App\MediaProcessing\Subtitles\Conversion\TrackLeftReason::Empty,
            default => \App\MediaProcessing\Subtitles\Conversion\TrackLeftReason::SameAsVideo,
        };
        $workflow = match ($path) {
            'changed' => Result::successWithObject(SubtitleConversionOutcome::embedded([], [$track], '/private/output.mkv')),
            'dry' => Result::successWithObject(SubtitleConversionOutcome::dryRun([], [$track])),
            'miss' => Result::successWithObject(SubtitleConversionOutcome::unchanged([])),
            'workflow-fail' => Result::commandFailure('/private/input tool detail'),
            default => Result::successWithObject(SubtitleConversionOutcome::unchanged([['track' => $track, 'reason' => $reason]])),
        };
        $this->subtitlesWorkflow->method('extractCleanEmbed')->willReturn($workflow);
        $result = $this->newProcessor()->processItem($this->taskRunFile('/private/input.' . ($path === 'media-fail' ? 'mp4' : 'mkv')));

        if ($failure) {
            self::assertTrue($result->isFailure());
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString('/private/', $report->summary);
            self::assertStringNotContainsString('tool detail', $report->summary);
            self::assertStringContainsString('tool detail', $report->details[0]->text);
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
            if ($detail->kind === 'tags') {
                $actual[] = [$detail->label, $detail->tone];
                self::assertNotEmpty($detail->items);
            }
        }
        self::assertSame($tags, $actual);
    }

    /** @return iterable<string, array{list<TrackLeftReason>, string, list<string>}> */
    public static function leftTracks(): iterable
    {
        yield 'two clean' => [[TrackLeftReason::AlreadyClean, TrackLeftReason::AlreadyClean], '2 subtitles are already clean', ['Already clean']];
        yield 'two empty' => [[TrackLeftReason::Empty, TrackLeftReason::Empty], '2 subtitles are empty', ['Empty']];
        yield 'two the same' => [[TrackLeftReason::SameAsVideo, TrackLeftReason::SameAsVideo], '2 subtitles are the same as in the video', ['Same as in the video']];
        yield 'two outside' => [[TrackLeftReason::OutsideCleaningLanguages, TrackLeftReason::OutsideCleaningLanguages], NameMark::fromStars('2 subtitles are outside *Subtitle Languages to Clean*'), ['Outside Subtitle Languages to Clean']];
        yield 'mixed' => [
            [TrackLeftReason::AlreadyClean, TrackLeftReason::AlreadyClean, TrackLeftReason::OutsideCleaningLanguages],
            '3 subtitles were left as they were, for 2 different reasons',
            ['Outside Subtitle Languages to Clean', 'Already clean'],
        ];
        yield 'one of ads alone' => [[TrackLeftReason::EveryCueIsAnAd], '1 subtitle would lose every cue', ['Every cue scores as an ad']];
        yield 'two of ads alone' => [[TrackLeftReason::EveryCueIsAnAd, TrackLeftReason::EveryCueIsAnAd], '2 subtitles would lose every cue', ['Every cue scores as an ad']];
        yield 'ads alone beside a clean track' => [
            [TrackLeftReason::AlreadyClean, TrackLeftReason::EveryCueIsAnAd],
            '2 subtitles were left as they were, for 2 different reasons, and some need a look',
            ['Every cue scores as an ad', 'Already clean'],
        ];
    }

    /** A track of ads alone is kept beside a cleaned track, and its tag says why. */
    public function testACleanedVideoNamesTheTrackOfAdsItKept(): void
    {
        $this->taskRunOptions->initialize(['cleaning_languages' => ['en']]);
        $this->runOptions->method('getFileSource')->willReturn(FileSource::DISK);
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->subtitleTrackProvider->method('getTrackCollection')->willReturn(Result::successWithObject($this->singleTrackCollection()));
        $this->subtitleTrackProvider->method('hasTracks')->willReturn(true);
        $kept = ['track' => new SubtitleTrackSummary(3, 'eng', 'srt'), 'reason' => TrackLeftReason::EveryCueIsAnAd];
        $this->subtitlesWorkflow->method('extractCleanEmbed')->willReturn(Result::successWithObject(
            SubtitleConversionOutcome::embedded([], [new SubtitleTrackSummary(5, 'eng', 'srt')], '/private/output.mkv', [$kept]),
        ));

        $outcome = $this->newProcessor()->processItem($this->taskRunFile('/private/input.mkv'))->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertNotNull($outcome->report);
        self::assertSame('Cleaned 1 subtitle', $outcome->report->summary);
        self::assertSame(['Cleaned', 'Every cue scores as an ad'], array_values(array_map(
            static fn(FileReportDetail $detail): string => $detail->label,
            array_filter($outcome->report->details, static fn(FileReportDetail $detail): bool => $detail->kind === 'tags'),
        )));
    }

    /**
     * A video whose tracks all stay counts them under the reason that wins, and the details
     * name every track under its own reason.
     *
     * @param list<TrackLeftReason> $reasons
     * @param list<string> $labels
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('leftTracks')]
    public function testAVideoLeftAsItWasCountsItsTracks(array $reasons, string $summary, array $labels): void
    {
        $this->taskRunOptions->initialize(['cleaning_languages' => ['en']]);
        $this->runOptions->method('getFileSource')->willReturn(FileSource::DISK);
        $this->mkvMergeProvider->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->subtitleTrackProvider->method('getTrackCollection')->willReturn(Result::successWithObject($this->singleTrackCollection()));
        $this->subtitleTrackProvider->method('hasTracks')->willReturn(true);
        $left = [];
        foreach ($reasons as $id => $reason) {
            $left[] = ['track' => new SubtitleTrackSummary($id + 2, 'eng', 'srt'), 'reason' => $reason];
        }
        $this->subtitlesWorkflow->method('extractCleanEmbed')->willReturn(Result::successWithObject(SubtitleConversionOutcome::unchanged($left)));

        $outcome = $this->newProcessor()->processItem($this->taskRunFile('/private/input.mkv'))->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertNotNull($outcome->report);
        self::assertSame($summary, $outcome->report->summary);
        self::assertSame($labels, array_values(array_map(
            static fn(FileReportDetail $detail): string => $detail->label,
            array_filter($outcome->report->details, static fn(FileReportDetail $detail): bool => $detail->kind === 'tags'),
        )));
    }
}
