<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Utils\QueryPathFilter;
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
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\Plans\VideoSubtitlePlan;
use App\Tasks\SubtitleApply\VideoSubtitlePlanAdmission;
use App\Tasks\User\Subtitles\ConvertVttToSrt;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\BuildsHardLinkGuard;
use Tests\Support\Subtitles\VideoSubtitlePlanAdmissionFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Direct unit tests for the per-file decision method processItem().
 *
 * Every case feeds a TaskRunFile plus mocked processors and asserts BOTH the exact
 * conversion the task hands to the workflow ('vtt' -> 'srt') and the Result subtype it
 * returns. Nothing touches the filesystem: the workflow and providers are mocked.
 */
final class ConvertVttToSrtTest extends TestCase
{
    use BuildsHardLinkGuard;
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    use CreatesTemporaryDirectories;
    use \Tests\Support\Tasks\ProvidesDeniedMutationClaim;
    use \Tests\Support\Tasks\ProvidesTaskFileInstaller;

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

    /** Conversion preserves the library during a dry run and delegates backups and installation to FileTransfer. */
    #[\PHPUnit\Framework\Attributes\DataProvider('vttTransfers')]
    public function testVttWorkflowUsesTheTransferEngine(string $mode): void
    {
        $dir = $this->createTemporaryDirectory('vtt-transfer');
        $source = $dir . '/Movie.mkv';
        $destination = $dir . '/Movie [converted].mkv';
        $output = $dir . '/output.mkv';
        $extracted = $dir . '/track.vtt';
        $trashDir = $dir . '/trash';
        mkdir($trashDir);
        file_put_contents($source, 'video');
        if ($mode === 'collision') {
            file_put_contents($destination, 'other');
        }
        $options = \Tests\Support\RunOptionsFactory::with(['dry_run' => $mode === 'dry']);
        $this->config->method('runOptions')->willReturn($options);
        $this->taskRunOptions->initialize(['clean_subtitle_text' => false]);
        $transfer = match ($mode) {
            'cross-device' => \Tests\Support\FileTransferFactory::crossDevice(),
            'stream-failure' => \Tests\Support\FileTransferFactory::crossDevice(true),
            'read-only' => \Tests\Support\FileTransferFactory::readOnlyUnder($trashDir),
            default => \Tests\Support\FileTransferFactory::sameDevice(),
        };
        $track = new SubtitleTrack();
        $track->setId(3);
        $track->setExtension('vtt');
        $track->setLanguage('eng');
        $track->setSubtitleFile(new \App\MediaProcessing\Subtitles\SubtitleFile($extracted, new \App\MediaProcessing\Subtitles\SubtitleCleanerFileData()));
        $tracks = new SubtitleTrackCollection([$track]);
        $this->primeMkvTracks($tracks);
        $this->trackProvider->method('hasTracks')->willReturn(true);
        $extractor = self::createStub(\App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingMkvMerge::class);
        $extractor->method('extractSubtitles')->willReturnCallback(static function () use ($extracted): Result {
            file_put_contents($extracted, 'WEBVTT cue');
            return Result::success();
        });
        $converter = self::createStub(\App\MediaProcessing\Subtitles\Conversion\SubtitleConverter::class);
        $converter->method('convertSubtitle')->willReturnCallback(static function () use ($dir): Result {
            file_put_contents($dir . '/track.srt', 'SRT cue');
            return Result::success();
        });
        $rewriter = self::createStub(\App\MediaProcessing\Subtitles\Embedding\EmbeddedTrackRewriter::class);
        $rewriter->method('supports')->willReturn(true);
        $rewrites = 0;
        $rewriter->method('rewrite')->willReturnCallback(static function () use ($output, &$rewrites): Result {
            $rewrites++;
            file_put_contents($output, "\x1A\x45\xDF\xA3converted");
            return Result::successWithString($output);
        });
        $trash = self::createStub(\App\Library\Cleanup\TrashPathProvider::class);
        $trash->method('getTrashVariantFile')->willReturnCallback(static fn(string $video, string $subtitle, string $role): Result => Result::successWithString($trashDir . '/' . $role));
        $logger = self::createStub(LoggerInterface::class);
        $workflow = new SubtitlesWorkflow(
            $options,
            $logger,
            new ResultHandler($logger),
            self::createStub(SubtitleHelper::class),
            $extractor,
            self::createStub(\App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingFfmpeg::class),
            $rewriter,
            self::createStub(\App\MediaProcessing\Subtitles\Analysis\AssSubtitleAnalyzer::class),
            $converter,
            self::createStub(\App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner::class),
            self::createStub(\App\MediaProcessing\Subtitles\Trimming\SubtitleTrimmer::class),
            $this->taskFileInstaller($destination, $trashDir . '/Movie.mkv', $options, $transfer, new \Tests\Support\LedgeredOutputTempPaths($output)),
            $trash,
            $this->guardedTransfer($dir, $transfer),
            new LanguageMatcher(new LanguageUtils()),
            $this->unlinkedFileGuard(),
        );
        $file = new TaskRunFile($source);
        $result = $this->task(workflow: $workflow)->processItem($file);
        $success = in_array($mode, ['same-device', 'cross-device'], true);
        $dry = $mode === 'dry';
        $backedUp = $success || $mode === 'collision';
        $outcome = $result->isSuccess() ? $result->getValue() : null;

        self::assertSame([
            $success || $dry, !$success && !$dry, $success, $dry,
            $success ? null : 'video', $success ? "\x1A\x45\xDF\xA3converted" : ($mode === 'collision' ? 'other' : null),
            $backedUp ? 'WEBVTT cue' : null, $backedUp ? 'SRT cue' : null,
            $success ? 'video' : null, $backedUp ? 1 : 0, $success ? $destination : null,
        ], [
            $result->isSuccess(), $result->isCommandFailure(), $outcome === null ? false : $outcome->changed, $outcome === null ? false : $outcome->wouldChange,
            is_file($source) ? file_get_contents($source) : null, is_file($destination) ? file_get_contents($destination) : null,
            is_file($trashDir . '/ORIGINAL') ? file_get_contents($trashDir . '/ORIGINAL') : null,
            is_file($trashDir . '/CONVERTED') ? file_get_contents($trashDir . '/CONVERTED') : null,
            is_file($trashDir . '/Movie.mkv') ? file_get_contents($trashDir . '/Movie.mkv') : null, $rewrites, $file->getReplacement()?->installedPath,
        ]);
    }

    /** @return array<string, array{string}> */
    public static function vttTransfers(): array
    {
        return ['same-device' => ['same-device'], 'cross-device' => ['cross-device'], 'stream failure' => ['stream-failure'],
            'read-only trash' => ['read-only'], 'collision' => ['collision'], 'dry' => ['dry']];
    }

    /** Discovery honors VTT identity, language, live rows and the path scope together. */
    public function testSearchQuerySelectsOnlyMatchingLiveVttFiles(): void
    {
        $this->taskRunOptions->initialize(['languages' => ['fr']]);
        $this->config->method('runOptions')->willReturn(\Tests\Support\RunOptionsFactory::with(['directories' => ['/library/Show']]));
        $db = new \SQLite3($this->createTemporaryDirectory('vtt-query') . '/query.db');
        try {
            $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT, deleted_at TEXT); CREATE INDEX idx_media_files_path_range ON media_files(file_path) WHERE deleted_at IS NULL; CREATE TABLE mediainfo_text_tracks (media_file_id INTEGER, codec_id TEXT, format TEXT, language TEXT, language_normalized TEXT)');
            $db->exec(<<<SQL
                INSERT INTO media_files VALUES
                (1, '/library/Show/A.mkv', NULL), (2, '/library/Show/B.mp4', NULL),
                (3, '/library/Show/C.mkv', NULL), (4, '/library/Show/D.mkv', NULL),
                (5, '/library/Show/E.mkv', 'deleted'), (6, '/library/Other/F.mkv', NULL);
                INSERT INTO mediainfo_text_tracks VALUES
                (1, 'S_TEXT/WEBVTT', '', 'fre', 'FR'), (1, 'S_WEBVTT', '', 'fr', 'FR'),
                (2, '', 'webvtt', 'fr', 'FR'), (3, 'S_TEXT/WEBVTT', '', 'eng', 'EN'),
                (4, 'S_TEXT/UTF8', 'SRT', 'fr', 'FR'), (5, 'S_WEBVTT', '', 'fr', 'FR'),
                (6, 'D_WEBVTT/SUBTITLES', '', 'fr', 'FR');
                SQL);
            $query = $this->task(liveFileQuery: new LiveFileQuery($this->config->runOptions(), new QueryPathFilter()))->getSearchQuery();
            if ($query === null) {
                self::fail('Discovery returns no query.');
            }
            $stmt = $db->prepare($query->sql);
            if ($stmt === false) {
                \Tests\Support\FileTransferFactory::silentLogger()->error($db->lastErrorMsg());
                self::fail($db->lastErrorMsg());
            }
            foreach ($query->bindings as $key => [$value, $type]) {
                $stmt->bindValue($key, $value, $type);
            }
            $rows = $stmt->execute();
            if ($rows === false) {
                self::fail($db->lastErrorMsg());
            }
            $paths = [];
            while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
                $paths[] = $row['file_path'];
            }

            self::assertSame(['/library/Show/A.mkv', '/library/Show/B.mp4'], $paths);
        } finally {
            $db->close();
        }
    }

    /** A claim held by another run prevents conversion and preserves the video bytes. */
    public function testAnotherRunsClaimStopsSubtitleConversion(): void
    {
        $path = $this->createTemporaryDirectory('vtt-locked') . '/Movie.mkv';
        file_put_contents($path, 'video');
        $this->primeMkvTracks($this->collectionWithOneTrack());
        $this->trackProvider->method('hasTracks')->willReturn(true);
        $calls = 0;
        $this->workflow->method('extractConvertCleanEmbed')->willReturnCallback(function () use (&$calls): Result {
            $calls++;
            return $this->converted();
        });
        $task = $this->task();
        $file = new TaskRunFile($path);
        $this->denyMutation($task, $file);
        $result = $task->processItem($file);

        self::assertSame([true, 0, 'video'], [$result->isRuntimeFailure(), $calls, file_get_contents($path)]);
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

    private function task(?VideoSubtitlePlanAdmission $admission = null, ?LiveFileQuery $liveFileQuery = null, ?SubtitlesWorkflow $workflow = null): ConvertVttToSrt
    {
        return new ConvertVttToSrt(
            $this->config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $workflow ?? $this->workflow,
            $this->trackProvider,
            $this->mkvMerge,
            self::createStub(SubtitleHelper::class),
            $this->containerTracks,
            $liveFileQuery ?? LiveFileQueryFactory::create(),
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
        $track->setExtension('vtt');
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
        $definition = (new TaskRegistry())->get(TaskKeys::of(ConvertVttToSrt::class));

        self::assertNotNull($definition);
        self::assertSame('Convert Embedded VTT to SRT', $definition->getLabel());
        self::assertSame(ContainerFormat::EXTENSIONS, $definition->getDefaultOptions()['include_extensions']);
        self::assertSame(VideoSubtitlePlan::class, $definition->getPlanClass());
        self::assertFalse($definition->requiresPlan());
    }

    /** @return Result<SubtitleConversionOutcome> */
    private function converted(): Result
    {
        return Result::successWithObject(SubtitleConversionOutcome::embedded(
            [new SubtitleTrackSummary(3, 'eng', 'vtt', 'Signs'), new SubtitleTrackSummary(5, 'en', 'vtt')],
            [],
            '/library/.tmp/Movie.abcd1234.mkv',
        ), 'converted');
    }

    private function collectionWithOneTrack(): SubtitleTrackCollection
    {
        $track = new SubtitleTrack();
        $track->setExtension('vtt');
        $track->setLanguage('eng');
        return new SubtitleTrackCollection([$track]);
    }

    /** Wire the MKV branch so getTrackCollection yields the given collection. */
    private function primeMkvTracks(SubtitleTrackCollection $tracks): void
    {
        $this->mkvMerge->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->trackProvider->method('getTrackCollection')
            ->willReturn(Result::successWithObject($tracks));
    }

    public function testMkvTrackFailureIsADependencyFailure(): void
    {
        $this->mkvMerge->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->trackProvider->method('getTrackCollection')
            ->willReturn(Result::commandFailure('boom'));

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isFailure());
        self::assertSame(
            ['Could not read the subtitle tracks', 'boom'],
            [FileReport::failure($result)->summary, FileReport::failure($result)->details[0]->text ?? ''],
        );
    }

    public function testNonMkvMediaInfoFailureIsADependencyFailure(): void
    {
        $this->containerTracks->method('read')->willReturn(Result::commandFailure('nope'));

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mp4'));

        self::assertTrue($result->isFailure());
        self::assertSame(
            ['Could not read the subtitle tracks', 'nope'],
            [FileReport::failure($result)->summary, FileReport::failure($result)->details[0]->text ?? ''],
        );
    }

    /** No tracks at all is a REAL no-op, not a dry-run no-op. */
    public function testEmptyTracksIsARealNoOp(): void
    {
        $this->primeMkvTracks(new SubtitleTrackCollection([]));

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertSame('No subtitle track', $this->unchangedSummary($result));
    }

    /** Non-MKV goes through the container track reader, then the same empty-track no-op. */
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

    /** hasTracks(false) short-circuits to a real no-op. And the filter asks for vtt. */
    public function testNoMatchingVttTracksIsARealNoOpAndFiltersOnVtt(): void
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

        self::assertSame('No English or Middle English VTT subtitle', $this->unchangedSummary($result));
        self::assertIsArray($capturedFilters);
        self::assertSame(['vtt'], $capturedFilters['ext']);
        self::assertSame(['en', 'enm'], $capturedFilters['language']);
    }

    /**
     * A run the query selected still leaves a video whose Tracks options keep no VTT track,
     * so its SRT tracks are never cleaned without a conversion beside them.
     */
    public function testAQueryRunLeavesAVideoWithNoVttTrackToConvert(): void
    {
        $this->config->method('runOptions')->willReturn(\Tests\Support\RunOptionsFactory::with(['directories' => ['/library']]));
        $this->primeMkvTracks($this->collectionWithOneTrack());
        $this->trackProvider->method('hasTracks')->willReturn(false);
        $calls = 0;
        $this->workflow->method('extractConvertCleanEmbed')->willReturnCallback(function () use (&$calls): Result {
            $calls++;
            return $this->converted();
        });

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertSame(['No English or Middle English VTT subtitle', 0], [$this->unchangedSummary($result), $calls]);
    }

    /**
     * A video with two English SRT tracks and no VTT track, as task 847 found one: Clean Subtitles
     * After Conversion reads the SRT tracks only to clean them beside a conversion, so with nothing
     * to convert its notes say Tabularr did not pick them and why, as the result says nothing
     * changed.
     */
    public function testNotesOfAVideoWithNoVttTrackSayItsSrtTracksWaitForAConversion(): void
    {
        $this->taskRunOptions->initialize(['clean_subtitle_text' => true]);
        $tracks = [];
        foreach ([2, 3] as $order) {
            $track = new SubtitleTrack();
            $track->setId($order);
            $track->setStreamOrder($order);
            $track->setExtension('srt');
            $track->setLanguage('en-GB');
            $tracks[] = $track;
        }
        $this->primeMkvTracks(new SubtitleTrackCollection($tracks));
        $this->trackProvider->method('hasTracks')->willReturn(false);

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertSame('No English or Middle English VTT subtitle', $this->unchangedSummary($result));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertNotNull($outcome->report);
        self::assertSame([
            'Tabularr did not pick subtitle 1 (English, SRT), because the video has no English or Middle English VTT subtitle to convert, and Tabularr cleans the other subtitles only beside a conversion.',
            'Tabularr did not pick subtitle 2 (English, SRT), because the video has no English or Middle English VTT subtitle to convert, and Tabularr cleans the other subtitles only beside a conversion.',
        ], array_map(static fn($detail): string => $detail->text, $outcome->report->details));
    }

    /** The happy path converts vtt -> srt and returns a changed outcome. */
    public function testConvertsVttToSrtAndReturnsChangedOutcome(): void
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
        self::assertSame('vtt', $capturedFrom);
        self::assertSame('srt', $capturedTo);

        // One tag per converted track, with its title on hover.
        self::assertNotNull($outcome->report);
        self::assertSame('Converted 2 VTT subtitles to SRT', $outcome->report->summary);
        self::assertCount(2, $outcome->report->details);
        self::assertSame(FileReportDetail::TEXT, $outcome->report->details[1]->kind);
        self::assertStringContainsString('Tabularr picked subtitle 1 (English, VTT)', $outcome->report->details[1]->text);
        $tags = $outcome->report->details[0];
        self::assertSame(FileReportDetail::TAGS, $tags->kind);
        self::assertSame('Converted', $tags->label);
        self::assertSame([
            ['text' => 'Track 3, eng, VTT', 'title' => 'Signs'],
            ['text' => 'Track 5, en, VTT', 'title' => ''],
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
            SubtitleConversionOutcome::dryRun([new SubtitleTrackSummary(3, 'eng', 'vtt')], []),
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
        self::assertSame('Would convert 1 VTT subtitle to SRT', $outcome->report->summary);
        self::assertSame('Would convert', $outcome->report->details[0]->label);
        self::assertSame([['text' => 'Track 3, eng, VTT', 'title' => '']], $outcome->report->details[0]->items);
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

    /** A workflow hard-failure becomes a commandFailure, not a no-op. */
    public function testWorkflowFailureIsACommandFailure(): void
    {
        $this->primeMkvTracks($this->collectionWithOneTrack());
        $this->trackProvider->method('hasTracks')->willReturn(true);
        $this->workflow->method('extractConvertCleanEmbed')
            ->willReturn(Result::commandFailure('ffmpeg died'));

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isFailure());
        self::assertSame(ResultStatus::Failure, $result->getStatus());
        self::assertSame('Could not convert the subtitles', FileReport::failure($result)->summary);
    }

    /** A video the workflow left as it was says why, and keeps the workflow's log line. */
    public function testAnUnchangedVideoSaysWhy(): void
    {
        $this->primeMkvTracks($this->collectionWithOneTrack());
        $this->trackProvider->method('hasTracks')->willReturn(true);
        $this->workflow->method('extractConvertCleanEmbed')->willReturn(Result::successWithObject(
            SubtitleConversionOutcome::unchanged([['track' => new SubtitleTrackSummary(4, 'eng', 'srt'), 'reason' => TrackLeftReason::AlreadyClean]]),
            'nothing',
        ));

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertSame('1 subtitle is already clean', $this->unchangedSummary($result));
        self::assertSame('nothing', $result->getMessage());
    }

    /**
     * Clean Subtitles reads the video's ASS tracks too, and names a styled one it does not
     * change as styled. The reason names the ASS track, not a VTT track left unconverted.
     */
    public function testAStyledAssTrackCleaningLeavesSaysItIsStyled(): void
    {
        $this->primeMkvTracks($this->collectionWithOneTrack());
        $this->trackProvider->method('hasTracks')->willReturn(true);
        $this->workflow->method('extractConvertCleanEmbed')->willReturnOnConsecutiveCalls(
            Result::successWithObject(SubtitleConversionOutcome::unchanged([['track' => new SubtitleTrackSummary(4, 'eng', 'ass'), 'reason' => TrackLeftReason::Styled]]), 'nothing'),
            Result::successWithObject(SubtitleConversionOutcome::unchanged([
                ['track' => new SubtitleTrackSummary(4, 'eng', 'ass'), 'reason' => TrackLeftReason::Styled],
                ['track' => new SubtitleTrackSummary(5, 'fre', 'ass'), 'reason' => TrackLeftReason::Styled],
            ]), 'nothing'),
        );

        self::assertSame('1 ASS subtitle is styled', $this->unchangedSummary($this->task()->processItem(new TaskRunFile('/library/Movie.mkv'))));
        self::assertSame('2 ASS subtitles are styled', $this->unchangedSummary($this->task()->processItem(new TaskRunFile('/library/Movie.mkv'))));
    }

    /** A custom languages option flows into the per-file filter. */
    public function testCustomLanguagesOptionReachesTheFilter(): void
    {
        $this->runOnTheFilesystem();
        $this->taskRunOptions->initialize(['languages' => ['fre', 'fr']]);
        $this->primeMkvTracks($this->collectionWithOneTrack());

        $capturedFilters = null;
        $this->trackProvider->method('hasTracks')
            ->willReturnCallback(function ($tracks, $filters) use (&$capturedFilters): bool {
                $capturedFilters = $filters;
                return false;
            });

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertSame('No French VTT subtitle', $this->unchangedSummary($result));
        self::assertIsArray($capturedFilters);
        self::assertSame(['fre', 'fr'], $capturedFilters['language']);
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
}
