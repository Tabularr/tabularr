<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Subtitles\TrimSubtitlesToVideoDuration;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Direct unit tests for TrimSubtitlesToVideoDuration::processItem().
 *
 * Asserts the per-file filter (languages + srt/ass formats), the video-duration parse
 * that the trim needs, and the Result subtype for each branch. The duration the task
 * computes from the mkvmerge JSON is captured off the workflow and asserted exactly.
 */
final class TrimSubtitlesToVideoDurationTest extends TestCase
{
    use \Tests\Support\Tasks\RunsTaskSearchQuery;

    private const string QUERY_FIXTURE = <<<SQL
        CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT, deleted_at TEXT);
        CREATE INDEX idx_media_files_path_range ON media_files(file_path) WHERE deleted_at IS NULL;
        CREATE TABLE mediainfo_text_tracks (media_file_id INTEGER, codec_id TEXT, format TEXT, language TEXT, language_normalized TEXT);
        INSERT INTO media_files VALUES
        (1, '/library/Show/A.mkv', NULL), (2, '/library/Show/B.mkv', NULL), (3, '/library/Show/C.mkv', NULL),
        (4, '/library/Show/D.mkv', NULL), (5, '/library/Show/E.mkv', NULL), (6, '/library/Show/F.mkv', NULL),
        (7, '/library/Show/G.mkv', NULL), (8, '/library/Show/H.mkv', 'deleted'), (9, '/library/Other/I.mkv', NULL),
        (10, '/library/Show/J.mkv', NULL);
        INSERT INTO mediainfo_text_tracks VALUES
        (1, 'S_TEXT/UTF8', 'UTF-8', 'en', 'EN'),
        (2, 'S_TEXT/ASS', 'ASS', 'en-US', 'EN'),
        (3, 'S_HDMV/PGS', 'PGS', 'en', 'EN'),
        (4, 'S_TEXT/UTF8', 'UTF-8', 'fr', 'FR'),
        (5, 'S_TEXT/UTF8', 'UTF-8', 'fr', 'FR'), (5, 'S_HDMV/PGS', 'PGS', 'en', 'EN'),
        (6, NULL, 'SubRip', 'en', 'EN'),
        (7, 's_text/ssa', 'SSA', 'en', 'EN'),
        (8, 'S_TEXT/UTF8', 'UTF-8', 'en', 'EN'),
        (9, 'S_TEXT/UTF8', 'UTF-8', 'en', 'EN'),
        (10, 'S_TEXT/WEBVTT', 'WebVTT', 'en', 'EN');
        SQL;
    private Config&Stub $config;
    private SubtitlesWorkflow&Stub $workflow;
    private SubtitleTrackProvider&Stub $trackProvider;
    private MkvMergeProvider&Stub $mkvMerge;
    private TaskRunOptions $taskRunOptions;

    protected function setUp(): void
    {
        $this->config = self::createStub(Config::class);
        $this->workflow = self::createStub(SubtitlesWorkflow::class);
        $this->trackProvider = self::createStub(SubtitleTrackProvider::class);
        $this->mkvMerge = self::createStub(MkvMergeProvider::class);
        $this->taskRunOptions = new TaskRunOptions();
    }

    /** The run finds its files with the task's own query rather than opening every video. */
    public function testTheTaskFindsItsFilesWithItsOwnQuery(): void
    {
        self::assertSame(\App\Tasks\Batch\Models\SearchMode::QUERY, $this->task()->getDefaultSearchMode());
    }

    /**
     * Discovery keeps a live file under the folders with one track in both a language and a
     * format to trim, and a track with no stored codec id keeps its file for mkvmerge to read.
     *
     * @param array<string, list<string>> $options
     * @param list<string> $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('queryCases')]
    public function testTheQueryKeepsTheFilesWithATrackToTrim(array $options, array $expected): void
    {
        $this->taskRunOptions->initialize($options);
        $this->config->method('runOptions')->willReturn(\Tests\Support\RunOptionsFactory::with(['directories' => ['/library/Show']]));

        self::assertSame($expected, self::searchQueryPaths($this->task()->getSearchQuery(), self::QUERY_FIXTURE));
    }

    /** @return iterable<string, array{array<string, list<string>>, list<string>}> */
    public static function queryCases(): iterable
    {
        yield 'defaults' => [[], ['/library/Show/A.mkv', '/library/Show/B.mkv', '/library/Show/F.mkv', '/library/Show/G.mkv']];
        yield 'another format' => [['subtitle_formats' => ['vtt']], ['/library/Show/F.mkv', '/library/Show/J.mkv']];
        yield 'another language' => [['languages' => ['fr']], ['/library/Show/D.mkv', '/library/Show/E.mkv']];
        yield 'a regional tag' => [['languages' => ['en-US']], ['/library/Show/B.mkv']];
        yield 'an image format' => [['subtitle_formats' => ['sup']], ['/library/Show/C.mkv', '/library/Show/E.mkv', '/library/Show/F.mkv']];
        yield 'a format no codec has' => [['subtitle_formats' => ['smi']], []];
    }

    private function task(?SubtitleHelper $helper = null): TrimSubtitlesToVideoDuration
    {
        return new TrimSubtitlesToVideoDuration(
            $this->config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->workflow,
            $this->trackProvider,
            $this->mkvMerge,
            $helper ?? self::createStub(SubtitleHelper::class),
            $this->taskRunOptions,
            new LanguageUtils(),
            new \App\Tasks\TrackSelection\SubtitleTrackSelectionFactory($this->taskRunOptions, new \App\Tasks\TrackSelection\TrackSelector(new \App\Tasks\TrackEdit\TrackRoleDetector(), new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils()), new \App\Core\Utils\LanguageUtils())),
            new \App\Core\Utils\LanguageMatcher(new LanguageUtils()),
            new \App\Tasks\Facts\LiveFileQuery($this->config->runOptions(), new \App\MediaProcessing\Pipeline\Utils\QueryPathFilter()),
        );
    }

    private function collectionWithOneTrack(): SubtitleTrackCollection
    {
        $track = new SubtitleTrack();
        $track->setExtension('srt');
        $track->setLanguage('eng');
        return new SubtitleTrackCollection([$track]);
    }

    /**
 * A video track whose duration property is 2 hours in nanoseconds.
 *
 * @return array{tracks: list<array{type: string, id: int, properties: array<string, int|string>}>}
 */
    private function dataWith2hVideo(): array
    {
        return ['tracks' => [
            ['type' => 'video', 'id' => 0, 'properties' => ['duration' => 7_200_000_000_000]],
        ]];
    }

    /** @param array<string, mixed> $data */
    private function primeTracks(SubtitleTrackCollection $tracks, array $data): void
    {
        $this->mkvMerge->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray($data));
        $this->trackProvider->method('getTrackCollection')
            ->willReturn(Result::successWithObject($tracks));
    }

    /**
 * The delay and the finalize decision must actually reach the workflow.
 * SubtitlesWorkflow is a container singleton one worker reuses for every job it
 * drains, so a missing setFinalize() does not default to anything. It keeps
 * whatever the PREVIOUS task left there, and the previous task
 * ({@see \App\Tasks\User\Fix\RepairDurationMismatch}) deliberately sets it to FALSE. Inheriting
 * that would leave this task's trimmed subtitles staged and never installed, and the
 * run would report a change it did not make. Both lines could be deleted with the
 * suite green until this test existed.
 */
    public function testTheDelayAndTheFinalizeDecisionReachTheWorkflow(): void
    {
        $workflow = $this->createMock(SubtitlesWorkflow::class);
        $workflow->expects($this->once())->method('extractTrimEmbed')->with(self::anything(), self::anything(), 7200.0, self::anything(), self::anything(), true)->willReturn(Result::successWithObject(new \App\MediaProcessing\Subtitles\Trimming\SubtitleTrimOutcome([new \App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary(2, 'eng', 'srt')], embeddedFile: '/temp/trimmed.mkv')));

        $masterOptions = self::createStub(RunOptions::class);
        $masterOptions->method('getDelaySeconds')->willReturn(7);
        $this->config->method('runOptions')->willReturn($masterOptions);

        $this->primeTracks($this->collectionWithOneTrack(), $this->dataWith2hVideo());
        $this->trackProvider->method('hasTracks')->willReturn(true);

        $task = new TrimSubtitlesToVideoDuration(
            $this->config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $workflow,
            $this->trackProvider,
            $this->mkvMerge,
            self::createStub(SubtitleHelper::class),
            $this->taskRunOptions,
            new LanguageUtils(),
            new \App\Tasks\TrackSelection\SubtitleTrackSelectionFactory($this->taskRunOptions, new \App\Tasks\TrackSelection\TrackSelector(new \App\Tasks\TrackEdit\TrackRoleDetector(), new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils()), new \App\Core\Utils\LanguageUtils())),
            new \App\Core\Utils\LanguageMatcher(new LanguageUtils()),
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
        );

        self::assertTrue($task->processItem(new TaskRunFile('/library/Movie.mkv'))->isSuccess());
    }

    /** mkvmerge re-embeds the trimmed tracks, so an MP4 is skipped before it is probed. */
    public function testAnMp4IsSkippedBeforeItIsProbed(): void
    {
        $workflow = $this->createMock(SubtitlesWorkflow::class);
        $workflow->expects($this->never())->method('extractTrimEmbed');
        $mkvMerge = $this->createMock(MkvMergeProvider::class);
        $mkvMerge->expects($this->never())->method('getMetadataResult');
        $this->workflow = $workflow;
        $this->mkvMerge = $mkvMerge;

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mp4'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertStringContainsString('MKV files only', $result->getMessage());
    }

    public function testTrackFailureIsAParsingFailure(): void
    {
        $this->mkvMerge->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->trackProvider->method('getTrackCollection')
            ->willReturn(Result::commandFailure('boom'));

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isFailure());
        self::assertSame('Could not read the subtitle tracks', $result->getMessage());
    }

    public function testEmptyTracksIsARealNoOp(): void
    {
        $this->primeTracks(new SubtitleTrackCollection([]), ['tracks' => []]);

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess());
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertFalse($result->getValue()->changed);
        self::assertFalse($result->getValue()->wouldChange);
        self::assertFalse($result->isDryRunNoOp());
        self::assertSame('No subtitle track', $result->getMessage());
    }

    /** No matching srt/ass track is a real no-op; the filter carries both defaults. */
    public function testNoMatchingTracksIsARealNoOpAndFiltersOnSrtAndAss(): void
    {
        $this->primeTracks($this->collectionWithOneTrack(), $this->dataWith2hVideo());

        $capturedFilters = null;
        $this->trackProvider->method('hasTracks')
            ->willReturnCallback(function ($tracks, $filters) use (&$capturedFilters): bool {
                $capturedFilters = $filters;
                return false;
            });

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess());
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertFalse($result->getValue()->changed);
        self::assertFalse($result->getValue()->wouldChange);
        self::assertFalse($result->isDryRunNoOp());
        self::assertIsArray($capturedFilters);
        self::assertSame(['en', 'enm'], $capturedFilters['language']);
        self::assertSame(['srt', 'ass'], $capturedFilters['ext']);
    }

    /** With matching tracks but no readable duration, the task fails on metadata. */
    public function testMissingVideoDurationIsAnInvalidMetadataFailure(): void
    {
        // Tracks match, but the JSON carries no video track / container duration.
        $this->primeTracks($this->collectionWithOneTrack(), ['tracks' => []]);
        $this->trackProvider->method('hasTracks')->willReturn(true);

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isFailure());
        self::assertSame("Could not read the video's duration", $result->getMessage());
    }

    /** Happy path: the parsed duration is handed to the trim workflow, changed outcome. */
    public function testTrimsWithParsedDurationAndReturnsChangedOutcome(): void
    {
        $this->primeTracks($this->collectionWithOneTrack(), $this->dataWith2hVideo());
        $this->trackProvider->method('hasTracks')->willReturn(true);

        $capturedDuration = null;
        $this->workflow->method('extractTrimEmbed')
            ->willReturnCallback(function ($item, $tracks, $duration) use (&$capturedDuration): Result {
                $capturedDuration = $duration;
                return Result::successWithObject(new \App\MediaProcessing\Subtitles\Trimming\SubtitleTrimOutcome([new \App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary(2, 'eng', 'srt')], embeddedFile: '/temp/trimmed.mkv'));
            });

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertSame(7200.0, $capturedDuration);
    }

    public function testWorkflowFailureIsACommandFailure(): void
    {
        $this->primeTracks($this->collectionWithOneTrack(), $this->dataWith2hVideo());
        $this->trackProvider->method('hasTracks')->willReturn(true);
        $this->workflow->method('extractTrimEmbed')->willReturn(Result::commandFailure('trim died'));

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isFailure());
        self::assertSame('Could not trim the subtitles', $result->getMessage());
    }

    /** A workflow no-op stays a real no-op carrying the workflow's own message. */
    public function testWorkflowNoOpStaysARealNoOp(): void
    {
        $this->primeTracks($this->collectionWithOneTrack(), $this->dataWith2hVideo());
        $this->trackProvider->method('hasTracks')->willReturn(true);
        $this->workflow->method('extractTrimEmbed')->willReturn(Result::successWithObject(new \App\MediaProcessing\Subtitles\Trimming\SubtitleTrimOutcome(withinDuration: [new \App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary(2, 'eng', 'srt')]), 'nothing to trim'));

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess());
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertFalse($result->getValue()->changed);
        self::assertFalse($result->getValue()->wouldChange);
        self::assertFalse($result->isDryRunNoOp());
        self::assertSame('nothing to trim', $result->getMessage());
    }

    public function testCustomFormatOptionReachesTheFilter(): void
    {
        $this->taskRunOptions->initialize(['subtitle_formats' => ['srt']]);
        $this->primeTracks($this->collectionWithOneTrack(), $this->dataWith2hVideo());

        $capturedFilters = null;
        $this->trackProvider->method('hasTracks')
            ->willReturnCallback(function ($tracks, $filters) use (&$capturedFilters): bool {
                $capturedFilters = $filters;
                return false;
            });

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess());
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertFalse($result->getValue()->changed);
        self::assertFalse($result->getValue()->wouldChange);
        self::assertIsArray($capturedFilters);
        self::assertSame(['srt'], $capturedFilters['ext']);
    }

    /** The trim itself uses the run's languages and formats, not the workflow's own defaults. */
    public function testTheLanguageAndFormatOptionsReachTheTrim(): void
    {
        $this->taskRunOptions->initialize(['languages' => ['fr', 'fre'], 'subtitle_formats' => ['ass']]);
        $this->primeTracks($this->collectionWithOneTrack(), $this->dataWith2hVideo());
        $this->trackProvider->method('hasTracks')->willReturn(true);

        $captured = null;
        $this->workflow->method('extractTrimEmbed')
            ->willReturnCallback(function ($item, $tracks, $duration, array $exts = [], array $langs = []) use (&$captured): Result {
                $captured = ['exts' => $exts, 'langs' => $langs];
                return Result::successWithObject(new \App\MediaProcessing\Subtitles\Trimming\SubtitleTrimOutcome([new \App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary(2, 'eng', 'srt')], embeddedFile: '/temp/trimmed.mkv'));
            });

        self::assertTrue($this->task()->processItem(new TaskRunFile('/library/Movie.mkv'))->isSuccess());
        self::assertSame(['exts' => ['ass'], 'langs' => ['fr', 'fre']], $captured);
    }
    /** @return iterable<string, array{array<string, mixed>, float}> */
    public static function durationMetadata(): iterable
    {
        $container = ['properties' => ['duration' => 42_250_000_000]];
        yield 'tag before both fallbacks' => [['tracks' => [['type' => 'video', 'properties' => ['tag_duration' => '01:02:03.123456789', 'duration' => 99_000_000_000]]], 'container' => $container], 3723.123456789];
        yield 'audio tag does not set video duration' => [['tracks' => [['type' => 'audio', 'properties' => ['tag_duration' => '09:00:00.000000000']], ['type' => 'video', 'properties' => ['duration' => 12_500_000_000]]], 'container' => $container], 12.5];
        yield 'container without track list' => [['container' => $container], 42.25];
        yield 'video without properties' => [['tracks' => [['type' => 'video']], 'container' => $container], 42.25];
        yield 'zero duration is available' => [['tracks' => [['type' => 'video', 'properties' => ['duration' => 0]]], 'container' => $container], 0.0];
        foreach (['01:02:03.12345678', 'x01:02:03.123456789', '01:02:03.123456789x', 'invalid'] as $tag) {
            yield 'invalid tag ' . $tag => [['tracks' => [['type' => 'video', 'properties' => ['tag_duration' => $tag, 'duration' => 12_500_000_000]]], 'container' => $container], 12.5];
        }
    }

    /**
     * Video timing uses the accurate tag before the track and container fallbacks.
     * @param array<string, mixed> $data
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('durationMetadata')]
    public function testDurationSelectionReachesTheWorkflow(array $data, float $expected): void
    {
        $this->primeTracks($this->collectionWithOneTrack(), $data);
        $this->trackProvider->method('hasTracks')->willReturn(true);
        $this->workflow = $this->createMock(SubtitlesWorkflow::class);
        $this->workflow->expects(self::once())->method('extractTrimEmbed')
            ->with(self::isInstanceOf(TaskRunFile::class), self::isInstanceOf(SubtitleTrackCollection::class), $expected, ['srt', 'ass'], ['en', 'enm'])
            ->willReturn(Result::successWithObject(new \App\MediaProcessing\Subtitles\Trimming\SubtitleTrimOutcome([new \App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary(2, 'eng', 'srt')], embeddedFile: '/temp/trimmed.mkv')));
        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->changed);
        self::assertFalse($result->getValue()->wouldChange);
        self::assertSame([], $result->getValue()->outputs);
    }

    /** A workflow dry run keeps its subtype and does not become an installed change. */
    public function testWorkflowDryRunIsReturnedWithoutLosingItsSubtype(): void
    {
        $this->primeTracks($this->collectionWithOneTrack(), $this->dataWith2hVideo());
        $this->trackProvider->method('hasTracks')->willReturn(true);
        $dry = Result::successWithObject(new \App\MediaProcessing\Subtitles\Trimming\SubtitleTrimOutcome([new \App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary(2, 'eng', 'srt')], dryRun: true));
        $this->workflow->method('extractTrimEmbed')->willReturn($dry);

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->wouldChange);
        self::assertFalse($result->getValue()->changed);
        self::assertSame('Would trim 1 subtitle to 2:00:00', $result->getValue()->report?->summary);
    }

    /** Cleanup receives the same tracks that the trim workflow processes. */
    public function testCleanupReceivesTheProcessedTracks(): void
    {
        $tracks = $this->collectionWithOneTrack();
        $this->primeTracks($tracks, $this->dataWith2hVideo());
        $this->trackProvider->method('hasTracks')->willReturn(true);
        $this->workflow->method('extractTrimEmbed')->willReturn(Result::successWithObject(new \App\MediaProcessing\Subtitles\Trimming\SubtitleTrimOutcome([new \App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary(2, 'eng', 'srt')], embeddedFile: '/temp/trimmed.mkv')));
        $helper = $this->createMock(SubtitleHelper::class);
        $helper->expects(self::once())->method('deleteTempFiles')->with(self::isInstanceOf(TaskRunFile::class), $tracks);
        $task = $this->task($helper);
        $file = new TaskRunFile('/library/Movie.mkv');
        self::assertTrue($task->processItem($file)->isSuccess());
        $task->processItemCleanup($file);
    }


    /** @return iterable<string, array{string, string, bool, bool, bool, bool, list<array{string, FileReportTagTone}>}> */
    public static function reportPaths(): iterable
    {
        yield 'empty' => ['empty', 'No subtitle track', false, false, false, false, []];
        yield 'filter' => ['filter', 'No English or Middle English SRT or ASS subtitle', false, false, false, false, []];
        yield 'none extracted' => ['miss', 'No English or Middle English SRT or ASS subtitle to trim', false, false, false, false, []];
        yield 'within duration' => ['within', '1 subtitle already ends before the video ends', false, false, false, false, [['Within video duration', FileReportTagTone::Kept]]];
        yield 'empty text' => ['empty-text', '1 subtitle is empty', false, false, false, false, [['Empty', FileReportTagTone::Kept]]];
        yield 'two within duration' => ['within-two', '2 subtitles already end before the video ends', false, false, false, false, [['Within video duration', FileReportTagTone::Kept]]];
        yield 'within duration and empty' => ['mixed', '2 subtitles were left as they were, for 2 different reasons', false, false, false, false, [['Within video duration', FileReportTagTone::Kept], ['Empty', FileReportTagTone::Kept]]];
        yield 'trimmed' => ['changed', 'Trimmed 1 subtitle to 2:00:00', true, false, false, false, [['Trimmed', FileReportTagTone::Changed]]];
        yield 'would trim' => ['dry', 'Would trim 1 subtitle to 2:00:00', false, true, false, false, [['Would trim', FileReportTagTone::Changed]]];
        yield 'not mkv' => ['skip', 'This task trims subtitles in MKV files only. Convert this video to MKV first', false, false, false, true, []];
        yield 'tracks failure' => ['tracks-fail', 'Could not read the subtitle tracks', false, false, true, false, []];
        yield 'duration failure' => ['duration-fail', "Could not read the video's duration", false, false, true, false, []];
        yield 'trim failure' => ['workflow-fail', 'Could not trim the subtitles', false, false, true, false, []];
    }

    /** @param list<array{string, FileReportTagTone}> $tags */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $path, string $summary, bool $changed, bool $dry, bool $failure, bool $skipped, array $tags): void
    {
        $this->mkvMerge->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray($path === 'duration-fail' ? ['tracks' => []] : $this->dataWith2hVideo()));
        $tracks = $path === 'empty' ? new SubtitleTrackCollection() : $this->collectionWithOneTrack();
        $this->trackProvider->method('getTrackCollection')->willReturn($path === 'tracks-fail'
            ? Result::commandFailure('/private/input tool detail') : Result::successWithObject($tracks));
        $this->trackProvider->method('hasTracks')->willReturn($path !== 'filter');
        $track = new \App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary(2, 'eng', 'srt');
        $other = new \App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary(3, 'eng', 'ass');
        $trim = new \App\MediaProcessing\Subtitles\Trimming\SubtitleTrimOutcome(
            trimmed: in_array($path, ['changed', 'dry'], true) ? [$track] : [],
            withinDuration: match ($path) {
                'within', 'mixed' => [$track],
                'within-two' => [$track, $other],
                default => [],
            },
            empty: match ($path) {
                'empty-text' => [$track],
                'mixed' => [$other],
                default => [],
            },
            dryRun: $dry,
        );
        $this->workflow->method('extractTrimEmbed')->willReturn($path === 'workflow-fail'
            ? Result::commandFailure('/private/input tool detail') : Result::successWithObject($trim));
        $result = $this->task()->processItem(new TaskRunFile('/private/input.' . ($skipped ? 'mp4' : 'mkv')));
        $detailsExpected = $path !== 'duration-fail';

        if ($failure) {
            self::assertTrue($result->isFailure());
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString('/private/', $report->summary);
            self::assertStringNotContainsString('tool detail', $report->summary);
            if ($detailsExpected) {
                self::assertStringContainsString('tool detail', $report->details[0]->text);
            }
            return;
        }
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame($skipped ? ItemResolution::Skipped : ItemResolution::Evaluated, $outcome->resolution);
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

}
