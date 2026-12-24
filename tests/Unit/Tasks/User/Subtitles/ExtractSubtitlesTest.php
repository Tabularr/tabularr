<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\TrashCopyRole;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Extraction\ExtractionPublisher;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Dvd\DvdFolder;
use App\MediaProcessing\Subtitles\Extraction\ExtractedSubtitlePathPlanner;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingFfmpeg;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingMkvMerge;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\ContainerTrackFailure;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackFactory;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackFromStreamsFactory;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\SubtitleApply\VideoSubtitlePlanAdmission;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\FileTransferFactory;
use Tests\Support\FlatTrashPathProvider;
use Tests\Support\Subtitles\VideoSubtitlePlanAdmissionFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\TitleTagPolicyFixture;

/**
 * Direct unit tests for ExtractSubtitles::processItem().
 *
 * Asserts the extraction filter (languages + srt/ass formats), the Result subtype for
 * each branch, and the OutputFile the task emits per extracted track. No real files are
 * moved: the happy path uses a subtitle already sitting beside the video (so the rename
 * is skipped), and the failure path points at a nonexistent source (so rename() returns
 * false without creating anything).
 */
final class ExtractSubtitlesTest extends TestCase
{
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    use CreatesTemporaryDirectories;
    use \Tests\Support\Streaming\AnswersSourceProbes;

    /** What ffprobe answers of the video's clock and tracks. */
    private string $probeAnswer = '{"format":{"start_time":"0.000000"},"streams":[{"codec_type":"video","codec_name":"h264"}]}';

    private Config&Stub $config;
    private SubtitleTrackProvider&Stub $trackProvider;
    private MkvMergeProvider&Stub $mkvMerge;
    private SubtitleExtractorUsingMkvMerge&Stub $extractor;
    private ContainerSubtitleTracks $containerTracks;
    private SubtitleExtractorUsingFfmpeg&Stub $ffmpegExtractor;
    private string $trashDirectory = '';
    private MediaFileRepository&Stub $mediaFiles;
    private TaskRunOptions $taskRunOptions;
    private VideoSubtitlePlanAdmission $admission;

    private const string DIR = 'C:' . DIRECTORY_SEPARATOR . 'lib';

    protected function setUp(): void
    {
        $this->config = self::createStub(Config::class);
        $this->trackProvider = self::createStub(SubtitleTrackProvider::class);
        $this->mkvMerge = self::createStub(MkvMergeProvider::class);
        $this->extractor = self::createStub(SubtitleExtractorUsingMkvMerge::class);
        $this->containerTracks = self::createStub(ContainerSubtitleTracks::class);
        $this->ffmpegExtractor = self::createStub(SubtitleExtractorUsingFfmpeg::class);
        $this->mediaFiles = self::createStub(MediaFileRepository::class);
        $this->taskRunOptions = new TaskRunOptions();
        $this->admission = VideoSubtitlePlanAdmissionFactory::withoutPlan();
    }

    private function task(?SubtitleCleaner $cleaner = null, ?SubtitleHelper $helper = null): ExtractSubtitles
    {
        return new ExtractSubtitles(
            $this->config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->trackProvider,
            $this->mkvMerge,
            $this->extractor,
            $helper ?? self::createStub(SubtitleHelper::class),
            $this->taskRunOptions,
            new ExtractedSubtitlePathPlanner(new LanguageUtils(), policy: \Tests\Support\Config\FixedLongNameConfig::policy(), resultHandler: self::createStub(\App\Core\Utils\ResultHandler::class)),
            $cleaner ?? self::createStub(SubtitleCleaner::class),
            $this->admission,
            new LanguageUtils(),
            new \App\Tasks\TrackSelection\SubtitleTrackSelectionFactory($this->taskRunOptions, new \App\Tasks\TrackSelection\TrackSelector(new \App\Tasks\TrackEdit\TrackRoleDetector(), new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils()), new \App\Core\Utils\LanguageUtils())),
            $this->containerTracks,
            $this->ffmpegExtractor,
            $this->publisher(),
            $this->mediaFiles,
            self::sourceProbe($this->probeAnswer),
        );
    }

    /** The publisher over real moves, with the test's trash folder and library. */
    private function publisher(): ExtractionPublisher
    {
        return new ExtractionPublisher(
            $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::sameDevice()),
            self::createStub(ResultHandler::class),
            \Tests\Support\Config\FixedLongNameConfig::policy(),
            new FlatTrashPathProvider(fn(): string => $this->trashDirectory),
        );
    }

    /** A single track whose extracted subtitle file already lives at $subtitlePath. */
    private function trackAt(string $subtitlePath, string $extension = 'srt', bool $forced = false): SubtitleTrack
    {
        $file = self::createStub(SubtitleFile::class);
        $file->method('getRealPath')->willReturn($subtitlePath);

        $track = self::createStub(SubtitleTrack::class);
        $track->method('getSubtitleFile')->willReturn($file);
        $track->method('getId')->willReturn(3);
        $track->method('getExtension')->willReturn($extension);
        $track->method('getLanguage')->willReturn('en');
        $track->method('isForced')->willReturn($forced);
        return $track;
    }

    /**
     * A real MP4 path whose stored MediaInfo lists `$textTracks` and whose ffprobe lists
     * `$subtitleStreams`, read through the real container track reader. The stored record
     * carries the file's size and time, shifted by `$staleBy` seconds.
     *
     * @param list<MediaInfoText> $textTracks
     * @param list<array<string, mixed>> $subtitleStreams
     */
    private function probedAs(array $textTracks, array $subtitleStreams, int $staleBy = 0): string
    {
        $video = $this->createTemporaryDirectory('extract-probed') . DIRECTORY_SEPARATOR . 'Movie.mp4';
        file_put_contents($video, 'mp4');
        $general = new MediaInfoGeneral(sourceMtime: (int) filemtime($video) - $staleBy, sourceSize: (int) filesize($video));
        $mediainfo = self::createStub(MediaInfoService::class);
        $mediainfo->method('getMediaInfo')->willReturn(Result::successWithObject(new MediaInfoRecord(general: $general, textTracks: $textTracks)));
        $ffprobe = self::createStub(FfprobeClient::class);
        $ffprobe->method('subtitleStreams')->willReturn(Result::successWithArray($subtitleStreams));
        $temps = TempPathProviderFactory::under($this->createTemporaryDirectory('tracks'));
        $factory = new SubtitleTrackFromStreamsFactory($temps, self::createStub(LoggerInterface::class), new SubtitleTrackFactory(), new TaskRunFileFactory());
        $this->containerTracks = new ContainerSubtitleTracks($mediainfo, $ffprobe, $factory, self::createStub(ResultHandler::class), new DvdFolder());

        return $video;
    }

    private function primeTracks(SubtitleTrackCollection $tracks): void
    {
        $this->mkvMerge->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->trackProvider->method('getTrackCollection')
            ->willReturn(Result::successWithObject($tracks));
    }

    public function testTrackFailureIsAParsingFailure(): void
    {
        $this->mkvMerge->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->trackProvider->method('getTrackCollection')
            ->willReturn(Result::commandFailure('boom'));

        $result = $this->task()->processItem(new TaskRunFile(self::DIR . DIRECTORY_SEPARATOR . 'Movie.mkv'));

        self::assertTrue($result->isFailure());
        self::assertSame('Could not read the subtitle tracks', $result->getMessage());
    }

    /** Default language and format groups reject tracks outside either group. */
    public function testNoTracksIsARealNoOpAndFiltersOnLanguagesAndFormats(): void
    {
        $french = $this->plannedTrack(self::DIR . '/French.srt', 3, '3', 'fr');
        $image = $this->plannedTrack(self::DIR . '/Image.sup', 4, '4', 'en');
        $image->setExtension('sup');
        $this->primeTracks(new SubtitleTrackCollection([$french, $image]));
        $extractor = $this->createMock(SubtitleExtractorUsingMkvMerge::class);
        $extractor->expects(self::never())->method('extractSubtitles');
        $this->extractor = $extractor;
        $result = $this->task()->processItem(new TaskRunFile(self::DIR . '/Movie.mkv'));
        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue()->changed);
        self::assertFalse($result->getValue()->wouldChange);
        self::assertFalse($result->isDryRunNoOp());
        self::assertSame('No subtitle tracks match the extraction filters.', $result->getMessage());
        self::assertNotNull($result->getValue()->report);
        self::assertStringContainsString('because the run works only on English tracks.', $result->getValue()->report->toLogLine());
        self::assertStringContainsString('because the run works only on SRT or ASS tracks.', $result->getValue()->report->toLogLine());
    }

    public function testExtractorFailureIsACommandFailure(): void
    {
        $this->primeTracks(new SubtitleTrackCollection([$this->trackAt(self::DIR . DIRECTORY_SEPARATOR . 'Movie.en.srt')]));
        $this->extractor->method('extractSubtitles')->willReturn(Result::commandFailure('mkvmerge died'));

        $result = $this->task()->processItem(new TaskRunFile(self::DIR . DIRECTORY_SEPARATOR . 'Movie.mkv'));

        self::assertTrue($result->isFailure());
        self::assertSame('Could not extract the subtitles', $result->getMessage());
    }

    /**
 * Happy path: the extracted file already sits beside the video, so no rename is
 * attempted, and the task emits one Add OutputFile pointing at it.
 */
    public function testExtractsAndEmitsAnAddOutputForEachTrack(): void
    {
        $subtitlePath = self::DIR . DIRECTORY_SEPARATOR . 'Movie.en.srt';
        $this->primeTracks(new SubtitleTrackCollection([$this->trackAt($subtitlePath)]));
        $this->extractor->method('extractSubtitles')->willReturn(Result::success());

        $result = $this->task()->processItem(new TaskRunFile(self::DIR . DIRECTORY_SEPARATOR . 'Movie.mkv'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertCount(1, $outcome->outputs);
        $output = $outcome->outputs[0];
        self::assertInstanceOf(OutputFile::class, $output);
        self::assertSame(PathNormalizer::join(self::DIR, 'Movie.en.srt'), $output->path);
        self::assertSame(OutputKind::Add, $output->kind);
        self::assertSame('Extracted 1 subtitle', $outcome->report?->summary);
        self::assertSame('Movie.en.srt', $outcome->report->details[0]->items[0]['title'] ?? null);
    }

    /**
     * 694 7: an MKV cut out of a longer recording, whose clock starts at 599.979 seconds as ffprobe
     * read it on lab guest 1374, has its tracks written from 0 for the file beside it, and one whose
     * clock starts at 0.021 seconds keeps the times it holds.
     */
    public function testTheTracksOfAnMkvWhoseClockStartsFarFromZeroAreWrittenFromZero(): void
    {
        $subtitlePath = self::DIR . DIRECTORY_SEPARATOR . 'Movie.en.srt';
        $starts = [];
        $this->extractor->method('extractSubtitles')->willReturnCallback(static function ($file, $tracks, float $clockStart = 0.0) use (&$starts): Result {
            $starts[] = $clockStart;

            return Result::success();
        });
        foreach (['599.979000', '0.021000'] as $start) {
            $this->primeTracks(new SubtitleTrackCollection([$this->trackAt($subtitlePath)]));
            $this->probeAnswer = '{"format":{"start_time":"' . $start . '"},"streams":[{"codec_type":"video","codec_name":"h264"}]}';

            self::assertTrue($this->task()->processItem(new TaskRunFile(self::DIR . DIRECTORY_SEPARATOR . 'Movie.mkv'))->isSuccess(), $start);
        }

        self::assertSame([599.979, 0.0], $starts);
    }

    /**
 * When the extracted file must be moved into the media dir and the move fails, the
 * task returns a filesystem failure. The source path does not exist, so rename()
 * returns false without creating anything.
 */
    public function testFailedMoveIntoMediaDirIsAFileSystemFailure(): void
    {
        $directory = $this->createTemporaryDirectory('extract-missing');
        $orphanSource = $directory . DIRECTORY_SEPARATOR . 'missing.srt';
        $this->primeTracks(new SubtitleTrackCollection([$this->trackAt($orphanSource)]));
        $this->extractor->method('extractSubtitles')->willReturn(Result::success());

        $result = $this->task()->processItem(new TaskRunFile($directory . DIRECTORY_SEPARATOR . 'Movie.mkv'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Could not place the extracted subtitle', $result->getMessage());
    }

    /** An Edit Subtitles run names its tracks, so the plan replaces both lists. */
    public function testAPlanRunExtractsThePlannedTracksWhateverTheListsSelect(): void
    {
        $dir = $this->createTemporaryDirectory('extract-plan');
        $video = $dir . DIRECTORY_SEPARATOR . 'Movie.mkv';
        file_put_contents($video, str_repeat('v', 32));
        mkdir($dir . DIRECTORY_SEPARATOR . 'extracted');
        $french = $dir . DIRECTORY_SEPARATOR . 'extracted' . DIRECTORY_SEPARATOR . 'track3.srt';
        file_put_contents($french, "1\n00:00:01,000 --> 00:00:02,000\nBonjour.\n\n");
        $this->admission = VideoSubtitlePlanAdmissionFactory::forPlan(
            VideoSubtitlePlanAdmissionFactory::planFor($video, [['stream_order' => 3, 'unique_id' => '444']]),
        );

        $capturedFilters = null;
        $this->mkvMerge->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->trackProvider->method('getTrackCollection')
            ->willReturnCallback(function ($path, $data, $filters) use (&$capturedFilters, $dir, $french): Result {
                $capturedFilters = $filters;

                return Result::successWithObject(new SubtitleTrackCollection([
                    $this->plannedTrack($dir . DIRECTORY_SEPARATOR . 'Movie.en.srt', 2, '333', 'en'),
                    $this->plannedTrack($french, 3, '444', 'fr'),
                ]));
            });
        $extracted = [];
        $this->extractor->method('extractSubtitles')->willReturnCallback(static function ($file, SubtitleTrackCollection $tracks) use (&$extracted): Result {
            foreach ($tracks as $track) {
                $extracted[] = $track->getStreamOrder();
            }

            return Result::success();
        });

        $result = $this->task()->processItem(new TaskRunFile($video));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($capturedFilters, 'The provider returns every track before plan admission.');
        self::assertSame([3], $extracted);
        self::assertSame(PathNormalizer::join($dir, 'Movie.fr.srt'), $result->getValue()->outputs[0]->path);
        self::assertFileExists($dir . DIRECTORY_SEPARATOR . 'Movie.fr.srt');
    }

    public function testAPlanRunSkipsAVideoThatChangedAfterStepTwo(): void
    {
        $dir = $this->createTemporaryDirectory('extract-plan-changed');
        $video = $dir . DIRECTORY_SEPARATOR . 'Movie.mkv';
        file_put_contents($video, str_repeat('v', 32));
        $this->admission = VideoSubtitlePlanAdmissionFactory::forPlan(
            VideoSubtitlePlanAdmissionFactory::planFor($video, [['stream_order' => 3]], size: 31),
        );

        $result = $this->task()->processItem(new TaskRunFile($video));

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->isSkipped());
        self::assertSame(basename($video) . NameMark::fromStars(' changed after *Edit Subtitles* read it, so it was left as it is. Open it in *Edit Subtitles* again'), $result->getValue()->report?->summary);
    }

    private function plannedTrack(string $subtitlePath, int $streamOrder, string $uid, string $language): SubtitleTrack
    {
        $file = self::createStub(SubtitleFile::class);
        $file->method('getRealPath')->willReturn($subtitlePath);

        $track = new SubtitleTrack();
        $track->setSubtitleFile($file);
        $track->setId($streamOrder);
        $track->setStreamOrder($streamOrder);
        $track->setUid($uid);
        $track->setLanguage($language);
        $track->setExtension('srt');

        return $track;
    }

    public function testCustomFormatOptionReachesTheExtractionFilter(): void
    {
        $this->taskRunOptions->initialize(['subtitle_formats' => ['ass']]);
        $this->primeTracks(new SubtitleTrackCollection([$this->trackAt(self::DIR . '/Movie.en.srt')]));
        $result = $this->task()->processItem(new TaskRunFile(self::DIR . '/Movie.mkv'));
        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue()->hasEffect());
        self::assertNotNull($result->getValue()->report);
        self::assertStringContainsString('because the run works only on ASS tracks.', $result->getValue()->report->toLogLine());
    }

    public function testEmptyLanguageAndFormatOptionsRemoveBothFilters(): void
    {
        $this->taskRunOptions->initialize(['languages' => [], 'subtitle_formats' => []]);
        $image = $this->plannedTrack(self::DIR . '/Movie.fr.sup', 4, '4', 'fr');
        $image->setExtension('sup');
        $this->primeTracks(new SubtitleTrackCollection([$image]));
        $this->extractor->method('extractSubtitles')->willReturn(Result::success());
        $result = $this->task()->processItem(new TaskRunFile(self::DIR . '/Movie.mkv'));
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->changed);
        self::assertCount(1, $result->getValue()->outputs);
        self::assertSame('sup', pathinfo($result->getValue()->outputs[0]->path, PATHINFO_EXTENSION));
    }

    public function testExtractionOptionsHaveTaskDefaults(): void
    {
        $attribute = (new \ReflectionClass(ExtractSubtitles::class))->getAttributes(\App\Tasks\Contracts\Task::class)[0]->newInstance();

        self::assertArrayNotHasKey('update_version_tag', $attribute->defaults);
        self::assertSame(['update_version_tag'], $attribute->hiddenSharedOptions);
        self::assertFalse($attribute->defaults['hidden_files']);
        self::assertFalse($attribute->defaults['overwrite_existing']);
        self::assertTrue($attribute->defaults['language_tag']);
        self::assertTrue($attribute->defaults['disposition_tags']);
        self::assertFalse($attribute->defaults['track_numbers']);
        self::assertFalse($attribute->defaults['clean_subtitle_text']);
        self::assertSame(['en', 'enm', 'und'], $attribute->defaults['cleaning_languages']);
        self::assertSame(['@video'], $attribute->defaults['include_extensions']);
    }

    /**
     * mkvextract reads Matroska only, and refused an MP4 on a Debian 13 lab guest with "Not
     * a valid Matroska file". An MP4's tracks come from the container track reader and go
     * to ffmpeg, and neither mkvmerge nor mkvextract is asked.
     */
    public function testAnMp4IsReadByTheContainerReaderAndExtractedWithFfmpeg(): void
    {
        $subtitlePath = self::DIR . DIRECTORY_SEPARATOR . 'Movie.en.srt';
        $reader = self::createStub(ContainerSubtitleTracks::class);
        $reader->method('read')->willReturn(Result::successWithObject(new SubtitleTrackCollection([$this->trackAt($subtitlePath)])));
        $this->containerTracks = $reader;
        $mkvMerge = $this->createMock(MkvMergeProvider::class);
        $mkvMerge->expects($this->never())->method('getMetadataResult');
        $this->mkvMerge = $mkvMerge;
        $mkvExtract = $this->createMock(SubtitleExtractorUsingMkvMerge::class);
        $mkvExtract->expects($this->never())->method('extractSubtitles');
        $this->extractor = $mkvExtract;
        $ffmpeg = $this->createMock(SubtitleExtractorUsingFfmpeg::class);
        $ffmpeg->expects($this->once())->method('extractSubtitles')->willReturn(Result::success());
        $this->ffmpegExtractor = $ffmpeg;

        $result = $this->task()->processItem(new TaskRunFile(self::DIR . DIRECTORY_SEPARATOR . 'Movie.mp4'));

        self::assertTrue($result->isSuccess());
        self::assertSame('Extracted 1 subtitle', $result->getValue()?->report?->summary);
    }

    /**
     * MediaInfo lists a caption carried inside the video stream as a text track, and ffmpeg
     * has no subtitle stream for it. The French timed text is ffmpeg's first subtitle stream,
     * so it is extracted as stream 0, and never as the stream after it.
     */
    public function testACaptionInsideTheVideoDoesNotShiftTheSubtitleNumbering(): void
    {
        $video = $this->probedAs(
            [
                new MediaInfoText(format: 'EIA-608'),
                new MediaInfoText(streamOrder: 2, trackId: 3, format: 'Timed Text', codecId: 'tx3g', language: 'fr'),
            ],
            [['index' => 2, 'codec_type' => 'subtitle', 'codec_name' => 'mov_text', 'codec_tag_string' => 'tx3g', 'id' => '0x3',
                'tags' => ['language' => 'fre'], 'disposition' => ['default' => 0, 'forced' => 0]]],
        );
        $extracted = null;
        $ffmpeg = $this->createMock(SubtitleExtractorUsingFfmpeg::class);
        $ffmpeg->expects($this->once())->method('extractSubtitles')->willReturnCallback(
            static function (TaskRunFile $file, SubtitleTrackCollection $tracks) use (&$extracted): Result {
                $extracted = $tracks->toArray();
                return Result::commandFailure('stop after the read');
            },
        );
        $this->ffmpegExtractor = $ffmpeg;
        $this->taskRunOptions->initialize(['languages' => [], 'subtitle_formats' => []]);

        self::assertTrue($this->task()->processItem(new TaskRunFile($video))->isFailure(), 'the scripted extractor stops the run');
        self::assertIsArray($extracted);
        self::assertCount(1, $extracted);
        self::assertSame(0, $extracted[0]->getId());
        self::assertSame('srt', $extracted[0]->getExtension());
    }

    /** A stored MediaInfo older than the file may not name its tracks, so the file is skipped. */
    public function testStoredMediaInformationOlderThanTheFileSkipsIt(): void
    {
        $video = $this->probedAs([new MediaInfoText(trackId: 3, format: 'Timed Text', codecId: 'tx3g', language: 'fr')], [], staleBy: 60);
        $ffmpeg = $this->createMock(SubtitleExtractorUsingFfmpeg::class);
        $ffmpeg->expects($this->never())->method('extractSubtitles');
        $this->ffmpegExtractor = $ffmpeg;

        $result = $this->task()->processItem(new TaskRunFile($video));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame('The stored media information is older than the file', $outcome->report?->summary);
    }

    /** The skip answers the reader's refusal by its reason, not by the failure alone. */
    public function testOnlyTheStaleRefusalIsASkip(): void
    {
        $reader = self::createStub(ContainerSubtitleTracks::class);
        $reader->method('read')->willReturn(
            Result::invalidMetadataFailure('stale')->withFailureReason(ContainerTrackFailure::StaleMediaInfo),
        );
        $this->containerTracks = $reader;

        $result = $this->task()->processItem(new TaskRunFile(self::DIR . DIRECTORY_SEPARATOR . 'Movie.mp4'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
    }

    /** An MKV keeps mkvmerge and mkvextract, and ffmpeg is not asked. */
    public function testAnMkvIsStillExtractedWithMkvExtract(): void
    {
        $subtitlePath = self::DIR . DIRECTORY_SEPARATOR . 'Movie.en.srt';
        $this->primeTracks(new SubtitleTrackCollection([$this->trackAt($subtitlePath)]));
        $mkvExtract = $this->createMock(SubtitleExtractorUsingMkvMerge::class);
        $mkvExtract->expects($this->once())->method('extractSubtitles')->willReturn(Result::success());
        $this->extractor = $mkvExtract;
        $ffmpeg = $this->createMock(SubtitleExtractorUsingFfmpeg::class);
        $ffmpeg->expects($this->never())->method('extractSubtitles');
        $this->ffmpegExtractor = $ffmpeg;

        self::assertTrue($this->task()->processItem(new TaskRunFile(self::DIR . DIRECTORY_SEPARATOR . 'Movie.mkv'))->isSuccess());
    }

    /** Media information that cannot be read fails the video, as a track list mkvmerge cannot read does. */
    public function testUnreadableMediaInformationIsAParsingFailure(): void
    {
        $reader = self::createStub(ContainerSubtitleTracks::class);
        $reader->method('read')->willReturn(Result::commandFailure('boom'));
        $this->containerTracks = $reader;

        $result = $this->task()->processItem(new TaskRunFile(self::DIR . DIRECTORY_SEPARATOR . 'Movie.mp4'));

        self::assertTrue($result->isFailure());
        self::assertSame('Could not read the subtitle tracks', $result->getMessage());
    }

    public function testOnlyForcedExtractsOnlyTheForcedSubtitle(): void
    {
        $dir = $this->createTemporaryDirectory('extract-forced');
        $regular = $this->trackAt($dir . '/regular.srt');
        $forced = $this->trackAt($dir . '/Movie.en.forced.srt', forced: true);
        $this->primeTracks(new SubtitleTrackCollection([$regular, $forced]));
        $this->taskRunOptions->initialize(['track_roles' => ['forced']]);
        $extractor = $this->createMock(SubtitleExtractorUsingMkvMerge::class);
        $extractor->expects(self::once())->method('extractSubtitles')
            ->with(self::anything(), self::callback(static fn(SubtitleTrackCollection $tracks): bool => $tracks->toArray() === [$forced]))
            ->willReturn(Result::success());
        $this->extractor = $extractor;
        $result = $this->task()->processItem(new TaskRunFile($dir . '/Movie.mkv'));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(1, $result->getValue()->outputs);
        self::assertSame('Movie.en.forced.srt', basename($result->getValue()->outputs[0]->path));
        self::assertNotNull($result->getValue()->report);
        self::assertStringContainsString(NameMark::fromStars('Tabularr did not pick subtitle 1 (English, SRT), because it is not a forced track, which *Required Track Roles* asks for.'), $result->getValue()->report->toLogLine());
        self::assertStringContainsString(NameMark::fromStars('Tabularr picked subtitle 2 (English, SRT), because the run works on English tracks in SRT or ASS and it is a forced track, which *Required Track Roles* asks for.'), $result->getValue()->report->toLogLine());
    }

    public function testCleaningRunsOnExtractedTextWhenEnabled(): void
    {
        $this->taskRunOptions->initialize(['clean_subtitle_text' => true, 'subtitle_formats' => []]);
        $this->primeTracks(new SubtitleTrackCollection([$this->trackAt(self::DIR . DIRECTORY_SEPARATOR . 'Movie.en.srt')]));
        $this->extractor->method('extractSubtitles')->willReturn(Result::success());
        $cleaner = $this->createMock(SubtitleCleaner::class);
        $cleaner->expects(self::once())->method('cleanSubtitle')
            ->willReturnCallback(static function (SubtitleFile $file, SubtitleCleaningOptions $options): Result {
                self::assertSame('Movie.en.srt', basename($file->getRealPath()));
                self::assertSame(['en', 'enm', 'und'], $options->languages);
                return Result::noOp('Already clean.');
            });

        $result = $this->task($cleaner)->processItem(new TaskRunFile(self::DIR . DIRECTORY_SEPARATOR . 'Movie.mkv'));

        self::assertTrue($result->isSuccess());
    }

    /** An empty forced track fails the cleaner, and the rest of the extraction still lands. */
    public function testCleaningFailurePlacesTheSubtitleUncleaned(): void
    {
        $directory = $this->createTemporaryDirectory(TaskKeys::of(ExtractSubtitles::class));
        $source = $directory . DIRECTORY_SEPARATOR . 'temporary.srt';
        file_put_contents($source, 'extracted');
        $this->taskRunOptions->initialize(['clean_subtitle_text' => true, 'subtitle_formats' => []]);
        $this->primeTracks(new SubtitleTrackCollection([$this->trackAt($source)]));
        $this->extractor->method('extractSubtitles')->willReturn(Result::success());
        $cleaner = self::createStub(SubtitleCleaner::class);
        $cleaner->method('cleanSubtitle')->willReturn(Result::invalidArgumentFailure('Empty subtitle file'));

        $result = $this->task($cleaner)->processItem(new TaskRunFile($directory . DIRECTORY_SEPARATOR . 'Movie.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('extracted', file_get_contents($directory . DIRECTORY_SEPARATOR . 'Movie.en.srt'));
    }

    public function testCleaningSkipsImageSubtitles(): void
    {
        $this->taskRunOptions->initialize(['clean_subtitle_text' => true, 'subtitle_formats' => []]);
        $this->primeTracks(new SubtitleTrackCollection([$this->trackAt(self::DIR . DIRECTORY_SEPARATOR . 'Movie.en.sup', 'sup')]));
        $this->extractor->method('extractSubtitles')->willReturn(Result::success());
        $cleaner = $this->createMock(SubtitleCleaner::class);
        $cleaner->expects(self::never())->method('cleanSubtitle');

        $result = $this->task($cleaner)->processItem(new TaskRunFile(self::DIR . DIRECTORY_SEPARATOR . 'Movie.mkv'));

        self::assertTrue($result->isSuccess());
    }

    /**
     * The cleaner writes SRT and ASS only, so a WebVTT track is placed as extracted rather than
     * handed to a cleaner that would refuse it and log the refusal for every track.
     */
    public function testCleaningSkipsAFormatTheCleanerCannotWrite(): void
    {
        $this->taskRunOptions->initialize(['clean_subtitle_text' => true, 'subtitle_formats' => []]);
        $this->primeTracks(new SubtitleTrackCollection([$this->trackAt(self::DIR . DIRECTORY_SEPARATOR . 'Movie.en.vtt', 'vtt')]));
        $this->extractor->method('extractSubtitles')->willReturn(Result::success());
        $cleaner = $this->createMock(SubtitleCleaner::class);
        $cleaner->expects(self::never())->method('cleanSubtitle');

        $result = $this->task($cleaner)->processItem(new TaskRunFile(self::DIR . DIRECTORY_SEPARATOR . 'Movie.mkv'));

        self::assertTrue($result->isSuccess());
    }

    /**
     * A second run finds the first run's file at the track's name, so it skips the video and
     * says why, where it wrote `Movie.track3.en.srt` beside the first file.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('dryAndReal')]
    public function testASecondRunSkipsATrackThatIsAlreadyExtracted(bool $dryRun): void
    {
        $directory = $this->createTemporaryDirectory(TaskKeys::of(ExtractSubtitles::class));
        $existing = $directory . DIRECTORY_SEPARATOR . 'Movie.en.srt';
        file_put_contents($existing, 'first run');
        $this->config->method('runOptions')->willReturn(\Tests\Support\RunOptionsFactory::with(['dry_run' => $dryRun]));
        $this->primeTracks(new SubtitleTrackCollection([$this->trackAt($directory . DIRECTORY_SEPARATOR . 'temporary.srt')]));
        $extractor = $this->createMock(SubtitleExtractorUsingMkvMerge::class);
        $extractor->expects(self::never())->method('extractSubtitles');
        $this->extractor = $extractor;

        $result = $this->task()->processItem(new TaskRunFile($directory . DIRECTORY_SEPARATOR . 'Movie.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertFalse($outcome->wouldChange);
        self::assertSame('Already extracted', $outcome->report?->summary);
        self::assertSame(
            NameMark::fromStars('A file already has the name of each subtitle that the run would extract. Turn on *Replace Existing Output Files* to extract them again, which moves those files to the trash.'),
            $outcome->report->details[0]->text,
        );
        self::assertSame(['Movie.en.srt'], array_column($outcome->report->details[1]->items, 'text'));
        self::assertSame('first run', file_get_contents($existing));
        self::assertSame(['Movie.en.srt'], array_values(array_diff(scandir($directory) ?: [], ['.', '..'])));
    }

    /** @return iterable<string, array{bool}> */
    public static function dryAndReal(): iterable
    {
        yield 'a real run' => [false];
        yield 'a dry run' => [true];
    }

    /** A video with one track extracted and one not gets the missing one, and the report names both. */
    public function testASecondRunExtractsOnlyTheTrackThatHasNoFileYet(): void
    {
        $directory = $this->createTemporaryDirectory(TaskKeys::of(ExtractSubtitles::class));
        file_put_contents($directory . DIRECTORY_SEPARATOR . 'Movie.en.srt', 'first run');
        $forcedSource = $directory . DIRECTORY_SEPARATOR . 'temporary.srt';
        file_put_contents($forcedSource, 'forced');
        $this->primeTracks(new SubtitleTrackCollection([
            $this->trackAt($directory . DIRECTORY_SEPARATOR . 'unused.srt'),
            $this->trackAt($forcedSource, forced: true),
        ]));
        $asked = [];
        $this->extractor->method('extractSubtitles')->willReturnCallback(static function ($file, SubtitleTrackCollection $tracks) use (&$asked): Result {
            foreach ($tracks as $track) {
                $asked[] = $track->isForced();
            }

            return Result::success();
        });

        $result = $this->task()->processItem(new TaskRunFile($directory . DIRECTORY_SEPARATOR . 'Movie.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([true], $asked, 'only the track with no file is extracted');
        $outcome = $result->getValue();
        self::assertTrue($outcome->changed);
        self::assertSame('Extracted 1 subtitle', $outcome->report?->summary);
        self::assertSame(['Extracted', 'Already extracted'], array_slice(array_column($outcome->report->details, 'label'), 0, 2));
        self::assertSame(['Movie.en.srt'], array_column($outcome->report->details[1]->items, 'text'));
        self::assertSame('first run', file_get_contents($directory . DIRECTORY_SEPARATOR . 'Movie.en.srt'));
        self::assertSame('forced', file_get_contents($directory . DIRECTORY_SEPARATOR . 'Movie.en.forced.srt'));
    }

    /**
     * A run from Edit Subtitles extracts the tracks a person chose there, so a track whose
     * name is taken still gets its numbered name, as the preview of that page shows it.
     */
    public function testAPlanRunStillNumbersATrackWhoseNameIsTaken(): void
    {
        $dir = $this->createTemporaryDirectory('extract-plan-again');
        $video = $dir . DIRECTORY_SEPARATOR . 'Movie.mkv';
        file_put_contents($video, str_repeat('v', 32));
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'Movie.fr.srt', 'first run');
        mkdir($dir . DIRECTORY_SEPARATOR . 'extracted');
        $french = $dir . DIRECTORY_SEPARATOR . 'extracted' . DIRECTORY_SEPARATOR . 'track3.srt';
        file_put_contents($french, 'again');
        $this->admission = VideoSubtitlePlanAdmissionFactory::forPlan(
            VideoSubtitlePlanAdmissionFactory::planFor($video, [['stream_order' => 3, 'unique_id' => '444']]),
        );
        $this->mkvMerge->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->trackProvider->method('getTrackCollection')
            ->willReturn(Result::successWithObject(new SubtitleTrackCollection([$this->plannedTrack($french, 3, '444', 'fr')])));
        $this->extractor->method('extractSubtitles')->willReturn(Result::success());

        $result = $this->task()->processItem(new TaskRunFile($video));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->changed);
        self::assertSame('first run', file_get_contents($dir . DIRECTORY_SEPARATOR . 'Movie.fr.srt'));
        self::assertSame(1, count(glob($dir . DIRECTORY_SEPARATOR . 'Movie.track*.fr.srt') ?: []));
    }

    /**
     * A run over the video's own folder replaces the file, and the video records the trash copy
     * whether the library lists that file or not, so it expires and Restore finds it.
     */
    public function testOverwriteOptionReplacesAnExistingSidecar(): void
    {
        [$directory, $source, $existing] = $this->sidecarToReplace();
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([$directory]);
        $file = new TaskRunFile($directory . DIRECTORY_SEPARATOR . 'Movie.mkv');
        $this->config->method('runOptions')->willReturn($runOptions);

        $result = $this->task()->processItem($file);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('extracted', file_get_contents($existing));
        self::assertFileDoesNotExist($source);
        self::assertSame('original', file_get_contents($this->trashDirectory . DIRECTORY_SEPARATOR . 'Movie.en.srt'), 'the replaced file waits in the trash');
        self::assertSame('Replaced', $result->getValue()?->report?->details[1]->label);
        self::assertSame(
            [['role' => TrashCopyRole::REPLACED, 'filename' => 'Movie.en.srt', 'track' => null, 'original_path' => PathNormalizer::join($directory, 'Movie.en.srt'), 'track_info' => null]],
            $file->getItemDataValue('__trash_files'),
        );
    }

    /**
     * A sidecar the extraction would replace, whose row the database did not answer about,
     * stays as it is, because it would go to the trash with its row still live.
     */
    public function testASidecarWhoseRowReadFailsIsNotReplaced(): void
    {
        [$directory, , $existing] = $this->sidecarToReplace();
        $this->mediaFiles->method('findLiveFileByPath')->willReturn(FileRowLookup::failed());
        $file = new TaskRunFile($directory . DIRECTORY_SEPARATOR . 'Movie.mkv');
        $task = $this->task();
        $queue = self::createStub(\App\Tasks\Jobs\TaskQueueRepository::class);
        $queue->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true));
        $queue->method('releaseFileClaim')->willReturn(Result::successWithInt(1));
        $batch = new \App\Tasks\Batch\Models\BatchContext([$file]);
        $batch->setFileMutationClaim(new \App\Tasks\Batch\Locking\FileMutationClaim($queue, self::createStub(LoggerInterface::class), 82, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock())));
        (new \ReflectionProperty(\App\Tasks\Batch\Processors\AbstractBatchProcessor::class, 'currentBatch'))->setValue($task, $batch);

        $result = $task->processItem($file);

        self::assertSame(
            [true, 'The database did not answer about a subtitle file the extraction replaces, so the extracted subtitles were not placed.', 'original', []],
            [$result->isDatabaseFailure(), $result->getMessage(), file_get_contents($existing), array_values(array_diff(scandir($this->trashDirectory) ?: [], ['.', '..']))],
        );
    }

    /** Outside every library and work folder the replaced file goes to the trash too, as the option says. */
    public function testAReplacedFileOutsideEveryLibraryGoesToTheTrash(): void
    {
        [$directory, , $existing] = $this->sidecarToReplace();
        $file = new TaskRunFile($directory . DIRECTORY_SEPARATOR . 'Movie.mkv');

        $result = $this->task()->processItem($file);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('extracted', file_get_contents($existing));
        self::assertSame('original', file_get_contents($this->trashDirectory . DIRECTORY_SEPARATOR . 'Movie.en.srt'));
        $recorded = $file->getItemDataValue('__trash_files');
        self::assertIsArray($recorded);
        self::assertSame(TrashCopyRole::REPLACED, is_array($recorded[0] ?? null) ? $recorded[0]['role'] ?? null : null);
        self::assertStringContainsString('went to the trash', (string) json_encode($result->getValue()?->report?->details[1]->items));
    }

    /** @return array{string, string, string} the folder, the extracted temp, and the file it replaces */
    private function sidecarToReplace(): array
    {
        $directory = $this->createTemporaryDirectory(TaskKeys::of(ExtractSubtitles::class));
        $source = $directory . DIRECTORY_SEPARATOR . 'temporary.srt';
        $existing = $directory . DIRECTORY_SEPARATOR . 'Movie.en.srt';
        file_put_contents($source, 'extracted');
        file_put_contents($existing, 'original');
        $this->trashDirectory = $directory . DIRECTORY_SEPARATOR . 'trash';
        mkdir($this->trashDirectory);
        $this->taskRunOptions->initialize(['overwrite_existing' => true]);
        $this->primeTracks(new SubtitleTrackCollection([$this->trackAt($source)]));
        $this->extractor->method('extractSubtitles')->willReturn(Result::success());

        return [$directory, $source, $existing];
    }

    /** A policy keeps the file an extraction would replace, and nothing is extracted. */
    public function testAProtectedSidecarIsNeverReplaced(): void
    {
        $directory = $this->createTemporaryDirectory(TaskKeys::of(ExtractSubtitles::class));
        $existing = $directory . DIRECTORY_SEPARATOR . 'Movie.en.srt';
        file_put_contents($existing, 'original');
        $this->taskRunOptions->initialize(['overwrite_existing' => true]);
        $this->primeTracks(new SubtitleTrackCollection([$this->trackAt($directory . DIRECTORY_SEPARATOR . 'temporary.srt')]));
        $this->extractor->method('extractSubtitles')->willThrowException(new \LogicException('Nothing is extracted.'));
        $fixture = new TitleTagPolicyFixture();
        foreach ([$existing, str_replace('\\', '/', $existing)] as $path) {
            $fixture->protect($path);
        }
        $file = new TaskRunFile($directory . DIRECTORY_SEPARATOR . 'Movie.mkv');
        $batch = new BatchContext([$file]);
        $batch->setTitleTagPolicies($fixture->service);

        $this->task()->processBatch($batch);

        self::assertNotNull($batch->getOutcome($file)?->protectedBy, (string) $batch->getOutcome($file)?->report?->summary);
        self::assertSame('original', file_get_contents($existing));
    }

    /** A trash that refuses the file fails the video before anything is extracted. */
    public function testATrashThatRefusesTheReplacedFileFailsTheVideo(): void
    {
        $directory = $this->createTemporaryDirectory(TaskKeys::of(ExtractSubtitles::class));
        $existing = $directory . DIRECTORY_SEPARATOR . 'Movie.en.srt';
        file_put_contents($existing, 'original');
        $this->taskRunOptions->initialize(['overwrite_existing' => true]);
        $this->primeTracks(new SubtitleTrackCollection([$this->trackAt($directory . DIRECTORY_SEPARATOR . 'temporary.srt')]));
        $this->extractor->method('extractSubtitles')->willThrowException(new \LogicException('Nothing is extracted.'));

        $result = $this->task()->processItem(new TaskRunFile($directory . DIRECTORY_SEPARATOR . 'Movie.mkv'));

        self::assertTrue($result->isFailure());
        self::assertSame("Could not move the replaced file to the trash\nTrash is unavailable.", $result->getMessage());
        self::assertSame('original', file_get_contents($existing));
    }

    /** A track that cannot be placed puts the replaced file of an earlier one back. */
    public function testAFailedPlacementPutsTheReplacedFileBack(): void
    {
        $directory = $this->createTemporaryDirectory(TaskKeys::of(ExtractSubtitles::class));
        $source = $directory . DIRECTORY_SEPARATOR . 'temporary.srt';
        $existing = $directory . DIRECTORY_SEPARATOR . 'Movie.en.srt';
        file_put_contents($source, 'extracted');
        file_put_contents($existing, 'original');
        $this->trashDirectory = $directory . DIRECTORY_SEPARATOR . 'trash';
        mkdir($this->trashDirectory);
        $this->taskRunOptions->initialize(['overwrite_existing' => true]);
        $this->primeTracks(new SubtitleTrackCollection([
            $this->trackAt($source),
            $this->trackAt($directory . DIRECTORY_SEPARATOR . 'missing.srt', forced: true),
        ]));
        $this->extractor->method('extractSubtitles')->willReturn(Result::success());
        $file = new TaskRunFile($directory . DIRECTORY_SEPARATOR . 'Movie.mkv');

        $result = $this->task()->processItem($file);

        self::assertTrue($result->isFailure());
        self::assertSame('original', file_get_contents($existing));
        self::assertNull($file->getItemDataValue('__trash_files'));
    }

    public function testNamingOptionsReachThePlacedFile(): void
    {
        $directory = $this->createTemporaryDirectory(TaskKeys::of(ExtractSubtitles::class));
        $source = $directory . DIRECTORY_SEPARATOR . 'temporary.srt';
        file_put_contents($source, 'extracted');
        $this->taskRunOptions->initialize([
            'hidden_files' => '1',
            'language_tag' => '0',
            'disposition_tags' => '0',
            'track_numbers' => '1',
        ]);
        $this->primeTracks(new SubtitleTrackCollection([$this->trackAt($source, forced: true)]));
        $this->extractor->method('extractSubtitles')->willReturn(Result::success());

        $result = $this->task()->processItem(new TaskRunFile($directory . DIRECTORY_SEPARATOR . 'Movie.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('extracted', file_get_contents($directory . DIRECTORY_SEPARATOR . '.Movie.track3.srt'));
    }

    /** A hidden sidecar in a library that skips hidden files is declared, never registered. */
    public function testHiddenSidecarIsUntrackedWhenTheLibrarySkipsHiddenFiles(): void
    {
        $this->skipHiddenFiles();
        $directory = $this->createTemporaryDirectory(TaskKeys::of(ExtractSubtitles::class));
        $source = $directory . DIRECTORY_SEPARATOR . 'temporary.srt';
        file_put_contents($source, 'extracted');
        $this->taskRunOptions->initialize(['hidden_files' => true]);
        $this->primeTracks(new SubtitleTrackCollection([$this->trackAt($source)]));
        $this->extractor->method('extractSubtitles')->willReturn(Result::success());

        $result = $this->task()->processItem(new TaskRunFile($directory . DIRECTORY_SEPARATOR . 'Movie.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(PathNormalizer::join($directory, '.Movie.en.srt'), $outcome->outputs[0]->path);
        self::assertSame(OutputKind::AddUntracked, $outcome->outputs[0]->kind);
    }

    /** A visible sidecar is registered even when the library skips hidden files. */
    public function testVisibleSidecarIsRegisteredWhenTheLibrarySkipsHiddenFiles(): void
    {
        $this->skipHiddenFiles();
        $subtitlePath = self::DIR . DIRECTORY_SEPARATOR . 'Movie.en.srt';
        $this->primeTracks(new SubtitleTrackCollection([$this->trackAt($subtitlePath)]));
        $this->extractor->method('extractSubtitles')->willReturn(Result::success());

        $result = $this->task()->processItem(new TaskRunFile(self::DIR . DIRECTORY_SEPARATOR . 'Movie.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(OutputKind::Add, $outcome->outputs[0]->kind);
    }

    /** mkvextract writes a VobSub track as an `.idx` and a `.sub`, and both are placed. */
    public function testVobSubPlacesTheSubBesideTheIdx(): void
    {
        $this->taskRunOptions->initialize(['subtitle_formats' => ['idx']]);
        $directory = $this->createTemporaryDirectory(TaskKeys::of(ExtractSubtitles::class));
        $source = $directory . DIRECTORY_SEPARATOR . 'temporary.idx';
        file_put_contents($source, 'index');
        file_put_contents($directory . DIRECTORY_SEPARATOR . 'temporary.sub', 'bitmaps');
        $this->primeTracks(new SubtitleTrackCollection([$this->trackAt($source, 'idx')]));
        $this->extractor->method('extractSubtitles')->willReturn(Result::success());

        $result = $this->task()->processItem(new TaskRunFile($directory . DIRECTORY_SEPARATOR . 'Movie.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('index', file_get_contents($directory . DIRECTORY_SEPARATOR . 'Movie.en.idx'));
        self::assertSame('bitmaps', file_get_contents($directory . DIRECTORY_SEPARATOR . 'Movie.en.sub'));
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(
            ['Movie.en.idx', 'Movie.en.sub'],
            array_map(static fn(OutputFile $output): string => basename($output->path), $outcome->outputs),
        );
        self::assertSame('Extracted 1 subtitle', $outcome->report?->summary);
    }

    private function skipHiddenFiles(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isSkipHidden')->willReturn(true);
        $this->config->method('runOptions')->willReturn($runOptions);
    }
    /** CLI lists normalize languages and formats before selecting source tracks. */
    public function testSelectionNormalizesCsvAndIgnoresNonScalarListEntries(): void
    {
        $this->taskRunOptions->initialize(['languages' => ' FR , en-US, ,DE ', 'subtitle_formats' => [' ASS ', [], null, ' VTT ', '']]);
        $dir = $this->createTemporaryDirectory('extract-csv');
        $ass = $this->plannedTrack($dir . '/Movie.fr.ass', 3, '3', 'fr');
        $ass->setExtension('ass');
        $srt = $this->plannedTrack($dir . '/Movie.de.srt', 4, '4', 'de');
        $vtt = $this->plannedTrack($dir . '/Movie.en.vtt', 5, '5', 'en-GB');
        $vtt->setExtension('vtt');
        $this->primeTracks(new SubtitleTrackCollection([$ass, $srt, $vtt]));
        $extractor = $this->createMock(SubtitleExtractorUsingMkvMerge::class);
        $extractor->expects(self::once())->method('extractSubtitles')
            ->with(self::anything(), self::callback(static fn(SubtitleTrackCollection $tracks): bool => array_map(static fn(SubtitleTrack $track): int => $track->getId(), $tracks->toArray()) === [3]))
            ->willReturn(Result::success());
        $this->extractor = $extractor;
        $result = $this->task()->processItem(new TaskRunFile($dir . '/Movie.mkv'));
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->changed);
        self::assertCount(1, $result->getValue()->outputs);
    }

    /** An image track before a text track does not stop cleaning later selected tracks. */
    public function testCleaningContinuesPastAnImageTrack(): void
    {
        $this->taskRunOptions->initialize(['clean_subtitle_text' => true, 'subtitle_formats' => []]);
        $image = $this->trackAt(self::DIR . DIRECTORY_SEPARATOR . 'Movie.en.sup', 'sup');
        $text = $this->trackAt(self::DIR . DIRECTORY_SEPARATOR . 'Movie.en.srt');
        $this->primeTracks(new SubtitleTrackCollection([$image, $text]));
        $this->extractor->method('extractSubtitles')->willReturn(Result::success());
        $cleaner = $this->createMock(SubtitleCleaner::class);
        $cleaner->expects(self::once())->method('cleanSubtitle')->with($text->getSubtitleFile(), self::isInstanceOf(SubtitleCleaningOptions::class))->willReturn(Result::noOp());
        $result = $this->task($cleaner)->processItem(new TaskRunFile(self::DIR . DIRECTORY_SEPARATOR . 'Movie.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(2, $result->getValue()->outputs);
    }

    /** Cleanup receives the selected collection retained by the extraction task. */
    public function testCleanupReceivesTheSelectedExtractedTracks(): void
    {
        $tracks = new SubtitleTrackCollection([$this->trackAt(self::DIR . DIRECTORY_SEPARATOR . 'Movie.en.srt')]);
        $this->primeTracks($tracks);
        $this->extractor->method('extractSubtitles')->willReturn(Result::success());
        $helper = $this->createMock(SubtitleHelper::class);
        $helper->expects(self::once())->method('deleteTempFiles')->with(self::isInstanceOf(TaskRunFile::class), self::callback(static fn(mixed $value): bool => $value instanceof SubtitleTrackCollection && iterator_to_array($value) === iterator_to_array($tracks)));
        $task = $this->task(helper: $helper);
        $file = new TaskRunFile(self::DIR . DIRECTORY_SEPARATOR . 'Movie.mkv');
        self::assertTrue($task->processItem($file)->isSuccess());
        $task->processItemCleanup($file);
    }

    /** A dry run reports every planned sidecar without extracting or cleaning any track. */
    #[\PHPUnit\Framework\Attributes\DataProvider('dryRunTrackFormats')]
    public function testDryRunPlansSidecarsWithoutCreatingFiles(bool $withVobSub): void
    {
        $directory = $this->createTemporaryDirectory('extract-dry-run');
        $video = $directory . DIRECTORY_SEPARATOR . 'Movie.mkv';
        file_put_contents($video, 'original video');
        $runOptions = \Tests\Support\RunOptionsFactory::with(['dry_run' => true]);
        $this->config->method('runOptions')->willReturn($runOptions);
        $this->taskRunOptions->initialize(['clean_subtitle_text' => true, 'subtitle_formats' => []]);

        $tracks = [$this->trackAt($directory . DIRECTORY_SEPARATOR . 'scratch.srt')];
        $sidecars = [PathNormalizer::join($directory, 'Movie.en.srt')];
        if ($withVobSub) {
            $tracks[] = $this->trackAt($directory . DIRECTORY_SEPARATOR . 'scratch.idx', 'idx');
            $sidecars[] = PathNormalizer::join($directory, 'Movie.en.idx');
            $sidecars[] = PathNormalizer::join($directory, 'Movie.en.sub');
        }
        $this->primeTracks(new SubtitleTrackCollection($tracks));
        $extractor = $this->createMock(SubtitleExtractorUsingMkvMerge::class);
        $extractor->expects(self::never())->method('extractSubtitles');
        $this->extractor = $extractor;
        $cleaner = $this->createMock(SubtitleCleaner::class);
        $cleaner->expects(self::never())->method('cleanSubtitle');
        $helper = $this->createMock(SubtitleHelper::class);
        $file = new TaskRunFile($video);
        $helper->expects(self::once())->method('deleteTempFiles')->with($file, null);
        $task = $this->task($cleaner, $helper);

        $result = $task->processItem($file);

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->wouldChange);
        self::assertFalse($result->getValue()->changed);
        self::assertNotNull($result->getValue()->report);
        $titles = array_column($result->getValue()->report->details[0]->items, 'title');
        self::assertSame(array_map(basename(...), $sidecars), array_map('trim', explode(',', implode(',', $titles))));
        self::assertNull($file->getItemDataValue('tracks'));
        $task->processItemCleanup($file);
        self::assertSame('original video', file_get_contents($video));
        self::assertSame(['Movie.mkv'], array_values(array_diff(scandir($directory) ?: [], ['.', '..'])));
        foreach ($sidecars as $sidecar) {
            self::assertFileDoesNotExist($sidecar);
        }
        self::assertFileDoesNotExist($directory . DIRECTORY_SEPARATOR . 'scratch.srt');
        self::assertFileDoesNotExist($directory . DIRECTORY_SEPARATOR . 'scratch.idx');
        self::assertFileDoesNotExist($directory . DIRECTORY_SEPARATOR . 'scratch.sub');
    }

    /** @return iterable<string, array{bool}> */
    public static function dryRunTrackFormats(): iterable
    {
        yield 'one text track' => [false];
        yield 'text and VobSub tracks' => [true];
    }


    /** @return iterable<string, array{string, string, bool, bool, bool, list<array{string, FileReportTagTone}>}> */
    public static function reportPaths(): iterable
    {
        yield 'miss' => ['miss', 'No subtitle track matches the extraction filters', false, false, false, []];
        yield 'read failure' => ['read', 'Could not read the subtitle tracks', false, false, true, []];
        yield 'extract failure' => ['extract', 'Could not extract the subtitles', false, false, true, []];
        yield 'place failure' => ['place', 'Could not place the extracted subtitles', false, false, true, []];
        yield 'plan failure' => ['plan', 'Could not plan the extracted subtitle paths', false, false, true, []];
        yield 'changed' => ['changed', 'Extracted 1 subtitle', true, false, false, [['Extracted', FileReportTagTone::Added]]];
        yield 'dry' => ['dry', 'Would extract 1 subtitle', false, true, false, [['Would extract', FileReportTagTone::Added]]];
    }

    /** @param list<array{string, FileReportTagTone}> $tags */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $path, string $summary, bool $changed, bool $dry, bool $failure, array $tags): void
    {
        $dir = $this->createTemporaryDirectory('extract-reports');
        $source = $dir . '/' . ($path === 'plan' ? str_repeat('a', 260) : 'Movie') . '.mkv';
        $subtitle = $dir . '/Movie.en.srt';
        $tracks = $path === 'miss' ? new SubtitleTrackCollection() : new SubtitleTrackCollection([$this->trackAt($path === 'place' ? $dir . '/missing.srt' : $subtitle)]);
        $this->config->method('runOptions')->willReturn(\Tests\Support\RunOptionsFactory::with(['dry_run' => $dry]));
        $this->mkvMerge->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $this->trackProvider->method('getTrackCollection')->willReturn($path === 'read' ? Result::commandFailure('tool detail') : Result::successWithObject($tracks));
        $this->extractor->method('extractSubtitles')->willReturn($path === 'extract' ? Result::commandFailure('tool detail') : Result::success());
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

        if ($path === 'miss') {
            self::assertSame('Languages: English; formats: SRT, ASS', $outcome->report->details[0]->text);
        } elseif ($path === 'dry' || $changed) {
            self::assertSame('Track 3, en, SRT', $outcome->report->details[0]->items[0]['text']);
            self::assertSame('Movie.en.srt', $outcome->report->details[0]->items[0]['title']);
        }
    }

}
