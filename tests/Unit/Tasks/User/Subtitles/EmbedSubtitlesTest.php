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
use App\Core\Utils\TempPathProvider;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Extensions\ExtensionGroupDefaults;
use App\Library\Extensions\ExtensionGroupService;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\FileReplacement;
use App\MediaProcessing\Pipeline\Models\HeldOutput;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageVocabulary;
use App\MediaProcessing\Subtitles\Analysis\Language\SubtitleTextStripper;
use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;
use App\MediaProcessing\Subtitles\Checks\SubtitleContentHash;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Embedding\SidecarSubtitleScanner;
use App\MediaProcessing\Subtitles\Embedding\SubtitleEmbedderUsingFfmpeg;
use App\MediaProcessing\Subtitles\Embedding\SubtitleEmbedderUsingMkvMerge;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedSidecar;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackFactory;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\SubtitleEmbedPlan;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\SubtitleApply\SubtitleEmbedPlanAdmission;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\Subtitles\SubtitleEmbedPlanAdmissionFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class EmbedSubtitlesTest extends TestCase
{
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    use CreatesTemporaryDirectories;
    use \Tests\Support\Tasks\ProvidesDeniedMutationClaim;
    use \Tests\Support\Tasks\ProvidesTaskFileInstaller;

    /** @var RunOptions&Stub */
    private RunOptions $runOptions;

    private string $tmp;
    private Config&Stub $config;
    private TaskRunOptions $taskRunOptions;
    private MediaInfoService&Stub $mediaInfo;
    /** What MediaInfo reads in the MKV a conversion wrote, which holds every file a test embeds. */
    private MediaInfoRecord $converted;

    protected function setUp(): void
    {
        $this->tmp = $this->createTemporaryDirectory('embedsubs');
        $this->config = self::createStub(Config::class);
        $this->runOptions = self::createStub(RunOptions::class);
        $this->config->method('runOptions')->willReturn($this->runOptions);
        // A real holder, seeded with nothing: every read falls back to its own
        // default, which is what a run that passed no options gives the task.
        $this->taskRunOptions = new TaskRunOptions();
        $this->mediaInfo = self::createStub(MediaInfoService::class);
        $this->converted = new MediaInfoRecord(textTracks: array_fill(0, 4, new MediaInfoText(streamOrder: 2, format: 'UTF-8')));
        $this->mediaInfo->method('getMediaInfoForPathInMemory')->willReturnCallback(fn(): Result => Result::successWithObject($this->converted));
        $this->mediaInfo->method('getMediaInfoWithInMemoryFallback')->willReturnCallback(
            fn(): Result => Result::successWithObject(new MediaInfoRecord(textTracks: $this->videoTextTracks)),
        );
    }

    /** @var list<MediaInfoText> The video's text tracks, as its media information reads them. */
    private array $videoTextTracks = [];

    /** @var Result<int>|null How many tracks mkvmerge lists in the subtitle files, or null for one in each. */
    private ?Result $addedTracks = null;

    /** @var array<string, list<string>> The languages an .idx names for its tracks, by file name. A file not named here has one track with no language, and an empty list cannot be read. */
    private array $idxLanguages = [];

    protected function tearDown(): void
    {
        foreach (scandir($this->tmp) ?: [] as $e) {
            if ($e !== '.' && $e !== '..') {
                @unlink($this->tmp . DIRECTORY_SEPARATOR . $e);
            }
        }
    }

    /** The video install and consumed-sidecar move both use the verified transfer engine. */
    #[\PHPUnit\Framework\Attributes\DataProvider('embedTransfers')]
    public function testEmbedTransfersPreserveBytesOnRefusal(string $mode): void
    {
        $transfer = match ($mode) {
            'cross-device' => FileTransferFactory::crossDevice(),
            'stream-failure' => FileTransferFactory::crossDevice(true),
            'read-only' => FileTransferFactory::readOnlyUnder($this->tmp),
            default => FileTransferFactory::sameDevice(),
        };
        if ($mode === 'collision') {
            file_put_contents($this->tmp . '/Movie [installed].mkv', 'other');
        }
        $run = $this->embedRun([], ['Movie.en.srt'], transfer: $transfer, realInstall: true, dryRun: $mode === 'dry', deniedClaim: $mode === 'locked');
        $result = $run['result'];
        $success = in_array($mode, ['same-device', 'cross-device'], true);
        $payload = $result->isSuccess() ? $result->getValue() : null;
        $outcome = $payload instanceof ProcessOutcome ? $payload : null;
        $source = $this->tmp . '/Movie.mkv';
        $destination = $this->tmp . '/Movie [installed].mkv';
        $sidecar = $this->tmp . '/Movie.en.srt';
        $archive = $this->tmp . '/archive/Movie.mkv';
        $trash = $this->tmp . '/trash/Movie.en.srt';

        self::assertSame([
            $success || $mode === 'dry', $mode === 'dry', $mode === 'locked', !$success && !in_array($mode, ['dry', 'locked'], true),
            $success ? null : 'x', $success ? "\x1A\x45\xDF\xA3muxed" : ($mode === 'collision' ? 'other' : null),
            $success ? 'x' : null, $success ? null : 'x', $success ? 'x' : null,
            $success ? [OutputKind::TrashConsumed] : [], $success,
            in_array($mode, ['dry', 'locked'], true) ? '' : 'mkvmerge',
        ], [
            $result->isSuccess(), $outcome === null ? false : $outcome->wouldChange, $result->isRuntimeFailure(), $result->isFileSystemFailure(),
            is_file($source) ? file_get_contents($source) : null, is_file($destination) ? file_get_contents($destination) : null,
            is_file($archive) ? file_get_contents($archive) : null, is_file($sidecar) ? file_get_contents($sidecar) : null,
            is_file($trash) ? file_get_contents($trash) : null, $outcome === null ? [] : array_column($outcome->outputs, 'kind'),
            $outcome === null ? false : $outcome->changed, $run['muxer'],
        ]);
    }

    /** @return array<string, array{string}> */
    public static function embedTransfers(): array
    {
        return ['same-device' => ['same-device'], 'cross-device' => ['cross-device'], 'stream failure' => ['stream-failure'],
            'read-only' => ['read-only'], 'collision' => ['collision'], 'dry' => ['dry'], 'locked' => ['locked']];
    }

    public function testNameRefusalSkipsBeforeEmbeddingOrPreparingSidecars(): void
    {
        $installer = self::createMock(FileInstaller::class);
        $message = 'The new version cannot be installed';
        $installer->expects(self::once())->method('planNewVersionPath')
            ->with(self::isInstanceOf(TaskRunFile::class), 'mkv')->willReturn(Result::fileSystemFailure($message));
        $embedder = self::createMock(SubtitleEmbedderUsingMkvMerge::class);
        $embedder->expects(self::never())->method('embed');
        $ffmpeg = self::createMock(SubtitleEmbedderUsingFfmpeg::class);
        $ffmpeg->expects(self::never())->method('embed');
        $reader = self::createMock(SubtitleFileReader::class);
        $reader->expects(self::never())->method('readFile');
        $this->taskRunOptions->initialize(['convert_to_mkv' => true]);
        $video = $this->touch('Movie.mp4');
        $sidecar = $this->touch('Movie.en.srt');
        $task = new EmbedSubtitles(
            $this->config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new SidecarSubtitleScanner(),
            new SubtitleTrackFactory(),
            self::createStub(TaskRunFileFactory::class),
            $embedder,
            $ffmpeg,
            $installer,
            self::createStub(TempPathProvider::class),
            self::createStub(TrashPathProvider::class),
            $reader,
            self::createStub(SubtitleCleaner::class),
            $this->taskRunOptions,
            $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::sameDevice()),
            new LanguageUtils(),
            SubtitleEmbedPlanAdmissionFactory::withoutPlan(),
            new LanguageMatcher(new LanguageUtils()),
            CueListLoaderFactory::real(),
            new TextLanguageDetector(new SubtitleTextStripper(), new LanguageVocabulary()),
            $this->mediaInfo,
            self::extensionGroups(),
            new SubtitleContentHash(),
        );

        $result = $task->processItem(new TaskRunFile($video));

        // The batch processor skips a file whose failure holds a refused name in its cause.
        self::assertTrue($result->isFailure());
        self::assertSame($message, $result->getCause()?->getMessage());
        self::assertSame('x', file_get_contents($video));
        self::assertSame('x', file_get_contents($sidecar));
    }

    /** What the embedder says of the first frames an MKV leaves out. */
    private string $leadNote = '';

    private function task(): EmbedSubtitles
    {
        $taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        $taskRunFileFactory->method('createSubtitleFile')->willReturn(self::createStub(SubtitleFile::class));

        $planningInstaller = self::createStub(FileInstaller::class);
        $planningInstaller->method('planNewVersionPath')->willReturn(Result::success());

        return new EmbedSubtitles(
            $this->config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new SidecarSubtitleScanner(),
            new SubtitleTrackFactory(),
            $taskRunFileFactory,
            self::createStub(SubtitleEmbedderUsingMkvMerge::class),
            self::createStub(SubtitleEmbedderUsingFfmpeg::class),
            $planningInstaller,
            self::createStub(TempPathProvider::class),
            self::createStub(TrashPathProvider::class),
            self::createStub(SubtitleFileReader::class),
            self::createStub(SubtitleCleaner::class),
            $this->taskRunOptions,
            $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::sameDevice()),
            new LanguageUtils(),
            SubtitleEmbedPlanAdmissionFactory::withoutPlan(),
            new LanguageMatcher(new LanguageUtils()),
            CueListLoaderFactory::real(),
            new TextLanguageDetector(new SubtitleTextStripper(), new LanguageVocabulary()),
            $this->mediaInfo,
            self::extensionGroups(),
            new SubtitleContentHash(),
        );
    }

    /** The extension groups as a fresh install has them. */
    private static function extensionGroups(): ExtensionGroupService
    {
        $groups = self::createStub(ExtensionGroupService::class);
        $groups->method('getMergedGroups')->willReturn(ExtensionGroupDefaults::merge([]));

        return $groups;
    }

    private function item(string $path): TaskRunFile
    {
        return new TaskRunFile($path);
    }

    private function touch(string $name): string
    {
        $path = $this->tmp . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, 'x');
        return $path;
    }

    /**
 * `subtitle_extensions` decides which sidecars are even seen. The dry-run gate sits right after
 * the scan and names the count, so it reports exactly what the option selected.
 *
 * @param array<string, mixed> $options
 */
    private function wouldEmbedCount(array $options): string
    {
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->taskRunOptions->initialize($options);

        $video = $this->touch('Movie.mkv');
        $this->touch('Movie.en.srt');
        $this->touch('Movie.en.sup');

        return $this->task()->processItem($this->item($video))->getValue()->report->summary ?? '';
    }

    /**
 * The default was the one comma-string among the codebase's `tag-input` defaults;
 * it is a list now, like the rest. Same three extensions either way.
 */
    public function testTheDefaultSubExtsFindsSrtAndSupSidecars(): void
    {
        self::assertStringContainsString('Would embed 2 subtitles', $this->wouldEmbedCount([]));
    }

    public function testNarrowingSubExtsIgnoresTheSidecarsItDropped(): void
    {
        self::assertStringContainsString(
            'Would embed 1 subtitle',
            $this->wouldEmbedCount(['subtitle_extensions' => ['srt']]),
            'asking for srt only must leave the .sup behind',
        );
    }

    /**
 * A CLI `--option subtitle_extensions=srt,ass` is not valid JSON, so it arrives as a raw string
 * rather than a list. That is why resolveExts() still accepts one.
 */
    /** An `@group` in the list expands, so `@subtitle` finds both sidecars as the default does. */
    public function testASubExtsGroupExpandsToItsExtensions(): void
    {
        self::assertStringContainsString('Would embed 2 subtitles', $this->wouldEmbedCount(['subtitle_extensions' => ['@subtitle']]));
    }

    public function testSubExtsStillAcceptsACommaStringFromTheCli(): void
    {
        self::assertStringContainsString(
            'Would embed 1 subtitle',
            $this->wouldEmbedCount(['subtitle_extensions' => 'srt,ass']),
            'a comma string must select the same way a list does',
        );
    }

    public function testSkipsOtherContainerWithoutConversion(): void
    {
        $result = $this->task()->processItem($this->item($this->touch('Movie.avi')));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame(NameMark::fromStars('Only MKV, MP4, and M4V can keep their container. Turn on *Convert Video to MKV* for this video'), $outcome->report?->summary);
        self::assertSame('Skipped: Only MKV, MP4, and M4V can keep their container. Turn on ' . NameMark::of('Convert Video to MKV') . ' for this video.', $result->getMessage());
        self::assertSame(\App\Core\Models\LogLevel::Info, $result->getLogLevel());
        self::assertSame('EmbedSubtitles', $result->getCategory());
    }

    public function testSkipsAudioEvenWhenConversionIsEnabled(): void
    {
        $this->taskRunOptions->initialize(['convert_to_mkv' => true]);
        $result = $this->task()->processItem($this->item($this->touch('Movie.mp3')));

        self::assertTrue(self::outcome($result)->isSkipped());
        self::assertStringContainsString('video files only', $result->getMessage());
    }

    public function testSkipsWhenNoSidecars(): void
    {
        $video = $this->touch('Movie.mkv');
        $result = $this->task()->processItem($this->item($video));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
    }

    /** A folder that cannot be listed fails its video with the reason, and is not a video without subtitle files. */
    public function testAFolderThatCannotBeListedFailsTheVideoWithTheReason(): void
    {
        $result = $this->task()->processItem($this->item($this->tmp . '/gone/Movie.mkv'));

        self::assertTrue($result->isFailure());
        self::assertSame('Could not look for subtitle files beside the video', $result->getMessage());
        self::assertStringContainsString('The folder could not be listed', (string) $result->getCause()?->getMessage());
    }


    public function testDryRunDoesNotEmbed(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(true);
        $video = $this->touch('Movie.mkv');
        $this->touch('Movie.en.srt');

        self::assertTrue($this->task()->processItem($this->item($video))->getValue()->wouldChange);
        // sidecar untouched
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Movie.en.srt');
    }

    public function testDryRunNamesTheContainerChangeWhenEnabled(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->taskRunOptions->initialize(['convert_to_mkv' => true]);
        $video = $this->touch('Movie.mp4');
        $this->touch('Movie.en.sup');

        $result = $this->task()->processItem($this->item($video));

        self::assertTrue($result->isSuccess());
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertTrue($result->getValue()->wouldChange);
        self::assertStringContainsString('convert to MKV', $result->getValue()->report->summary ?? '');
        self::assertFileExists($video);
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Movie.en.sup');
    }

    public function testTranscodesNonUtf8TextSidecarBeforeEmbedding(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(false);
        $video = $this->touch('Movie.mkv');
        file_put_contents($this->tmp . DIRECTORY_SEPARATOR . 'Movie.en.srt', "1\n00:00:01,000 --> 00:00:02,000\nCaf\xe9\n"); // CP1252 é

        // A separate process temp dir so the transcoded copy is distinct from the source.
        $procDir = $this->tmp . DIRECTORY_SEPARATOR . 'proc';
        mkdir($procDir, 0777, true);
        $videoTemp = $procDir . DIRECTORY_SEPARATOR . 'Movie.mkv_tmp';
        file_put_contents($videoTemp, 'muxed');

        $tempPathProvider = self::createStub(TempPathProvider::class);
        $tempPathProvider->method('getProcessTempDir')->willReturn($procDir);
        $trashPathProvider = self::createStub(TrashPathProvider::class);
        $trashPathProvider->method('getTrashFile')->willReturnCallback(fn(string $p): Result => Result::successWithString($this->tmp . DIRECTORY_SEPARATOR . 'trash' . DIRECTORY_SEPARATOR . basename($p)));

        // The reader reports the file as needing conversion; every SubtitleFile mock
        // echoes back the path it was built from.
        $reader = self::createStub(SubtitleFileReader::class);
        $reader->method('readFile')->willReturn(Result::success());
        $taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        $taskRunFileFactory->method('createSubtitleFile')->willReturnCallback(function (string $p): SubtitleFile {
            $sf = self::createStub(SubtitleFile::class);
            $sf->method('getRealPath')->willReturn($p);
            $sf->method('isModified')->willReturn(true);
            $sf->method('getContents')->willReturn("1\n00:00:01,000 --> 00:00:02,000\nCafé\n");
            return $sf;
        });

        $captured = null;
        $embedder = self::createStub(SubtitleEmbedderUsingMkvMerge::class);
        $embedder->method('embed')->willReturnCallback(function (TaskRunFile $taskRunFile, SubtitleTrackCollection $collection) use (&$captured, $videoTemp): Result {
            $captured = $collection;
            // The embedder reports the path it wrote. The task installs THAT, rather than
            // recomputing a name it can no longer predict.
            return Result::successWithString($videoTemp);
        });

        $installer = self::createStub(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());
        $installer->method('installNewVersion')->willReturn(
            Result::successWithObject(FileReplacement::make($video, $video, null)),
        );

        $task = new EmbedSubtitles(
            $this->config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new SidecarSubtitleScanner(),
            new SubtitleTrackFactory(),
            $taskRunFileFactory,
            $embedder,
            self::createStub(SubtitleEmbedderUsingFfmpeg::class),
            $installer,
            $tempPathProvider,
            $trashPathProvider,
            $reader,
            self::createStub(SubtitleCleaner::class),
            $this->taskRunOptions,
            $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::sameDevice()),
            new LanguageUtils(),
            SubtitleEmbedPlanAdmissionFactory::withoutPlan(),
            new LanguageMatcher(new LanguageUtils()),
            CueListLoaderFactory::real(),
            new TextLanguageDetector(new SubtitleTextStripper(), new LanguageVocabulary()),
            $this->mediaInfo,
            self::extensionGroups(),
            new SubtitleContentHash(),
        );

        $result = $task->processItem($this->item($video));
        self::assertTrue($result->isSuccess());

        // The embedded track points at the UTF-8 temp copy (under the process temp
        // dir), not the raw CP1252 source.
        self::assertInstanceOf(SubtitleTrackCollection::class, $captured);
        $paths = [];
        foreach ($captured as $track) {
            $paths[] = $track->getSubtitleFile()->getRealPath();
        }
        self::assertCount(1, $paths);
        self::assertStringStartsWith($procDir, $paths[0]);
        self::assertFileDoesNotExist($paths[0]);
    }

    public function testCleaningPassRunsWhenEnabled(): void
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn(false);
        // What the adapter seeds for a run whose merged options enable cleaning.
        $this->taskRunOptions->initialize(['clean_subtitle_text' => true]);

        $video = $this->touch('Movie.mkv');
        $this->touch('Movie.en.srt');

        $procDir = $this->tmp . DIRECTORY_SEPARATOR . 'proc';
        mkdir($procDir, 0777, true);
        $videoTemp = $procDir . DIRECTORY_SEPARATOR . 'Movie.mkv_tmp';
        file_put_contents($videoTemp, 'muxed');

        $tempPathProvider = self::createStub(TempPathProvider::class);
        $tempPathProvider->method('getProcessTempDir')->willReturn($procDir);
        $trashPathProvider = self::createStub(TrashPathProvider::class);
        $trashPathProvider->method('getTrashFile')->willReturnCallback(fn(string $p): Result => Result::successWithString($this->tmp . DIRECTORY_SEPARATOR . 'trash' . DIRECTORY_SEPARATOR . basename($p)));

        $reader = self::createStub(SubtitleFileReader::class);
        $reader->method('readFile')->willReturn(Result::success());
        $taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        $taskRunFileFactory->method('createSubtitleFile')->willReturnCallback(function (string $p): SubtitleFile {
            $sf = self::createStub(SubtitleFile::class);
            $sf->method('getRealPath')->willReturn($p);
            $sf->method('isModified')->willReturn(false); // already UTF-8. But cleaning still forces a temp
            $sf->method('getContents')->willReturn("clean me\n");
            return $sf;
        });

        $embedder = self::createStub(SubtitleEmbedderUsingMkvMerge::class);
        $embedder->method('embed')->willReturn(Result::successWithString($videoTemp));
        $installer = self::createStub(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());
        $installer->method('installNewVersion')->willReturn(
            Result::successWithObject(FileReplacement::make($video, $video, null)),
        );

        $received = null;
        $cleaner = $this->createMock(SubtitleCleaner::class);
        $cleaner->expects($this->once())->method('cleanSubtitle')->willReturnCallback(
            function (SubtitleFile $file, ?SubtitleCleaningOptions $options = null) use (&$received): Result {
                $received = $options;

                return Result::success();
            },
        );

        $task = new EmbedSubtitles(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new SidecarSubtitleScanner(),
            new SubtitleTrackFactory(),
            $taskRunFileFactory,
            $embedder,
            self::createStub(SubtitleEmbedderUsingFfmpeg::class),
            $installer,
            $tempPathProvider,
            $trashPathProvider,
            $reader,
            $cleaner,
            $this->taskRunOptions,
            $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::sameDevice()),
            new LanguageUtils(),
            SubtitleEmbedPlanAdmissionFactory::withoutPlan(),
            new LanguageMatcher(new LanguageUtils()),
            CueListLoaderFactory::real(),
            new TextLanguageDetector(new SubtitleTextStripper(), new LanguageVocabulary()),
            $this->mediaInfo,
            self::extensionGroups(),
            new SubtitleContentHash(),
        );

        self::assertTrue($task->processItem($this->item($video))->isSuccess());

        // The run's options reach the cleaner, so the language gate is the run's to set.
        self::assertInstanceOf(SubtitleCleaningOptions::class, $received);
        self::assertSame(['en', 'enm', 'und'], $received->languages, 'the gate is on unless the run turns it off');
    }

    /**
     * A full run with every collaborator answering success. The sidecars are real files, so
     * the scan, the language filter and the trash act on disk.
     *
     * `$planned` names sidecars an Edit Subtitles plan embeds, each with its language.
     *
     * @param array<string, mixed> $options
     * @param list<string> $sidecars
     * @param array<string, string> $planned
     * @param array<string, string> $contents
     * @return array{result: Result<mixed>, tracks: SubtitleTrackCollection, keepExisting: bool, muxer: string, installedExtension: ?string, file: TaskRunFile}
     */
    private function embedRun(
        array $options,
        array $sidecars,
        string $videoExtension = 'mkv',
        bool $renameOnInstall = false,
        array $planned = [],
        ?\App\Core\Files\FileTransfer $transfer = null,
        bool $realInstall = false,
        bool $dryRun = false,
        bool $deniedClaim = false,
        string $outputState = 'valid',
        array $contents = [],
        ?LoggerInterface $logger = null,
        ?CueListLoader $cueLoader = null,
        bool $keepsContainer = false,
        bool $holds = false,
    ): array {
        $this->runOptions->method('isDryRun')->willReturn($dryRun);
        $this->taskRunOptions->initialize($options);

        $video = $this->touch('Movie.' . $videoExtension);
        foreach ($sidecars as $sidecar) {
            $path = $this->touch($sidecar);
            if (isset($contents[$sidecar])) {
                file_put_contents($path, $contents[$sidecar]);
            }
        }
        $procDir = $this->tmp . DIRECTORY_SEPARATOR . 'proc';
        mkdir($procDir, 0777, true);
        $videoTemp = $procDir . DIRECTORY_SEPARATOR . 'Movie.' . $videoExtension . '_tmp';
        file_put_contents($videoTemp, $realInstall ? "\x1A\x45\xDF\xA3muxed" : 'muxed');
        if ($outputState === 'empty') {
            file_put_contents($videoTemp, '');
        } elseif ($outputState === 'missing') {
            unlink($videoTemp);
        }

        $tempPathProvider = self::createStub(TempPathProvider::class);
        $tempPathProvider->method('getProcessTempDir')->willReturn($procDir);
        $trashPathProvider = self::createStub(TrashPathProvider::class);
        $trashPathProvider->method('getTrashFile')->willReturnCallback(fn(string $p): Result => Result::successWithString($this->tmp . DIRECTORY_SEPARATOR . 'trash' . DIRECTORY_SEPARATOR . basename($p)));
        $reader = self::createStub(SubtitleFileReader::class);
        $reader->method('readFile')->willReturn(Result::success());
        $taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        $taskRunFileFactory->method('createSubtitleFile')->willReturnCallback(function (string $p): SubtitleFile {
            $sf = self::createStub(SubtitleFile::class);
            $sf->method('getRealPath')->willReturn($p);
            $sf->method('isModified')->willReturn(false);
            return $sf;
        });

        $captured = new SubtitleTrackCollection();
        $keepExisting = null;
        $muxer = '';
        $installedExtension = null;
        $embedder = self::createStub(SubtitleEmbedderUsingMkvMerge::class);
        $embedder->method('embed')->willReturnCallback(
            function (TaskRunFile $taskRunFile, SubtitleTrackCollection $collection, bool $keep = false) use (&$captured, &$keepExisting, &$muxer, $videoTemp, $outputState): Result {
                $captured = $collection;
                $keepExisting = $keep;
                $muxer = 'mkvmerge';
                return $outputState === 'embed-fail' ? Result::commandFailure('tool detail') : Result::successWithString($videoTemp);
            },
        );
        $embedder->method('leadNote')->willReturnCallback(fn(): string => $this->leadNote);
        $embedder->method('addedTrackCount')->willReturnCallback(
            fn(SubtitleTrackCollection $collection): Result => $this->addedTracks ?? Result::successWithInt(count($collection)),
        );
        $embedder->method('tracksIn')->willReturnCallback(function (string $path): Result {
            $languages = $this->idxLanguages[basename($path)] ?? [''];

            return $languages === [] ? Result::commandFailure('exit 2') : Result::successWithArray(array_map(
                static fn(string $language, int $id): array => ['id' => $id, 'language' => $language],
                $languages,
                array_keys($languages),
            ));
        });
        $ffmpegEmbedder = self::createStub(SubtitleEmbedderUsingFfmpeg::class);
        $ffmpegEmbedder->method('embed')->willReturnCallback(
            function (TaskRunFile $taskRunFile, SubtitleTrackCollection $collection, bool $keep = false, bool $preserve = false) use (&$captured, &$keepExisting, &$muxer, $videoTemp, $outputState): Result {
                self::assertTrue($preserve);
                $captured = $collection;
                $keepExisting = $keep;
                $muxer = 'ffmpeg';
                return $outputState === 'embed-fail' ? Result::commandFailure('tool detail') : Result::successWithString($videoTemp);
            },
        );
        $installer = self::createStub(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());
        $installer->method('installNewVersion')->willReturnCallback(
            function (TaskRunFile $taskRunFile, string $tempFile, ?string $forcedExtension = null) use (&$installedExtension, $sidecars, $renameOnInstall, $outputState): Result {
                if ($taskRunFile->holdsOutput()) {
                    self::assertTrue($taskRunFile->holdOutput(new HeldOutput($tempFile, $taskRunFile->getRealPath()))->isSuccess());
                }
                if ($outputState === 'install-fail') {
                    return Result::fileSystemFailure('tool detail');
                }
                if ($outputState === 'no-replacement') {
                    return Result::success();
                }
                $installedExtension = $forcedExtension;
                if (!$renameOnInstall) {
                    return Result::successWithObject(FileReplacement::make(
                        $taskRunFile->getRealPath(),
                        $taskRunFile->getRealPath(),
                        null,
                    ));
                }
                $newStem = 'Movie [CMv1]';
                foreach ($sidecars as $sidecar) {
                    rename(
                        $this->tmp . DIRECTORY_SEPARATOR . $sidecar,
                        $this->tmp . DIRECTORY_SEPARATOR . $newStem . substr($sidecar, strlen('Movie')),
                    );
                }
                $installedVideo = $this->tmp . DIRECTORY_SEPARATOR . $newStem . '.' . ($forcedExtension ?? $taskRunFile->getExtension());
                return Result::successWithObject(FileReplacement::make($taskRunFile->getRealPath(), $installedVideo, null));
            },
        );

        if ($realInstall) {
            mkdir($this->tmp . '/archive');
            $installer = $this->taskFileInstaller(
                $this->tmp . '/Movie [installed].mkv',
                $this->tmp . '/archive/Movie.' . $videoExtension,
                $this->runOptions,
                $transfer ?? FileTransferFactory::sameDevice(),
                new \Tests\Support\LedgeredOutputTempPaths($videoTemp),
            );
        }

        $task = new EmbedSubtitles(
            $this->config,
            $logger ?? self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new SidecarSubtitleScanner(),
            new SubtitleTrackFactory(),
            $taskRunFileFactory,
            $embedder,
            $ffmpegEmbedder,
            $installer,
            $tempPathProvider,
            $trashPathProvider,
            $reader,
            self::createStub(SubtitleCleaner::class),
            $this->taskRunOptions,
            $this->guardedTransfer(sys_get_temp_dir(), $transfer ?? FileTransferFactory::sameDevice()),
            new LanguageUtils(),
            $planned === [] ? SubtitleEmbedPlanAdmissionFactory::withoutPlan() : $this->planAdmission($video, $planned, $keepsContainer),
            new LanguageMatcher(new LanguageUtils()),
            $cueLoader ?? CueListLoaderFactory::real(),
            new TextLanguageDetector(new SubtitleTextStripper(), new LanguageVocabulary()),
            $this->mediaInfo,
            self::extensionGroups(),
            new SubtitleContentHash(),
        );

        $file = $this->item($video);
        $file->setHoldsOutput($holds);
        if ($deniedClaim) {
            $this->denyMutation($task, $file);
        }
        return [
            'result' => $task->processItem($file),
            'tracks' => $captured,
            'keepExisting' => $keepExisting === true,
            'muxer' => $muxer,
            'installedExtension' => $installedExtension,
            'file' => $file,
        ];
    }

    /**
     * With Always Wait the new video waits, and the subtitle files stay in the folder with the
     * trash path Accept sends each one to, a VobSub index with its `.sub`.
     */
    public function testAnEmbedThatWaitsLeavesTheSubtitleFilesWhereTheyAre(): void
    {
        $this->idxLanguages = ['Movie.de.idx' => ['de']];
        $run = $this->embedRun(['subtitle_extensions' => ['srt', 'idx']], ['Movie.en.srt', 'Movie.de.idx', 'Movie.de.sub'], contents: ['Movie.de.idx' => self::twoLanguages(3, 0)], holds: true);

        $outcome = self::outcome($run['result']);
        self::assertTrue($outcome->isStaged());
        self::assertSame([], $outcome->outputs, 'Nothing is declared before Accept.');
        self::assertSame(StagedFileRole::Replacement, $outcome->stagedFiles[0]->role);
        self::assertEqualsCanonicalizing(['Movie.en.srt', 'Movie.de.idx'], array_map(static fn(EmbeddedSidecar $file): string => basename($file->path), $outcome->stagedFiles[0]->embeddedFiles), 'Accept moves the check of each file into its track.');
        $archives = array_slice($outcome->stagedFiles, 1);
        self::assertEqualsCanonicalizing(['Movie.en.srt', 'Movie.de.idx', 'Movie.de.sub'], array_map(static fn(StagedFile $file): string => basename($file->tempPath), $archives));
        foreach ($archives as $archive) {
            self::assertSame([StagedFileRole::Archive, OutputKind::TrashConsumed], [$archive->role, $archive->kind]);
            self::assertFileExists($archive->tempPath, 'It stays until Accept.');
            self::assertNotNull($archive->sourceStamp(), 'Accept tells a file that changed since.');
        }
    }

    public function testAnEmbedThatWaitsAndKeepsTheFilesSendsNoneToTheTrash(): void
    {
        $outcome = self::outcome($this->embedRun(['keep_subtitle_files' => true], ['Movie.en.srt'], holds: true)['result']);

        self::assertSame([StagedFileRole::Replacement], array_map(static fn(StagedFile $file): StagedFileRole => $file->role, $outcome->stagedFiles));
    }

    /** @param array<string, string> $planned */
    private function planAdmission(string $video, array $planned, bool $keepsContainer = false): SubtitleEmbedPlanAdmission
    {
        clearstatcache();
        $files = [];
        foreach ($planned as $name => $language) {
            $path = $this->tmp . DIRECTORY_SEPARATOR . $name;
            $files[] = ['path' => $path, 'fingerprint' => ['size' => (int) filesize($path), 'mtime' => (int) filemtime($path)], 'language' => $language];
        }
        $plan = SubtitleEmbedPlan::fromArray(['version' => 1, 'entries' => [[
            'video_id' => 1,
            'path' => $video,
            'fingerprint' => ['size' => (int) filesize($video), 'mtime' => (int) filemtime($video)],
            'files' => $files,
            'keeps_container' => $keepsContainer,
        ]]]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());

        return SubtitleEmbedPlanAdmissionFactory::forPlan($plan->getValue());
    }

    /**
     * @return array<string, array{language: string, title: string}> keyed by sidecar basename
     */
    private static function embeddedTracks(SubtitleTrackCollection $tracks): array
    {
        $out = [];
        foreach ($tracks as $track) {
            $out[basename($track->getSubtitleFile()->getRealPath())] = ['language' => $track->getLanguage(), 'title' => $track->getTitle()];
        }
        ksort($out);

        return $out;
    }

    /** @param Result<mixed> $result */
    private static function outcome(Result $result): ProcessOutcome
    {
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    public function testMp4EmbedsTextAndKeepsItsContainerByDefault(): void
    {
        $run = $this->embedRun([], ['Movie.en.srt', 'Movie.en.sup'], 'mp4');

        self::assertSame('ffmpeg', $run['muxer']);
        self::assertNull($run['installedExtension']);
        self::assertSame(['Movie.en.srt'], array_keys(self::embeddedTracks($run['tracks'])));
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Movie.en.sup');
        self::assertTrue(self::outcome($run['result'])->changed);
    }

    /** An M4V is an MP4 by another name, so FFmpeg embeds its text subtitle and leaves its image subtitle beside it. */
    public function testM4vEmbedsTextWithFfmpegAndKeepsItsContainer(): void
    {
        $run = $this->embedRun([], ['Movie.en.srt', 'Movie.en.sup'], 'm4v');

        self::assertSame('ffmpeg', $run['muxer']);
        self::assertNull($run['installedExtension']);
        self::assertSame(['Movie.en.srt'], array_keys(self::embeddedTracks($run['tracks'])));
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Movie.en.sup');
        self::assertTrue(self::outcome($run['result'])->changed);
    }

    /** A MOV keeps no embedded subtitle QuickTime is sure to play, so it is embedded into only as the MKV it becomes. */
    public function testMovIsNotEmbeddedIntoWhileItKeepsItsContainer(): void
    {
        $run = $this->embedRun([], ['Movie.en.srt'], 'mov');

        self::assertTrue(self::outcome($run['result'])->isSkipped());
        self::assertSame('', $run['muxer']);
    }

    public function testMp4ImageSubtitleNeedsExplicitConversion(): void
    {
        $run = $this->embedRun([], ['Movie.en.sup'], 'mp4');

        self::assertTrue(self::outcome($run['result'])->isSkipped());
        self::assertSame('', $run['muxer']);
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Movie.en.sup');
    }

    public function testMp4CanConvertToMkvWhenExplicitlyEnabled(): void
    {
        $run = $this->embedRun(['convert_to_mkv' => true], ['Movie.en.sup'], 'mp4');

        self::assertSame('mkvmerge', $run['muxer']);
        self::assertSame('mkv', $run['installedExtension']);
        self::assertTrue(self::outcome($run['result'])->changed);
        $report = self::outcome($run['result'])->report;
        self::assertNotNull($report);
        self::assertStringContainsString('converted to MKV', $report->summary);
    }

    /** An H.265 MP4 can hold frames before its first keyframe, which mkvmerge leaves out. The row says so. */
    public function testTheRowSaysHowManyFramesTheMkvLeavesOut(): void
    {
        $this->leadNote = 'The original does not start on a keyframe, so the MKV leaves out its first 206 frames, which no player can show.';

        self::assertStringContainsString($this->leadNote, (string) json_encode(self::outcome($this->embedRun(['convert_to_mkv' => true], ['Movie.en.srt'], 'mp4')['result'])->report));
    }

    /** An MP4 that keeps its container keeps those frames, so its row says nothing of them. */
    public function testAnMp4ThatStaysAnMp4LeavesNoFrameOut(): void
    {
        $this->leadNote = 'The original does not start on a keyframe.';

        self::assertStringNotContainsString($this->leadNote, (string) json_encode(self::outcome($this->embedRun([], ['Movie.en.srt'], 'mp4')['result'])->report));
    }

    /** Edit Subtitles converts an AVI and leaves the MP4 beside it as it is, in one run. */
    public function testAPlannedMp4KeepsItsContainerInARunThatConverts(): void
    {
        $run = $this->embedRun(['convert_to_mkv' => true], ['Movie.en.srt'], 'mp4', planned: ['Movie.en.srt' => 'en'], keepsContainer: true);

        self::assertSame('ffmpeg', $run['muxer']);
        self::assertNull($run['installedExtension']);
        self::assertTrue(self::outcome($run['result'])->changed);
    }

    public function testAPlannedAviBecomesAnMkv(): void
    {
        $run = $this->embedRun(['convert_to_mkv' => true], ['Movie.en.srt'], 'avi', planned: ['Movie.en.srt' => 'en']);

        self::assertSame('mkvmerge', $run['muxer']);
        self::assertSame('mkv', $run['installedExtension']);
    }

    /** mkvmerge cannot read a MOV's QuickTime subtitles, and this task stages nothing for review. */
    public function testAConversionThatWouldLoseATrackChangesNothing(): void
    {
        $this->videoTextTracks = [new MediaInfoText(streamOrder: 1, format: 'Timed Text')];

        $this->converted = new MediaInfoRecord(textTracks: [new MediaInfoText(streamOrder: 2, format: 'UTF-8')]);

        $run = $this->embedRun(['convert_to_mkv' => true], ['Movie.en.srt'], 'mov', planned: ['Movie.en.srt' => 'en']);

        self::assertTrue($run['result']->isFailure());
        self::assertSame(NameMark::fromStars("The MKV would hold fewer tracks than the video, so nothing was changed\nmkvmerge left out 1 subtitle track. Run *Convert to MKV* on this video instead. Its MKV waits in *Staged Files* for you to check, and once you accept it, the subtitles can be embedded into it."), $run['result']->getMessage());
        self::assertNull($run['installedExtension']);
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Movie.en.srt');
    }

    /** A VobSub index adds a track for each of its languages, which must not stand in for a lost track of the video. */
    public function testASubtitleFileWithTwoLanguagesHidesNoLostTrack(): void
    {
        $this->videoTextTracks = [new MediaInfoText(streamOrder: 1, format: 'Timed Text')];
        $this->converted = new MediaInfoRecord(textTracks: array_fill(0, 2, new MediaInfoText(streamOrder: 2, format: 'VobSub')));
        $this->addedTracks = Result::successWithInt(2);

        $run = $this->embedRun(['convert_to_mkv' => true, 'subtitle_extensions' => ['idx']], ['Movie.en.idx', 'Movie.en.sub'], 'mov');

        self::assertTrue($run['result']->isFailure());
        self::assertStringContainsString('mkvmerge left out 1 subtitle track.', $run['result']->getMessage());
        self::assertNull($run['installedExtension']);
        self::assertFileExists($this->tmp . '/Movie.en.idx');
        self::assertFileExists($this->tmp . '/Movie.en.sub');
        self::assertFileDoesNotExist($this->tmp . '/proc/Movie.mov_tmp');
    }

    /**
     * Each language of a VobSub file is a track of its own, with its language from the index, the
     * name a track of that language gets, and the flags of the file's name.
     */
    public function testEachLanguageOfAVobSubFileIsATrackWithItsNameAndFlags(): void
    {
        $this->idxLanguages = ['Movie.en.forced.idx' => ['en', 'fr', '']];

        $run = $this->embedRun(['subtitle_extensions' => ['idx']], ['Movie.en.forced.idx', 'Movie.en.forced.sub']);

        self::assertSame(
            [[0, 'en', 'English (Forced)', true, false], [1, 'fr', 'French (Forced)', true, false], [2, '', '', true, false]],
            array_map(static fn(SubtitleTrack $track): array => [$track->getFileTrackId(), $track->getLanguage(), $track->getTitle(), $track->isForced(), $track->isDefault()], $run['tracks']->toArray()),
        );
        self::assertSame('Embedded 3 subtitles', self::outcome($run['result'])->report?->summary);
        self::assertFileDoesNotExist($this->tmp . '/Movie.en.forced.idx');
        self::assertFileDoesNotExist($this->tmp . '/Movie.en.forced.sub');
    }

    /** The name decides for a file with one language, and a file whose name has none takes the one the index names. */
    public function testTheNameDecidesOnlyForAVobSubFileWithOneLanguage(): void
    {
        $this->idxLanguages = ['Movie.de.idx' => ['en'], 'Movie.idx' => ['fr']];

        $run = $this->embedRun(['subtitle_extensions' => ['idx']], ['Movie.de.idx', 'Movie.de.sub', 'Movie.idx', 'Movie.sub']);

        self::assertSame(
            ['Movie.de.idx' => ['language' => 'de', 'title' => 'German'], 'Movie.idx' => ['language' => 'fr', 'title' => 'French']],
            self::embeddedTracks($run['tracks']),
        );
    }

    /**
     * Subtitle Languages to Embed looks at each language of the file. The file stays beside the
     * video while a language of it is in no video, and the run names that language.
     */
    public function testALanguageLeftOutKeepsTheVobSubFileAndIsNamed(): void
    {
        $this->idxLanguages = ['Movie.idx' => ['en', 'fr']];

        $run = $this->embedRun(['subtitle_extensions' => ['idx', 'srt'], 'languages' => ['en']], ['Movie.idx', 'Movie.sub', 'Movie.en.srt'], contents: ['Movie.idx' => self::twoLanguages(3, 2), 'Movie.sub' => 'pictures']);

        self::assertSame([0, null], array_map(static fn(SubtitleTrack $track): ?int => $track->getFileTrackId(), $run['tracks']->toArray()));
        $outcome = self::outcome($run['result']);
        self::assertSame('Embedded 2 subtitles', $outcome->report?->summary);
        self::assertContains('Left out of Movie.idx: French. The file stays beside the video, because it holds that language.', self::detailTexts($outcome));
        self::assertFileExists($this->tmp . '/Movie.idx');
        self::assertFileExists($this->tmp . '/Movie.sub');
        self::assertFileDoesNotExist($this->tmp . '/Movie.en.srt');
        self::assertSame(['Movie.en.srt'], array_map(static fn(OutputFile $output): string => basename($output->path), $outcome->outputs));
    }

    /** A later run embeds only the language the video lacks, and then the file goes to the trash. */
    public function testALaterRunEmbedsOnlyTheRestOfAVobSubFile(): void
    {
        $this->idxLanguages = ['Movie.idx' => ['en', 'fr']];
        $this->videoTextTracks = [self::vobSub('en', 3)];

        $run = $this->embedRun(['subtitle_extensions' => ['idx']], ['Movie.idx', 'Movie.sub'], contents: ['Movie.idx' => self::twoLanguages(3, 2)]);

        self::assertSame([[1, 'fr']], array_map(static fn(SubtitleTrack $track): array => [$track->getFileTrackId(), $track->getLanguage()], $run['tracks']->toArray()));
        self::assertContains('Already embedded: Movie.idx (English)', self::detailTexts(self::outcome($run['result'])));
        self::assertFileDoesNotExist($this->tmp . '/Movie.idx');
        self::assertFileDoesNotExist($this->tmp . '/Movie.sub');
    }

    /** @return iterable<string, array{bool, list<MediaInfoText>, bool}> */
    public static function repeatedRuns(): iterable
    {
        yield 'the tracks are kept' => [true, [self::vobSub('en', 3), self::vobSub('de', 8)], true];
        yield 'the tracks are replaced and the video holds only what the run embeds' => [false, [self::vobSub('en', 3)], true];
        yield 'the tracks are replaced and the video holds another one' => [false, [self::vobSub('en', 3), self::vobSub('de', 8)], false];
    }

    /**
     * The same run again, as a schedule repeats it, embeds nothing while the file waits with a left
     * out language.
     *
     * @param list<MediaInfoText> $held
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('repeatedRuns')]
    public function testTheSameRunAgainEmbedsNothingTwice(bool $keepsTracks, array $held, bool $skipped): void
    {
        $this->idxLanguages = ['Movie.idx' => ['en', 'fr']];
        $this->videoTextTracks = $held;

        $run = $this->embedRun(['subtitle_extensions' => ['idx'], 'languages' => ['en'], 'keep_existing_subtitles' => $keepsTracks], ['Movie.idx', 'Movie.sub'], contents: ['Movie.idx' => self::twoLanguages(3, 2)]);

        self::assertSame($skipped ? 0 : 1, count($run['tracks']));
        self::assertFileExists($this->tmp . '/Movie.idx');
        if ($skipped) {
            $outcome = self::outcome($run['result']);
            self::assertSame('The video already carries every subtitle this run would embed', $outcome->report?->summary);
            self::assertContains('Left out of Movie.idx: French. The file stays beside the video, because it holds that language.', self::detailTexts($outcome));
        }
    }

    /** Each track is recorded with its own language and with the content the New Subtitles page keeps of the pair. */
    public function testTheTracksOfAVobSubFileAreRecordedWithTheHashOfThePair(): void
    {
        $this->idxLanguages = ['Movie.en.idx' => ['en', 'fr']];

        $run = $this->embedRun(['subtitle_extensions' => ['idx', 'srt']], ['Movie.en.idx', 'Movie.en.sub', 'Movie.fr.srt'], contents: ['Movie.en.idx' => 'index', 'Movie.en.sub' => 'pictures', 'Movie.fr.srt' => self::THREE_CUES]);

        $pair = SubtitleContentHash::ofBytes('indexpictures');
        self::assertSame(
            [['Movie.en.idx', 'en', $pair, true], ['Movie.en.idx', 'fr', $pair, true], ['Movie.fr.srt', 'fr', SubtitleContentHash::ofBytes(self::THREE_CUES), false]],
            array_map(static fn(EmbeddedSidecar $sidecar): array => [basename($sidecar->path), $sidecar->language, $sidecar->contentHash, $sidecar->ofSeveral], EmbeddedTrackFacts::of($run['file'])->sidecars),
        );
    }

    /** An index mkvmerge cannot list says nothing of its languages, so nothing is embedded by a guess. */
    public function testAVobSubFileWhoseLanguagesCannotBeReadChangesNothing(): void
    {
        $this->idxLanguages = ['Movie.idx' => []];

        $run = $this->embedRun(['subtitle_extensions' => ['idx']], ['Movie.idx', 'Movie.sub']);

        self::assertTrue($run['result']->isFailure());
        self::assertStringStartsWith("Could not read the languages of a VobSub file, so nothing was changed\n", $run['result']->getMessage());
        self::assertFileExists($this->tmp . '/Movie.idx');
    }

    /** A file whose name says a language the run does not ask for keeps no other file out of the video, readable or not. */
    public function testAnUnreadableVobSubFileInAnotherLanguageIsLeftAlone(): void
    {
        $this->idxLanguages = ['Movie.fr.idx' => []];

        $run = $this->embedRun(['subtitle_extensions' => ['idx', 'srt'], 'languages' => ['en']], ['Movie.fr.idx', 'Movie.fr.sub', 'Movie.en.srt']);

        self::assertSame(['Movie.en.srt'], array_keys(self::embeddedTracks($run['tracks'])));
        self::assertFileExists($this->tmp . '/Movie.fr.idx');
        self::assertFileExists($this->tmp . '/Movie.fr.sub');
    }

    /** An index that names no picture has nothing to embed, so it stays beside the video and the other files are embedded. */
    public function testAVobSubFileWithNoPictureIsLeftAlone(): void
    {
        $this->idxLanguages = ['Movie.fr.idx' => []];

        $run = $this->embedRun(['subtitle_extensions' => ['idx', 'srt']], ['Movie.fr.idx', 'Movie.fr.sub', 'Movie.en.srt'], contents: ['Movie.fr.idx' => self::twoLanguages(0, 0)]);

        self::assertSame(['Movie.en.srt'], array_keys(self::embeddedTracks($run['tracks'])));
        self::assertFileExists($this->tmp . '/Movie.fr.idx');
        self::assertFileExists($this->tmp . '/Movie.fr.sub');
    }

    /**
     * A video whose every subtitle file is left names the cause as its reason when the files give
     * one, with a line for each file, so the highlighted line is what the person needs to mend.
     */
    public function testAVideoWhoseFilesAreLeftForOneCauseNamesIt(): void
    {
        $run = $this->embedRun(['subtitle_extensions' => ['idx']], ['Movie.en.idx', 'Movie.fr.idx']);

        $outcome = self::outcome($run['result']);
        self::assertTrue($outcome->isSkipped());
        self::assertSame('A VobSub index has no .sub file beside it', $outcome->report?->summary);
        self::assertSame([
            'Movie.en.idx has no .sub file of the same name beside it.',
            'Movie.fr.idx has no .sub file of the same name beside it.',
        ], self::detailTexts($outcome));
    }

    /**
     * A file the video already carries beside one that cannot be embedded counts both, because the
     * run left the second one out for a cause a person can mend. With languages named, the reason is
     * the one the files of those languages give.
     *
     * @param list<string> $languages
     */
    #[\PHPUnit\Framework\Attributes\TestWith([[], '2 subtitle files beside the video were not embedded, for 2 different reasons', true])]
    #[\PHPUnit\Framework\Attributes\TestWith([['en'], 'The video already carries every subtitle this run would embed', false])]
    public function testACarriedFileDoesNotHideOneThatCannotBeEmbedded(array $languages, string $summary, bool $blocked): void
    {
        $this->videoTextTracks = [new MediaInfoText(format: 'UTF-8', codecId: 'S_TEXT/UTF8', elementCount: 3, title: 'English', language: 'en', forced: false)];

        $run = $this->embedRun(['keep_subtitle_files' => true, 'subtitle_extensions' => ['srt', 'idx'], 'languages' => $languages], ['Movie.en.srt', 'Movie.fr.idx'], contents: ['Movie.en.srt' => self::THREE_CUES]);

        $outcome = self::outcome($run['result']);
        self::assertTrue($outcome->isSkipped());
        self::assertSame($summary, $outcome->report?->summary);
        self::assertSame($blocked, \App\Tasks\Batch\Results\BlockedReasons::contain(EmbedSubtitles::class, $summary));
        self::assertSame(
            ['Already embedded: Movie.en.srt', ...($blocked ? ['Movie.fr.idx has no .sub file of the same name beside it.'] : [])],
            self::detailTexts($outcome),
        );
    }

    /** An MP4 whose only subtitle file is a text file in another language is not told that it takes text alone. */
    public function testAnMp4WhoseTextFileIsInAnotherLanguageNamesTheLanguage(): void
    {
        $run = $this->embedRun(['convert_to_mkv' => false, 'subtitle_extensions' => ['srt'], 'languages' => ['en']], ['Movie.fr.srt'], 'mp4');

        self::assertSame('No subtitle file beside the video is named for English. The language goes in the name, such as Movie.en.srt', self::outcome($run['result'])->report?->summary);
    }

    /**
     * The reason names the languages of Subtitle Languages to Embed, and the code `und` as undetermined.
     *
     * @param array<string, mixed> $options
     */
    #[\PHPUnit\Framework\Attributes\TestWith([[], 'Movie.fr.srt', 'No subtitle file beside the video is named for English or undetermined. The language goes in the name, such as Movie.en.srt'])]
    #[\PHPUnit\Framework\Attributes\TestWith([['unnamed_subtitles' => 'set', 'unnamed_subtitle_language' => ['fr']], 'Movie.srt', 'No subtitle file beside the video has a language matching English or undetermined'])]
    public function testTheReasonNamesTheLanguagesItLookedFor(array $options, string $sidecar, string $summary): void
    {
        $run = $this->embedRun($options + ['subtitle_extensions' => ['srt'], 'languages' => ['en', 'und']], [$sidecar]);

        self::assertSame($summary, self::outcome($run['result'])->report?->summary);
    }

    /** Files left for different causes count the files and the causes, with a line for each file. */
    public function testAVideoWhoseFilesAreLeftForDifferentCausesCountsThem(): void
    {
        $run = $this->embedRun(['subtitle_extensions' => ['idx']], ['Movie.en.idx', 'Movie.fr.idx', 'Movie.fr.sub'], contents: ['Movie.fr.idx' => self::twoLanguages(0, 0)]);

        $outcome = self::outcome($run['result']);
        self::assertTrue($outcome->isSkipped());
        self::assertSame('2 subtitle files beside the video cannot be embedded, for 2 different reasons', $outcome->report?->summary);
        self::assertSame([
            'Movie.en.idx has no .sub file of the same name beside it.',
            'Movie.fr.idx names no picture, so it has nothing to embed.',
        ], self::detailTexts($outcome));
    }

    /**
     * A run that takes only the language an earlier run left out gives the video every language of
     * the file, so the file goes to the trash and no language is named as left out. A run that
     * replaces the tracks takes the earlier language out of the video, so the file stays.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testAFileWhoseOtherLanguageTheVideoHoldsIsNotKeptForIt(bool $keepsTracks): void
    {
        $this->idxLanguages = ['Movie.idx' => ['en', 'fr']];
        $this->videoTextTracks = [self::vobSub('en', 3)];

        $run = $this->embedRun(['subtitle_extensions' => ['idx'], 'languages' => ['fr'], 'keep_existing_subtitles' => $keepsTracks], ['Movie.idx', 'Movie.sub'], contents: ['Movie.idx' => self::twoLanguages(3, 2)]);

        self::assertSame(['fr'], array_map(static fn(SubtitleTrack $track): string => $track->getLanguage(), $run['tracks']->toArray()));
        $details = implode("\n", self::detailTexts(self::outcome($run['result'])));
        self::assertSame(!$keepsTracks, str_contains($details, 'Left out of Movie.idx: English.'));
        self::assertSame($keepsTracks, str_contains($details, 'Already embedded: Movie.idx (English)'));
        self::assertSame(!$keepsTracks, is_file($this->tmp . '/Movie.idx'));
        self::assertSame(!$keepsTracks, is_file($this->tmp . '/Movie.sub'));
    }

    /** An index of two languages, with that many pictures in each. */
    private static function twoLanguages(int $first, int $second): string
    {
        $idx = "# VobSub index file, v7\n";
        foreach (['en' => $first, 'fr' => $second] as $language => $pictures) {
            $idx .= "\nid: {$language}, index: 0\n" . str_repeat("timestamp: 00:00:01:000, filepos: 000000000\n", $pictures);
        }

        return $idx;
    }

    private static function vobSub(string $language, int $pictures): MediaInfoText
    {
        return new MediaInfoText(streamOrder: 2, format: 'VobSub', codecId: 'S_VOBSUB', language: $language, elementCount: $pictures);
    }

    /** @return list<string> */
    private static function detailTexts(ProcessOutcome $outcome): array
    {
        return array_map(static fn(FileReportDetail $detail): string => $detail->text, $outcome->report->details ?? []);
    }

    /** With every track of the file and of the video in the MKV, the two languages are embedded. */
    public function testASubtitleFileWithTwoLanguagesIsEmbeddedWhenNoTrackIsLost(): void
    {
        $this->videoTextTracks = [new MediaInfoText(streamOrder: 1, format: 'UTF-8')];
        $this->converted = new MediaInfoRecord(textTracks: array_fill(0, 3, new MediaInfoText(streamOrder: 2, format: 'VobSub')));
        $this->addedTracks = Result::successWithInt(2);

        $run = $this->embedRun(['convert_to_mkv' => true, 'subtitle_extensions' => ['idx']], ['Movie.en.idx', 'Movie.en.sub'], 'mp4');

        self::assertSame('mkv', $run['installedExtension']);
    }

    /** With no count of the tracks the files add, nobody knows whether a track of the video was lost. */
    public function testAnUnreadTrackCountInstallsNothing(): void
    {
        $this->addedTracks = Result::commandFailure('exit 2');

        $run = $this->embedRun(['convert_to_mkv' => true], ['Movie.en.srt'], 'mov');

        self::assertTrue($run['result']->isFailure());
        self::assertSame('Could not check the tracks of the MKV, so nothing was changed', $run['result']->getMessage());
        self::assertNull($run['installedExtension']);
        self::assertFileExists($this->tmp . '/Movie.en.srt');
        self::assertFileDoesNotExist($this->tmp . '/proc/Movie.mov_tmp');
    }

    /**
     * Captions inside the picture are no track of their own, so they are not counted among the tracks
     * the run replaces, and a subtitle file that did not reach the MKV is still missed.
     */
    public function testACaptionOfTheVideoHidesNoLostTrack(): void
    {
        $this->videoTextTracks = [new MediaInfoText(format: 'EIA-608')];
        $this->converted = new MediaInfoRecord(textTracks: []);

        $run = $this->embedRun(['convert_to_mkv' => true, 'keep_existing_subtitles' => false], ['Movie.en.srt'], 'mov', planned: ['Movie.en.srt' => 'en']);

        self::assertTrue($run['result']->isFailure());
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Movie.en.srt');
    }

    /** The tracks the person chose to replace are not lost. */
    public function testAConversionThatReplacesTheSubtitleTracksIsInstalled(): void
    {
        $this->videoTextTracks = [new MediaInfoText(streamOrder: 1, format: 'Timed Text')];

        $this->converted = new MediaInfoRecord(textTracks: [new MediaInfoText(streamOrder: 2, format: 'UTF-8')]);

        $run = $this->embedRun(['convert_to_mkv' => true, 'keep_existing_subtitles' => false], ['Movie.en.srt'], 'mov', planned: ['Movie.en.srt' => 'en']);

        self::assertSame('mkv', $run['installedExtension']);
    }

    public function testConsumedSidecarIsFoundAfterTheVideoInstallRenamesIt(): void
    {
        $run = $this->embedRun([], ['Movie.en.srt'], 'mp4', true);

        self::assertFileDoesNotExist($this->tmp . DIRECTORY_SEPARATOR . 'Movie [CMv1].en.srt');
        self::assertSame('Movie.en.srt', basename(self::outcome($run['result'])->outputs[0]->path));
    }

    /** A blank language list embeds every sidecar, the untagged one included. */
    public function testBlankLanguagesEmbedEverySidecarIncludingUntagged(): void
    {
        $run = $this->embedRun([], ['Movie.srt', 'Movie.en.srt', 'Movie.fr.srt']);

        self::assertTrue($run['result']->isSuccess());
        $tracks = self::embeddedTracks($run['tracks']);
        self::assertSame(['Movie.en.srt', 'Movie.fr.srt', 'Movie.srt'], array_keys($tracks));
        self::assertSame('', $tracks['Movie.srt']['language']);
    }

    /** A loader whose parser fails the test if language resolution reads text. */
    private function unreadCueLoader(): CueListLoader
    {
        $parser = self::createMock(\App\MediaProcessing\Subtitles\Parsing\SubtitleParser::class);
        $parser->expects(self::never())->method('parseFile');
        $logger = self::createStub(LoggerInterface::class);

        return new CueListLoader(
            $parser,
            new \App\MediaProcessing\Subtitles\SubtitleTextNormalizer($logger),
            new \App\MediaProcessing\Subtitles\Cues\CueListAdapter(new \App\MediaProcessing\Subtitles\Cues\CueFactory(new \App\MediaProcessing\Subtitles\Fixing\CueAnalyzer())),
            new TaskRunFileFactory(),
            new ResultHandler($logger),
        );
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function detectedLanguages(): iterable
    {
        yield 'English' => ['The Harbor House (2020).en.srt', 'en', 'English'];
        yield 'Spanish in a mislabeled fixture' => ['La Casa del Puerto (2020).fr.srt', 'es', 'Spanish'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('detectedLanguages')]
    public function testDetectResolvesLanguageBeforeFilteringAndTitles(string $fixture, string $language, string $title): void
    {
        $text = file_get_contents(__DIR__ . '/../../../../Fixtures/LanguageDetection/' . $fixture);
        self::assertIsString($text);
        $run = $this->embedRun(
            ['unnamed_subtitles' => 'detect', 'languages' => [$language]],
            ['Movie.srt'],
            contents: ['Movie.srt' => $text],
        );

        self::assertTrue(self::outcome($run['result'])->changed);
        self::assertSame(['Movie.srt' => ['language' => $language, 'title' => $title]], self::embeddedTracks($run['tracks']));
    }

    public function testEnglishFilterExcludesUnnamedSpanishDetection(): void
    {
        $text = file_get_contents(__DIR__ . '/../../../../Fixtures/LanguageDetection/La Casa del Puerto (2020).fr.srt');
        self::assertIsString($text);
        $run = $this->embedRun(['unnamed_subtitles' => 'detect', 'languages' => ['en']], ['Movie.srt'], contents: ['Movie.srt' => $text]);
        self::assertTrue(self::outcome($run['result'])->isSkipped());
        self::assertSame('', $run['muxer']);
        self::assertFileExists($this->tmp . '/Movie.srt');
    }

    public function testSerbianCyrillicDetectionUsesTheNormalizedSidecarCode(): void
    {
        $text = <<<'SRT'
            1
            00:00:01,000 --> 00:00:20,000
            Шта радиш овде? Ја сам мислио да си сада код куће.
            Не могу да спавам јер не знам где је она. Морам да је нађем.
            Зашто ми то ниси рекао? Ти знаш да ја могу да ти помогнем.
            Хвала ти, али ово је моја ствар. Не желим да и ти имаш проблеме.

            2
            00:00:21,000 --> 00:00:40,000
            Ми смо овде за тебе. Ако треба, сви ћемо да идемо тамо.
            Хајде, господине, молим вас. Ко је био са њом када сте је видели?
            Био је неко, али не знам ко. Она је била врло тиха.
            Добро, шта сада? Имам њен број, али ми се она још не јавља.

            3
            00:00:41,000 --> 00:01:00,000
            Можда је већ код куће. Мој брат је тамо и он ће да је чека.
            Твој брат? Он никад није био тамо. Како знаш да је сада тамо?
            Знам јер сам га ја звао. Он хоће да нам помогне, као и увек.
            Онда идемо. Још има времена и све може да буде добро.
            SRT;
        $run = $this->embedRun(['unnamed_subtitles' => 'detect', 'languages' => ['sr']], ['Movie.srt'], contents: ['Movie.srt' => $text]);
        self::assertTrue(self::outcome($run['result'])->changed);
        self::assertSame(['Movie.srt' => ['language' => 'sr', 'title' => 'Serbian']], self::embeddedTracks($run['tracks']));
    }

    public function testSetLanguageReachesEveryUnnamedTrackAndPreservesNamedTracks(): void
    {
        $loader = $this->unreadCueLoader();
        $run = $this->embedRun(
            ['unnamed_subtitles' => 'set', 'unnamed_subtitle_language' => ['fr']],
            ['Movie.srt', 'Movie.sup', 'Movie.en.srt'],
            cueLoader: $loader,
        );

        self::assertSame([
            'Movie.en.srt' => ['language' => 'en', 'title' => 'English'],
            'Movie.srt' => ['language' => 'fr', 'title' => 'French'],
            'Movie.sup' => ['language' => 'fr', 'title' => 'French'],
        ], self::embeddedTracks($run['tracks']));
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function assignedLanguageFilters(): iterable
    {
        yield 'set English included' => [['unnamed_subtitles' => 'set', 'unnamed_subtitle_language' => ['en']], true];
        yield 'set French excluded' => [['unnamed_subtitles' => 'set', 'unnamed_subtitle_language' => ['fr']], false];
        yield 'default undetermined excluded' => [[], false];
        yield 'short detection excluded' => [['unnamed_subtitles' => 'detect'], false];
    }

    /** @param array<string, mixed> $options */
    #[\PHPUnit\Framework\Attributes\DataProvider('assignedLanguageFilters')]
    public function testEnglishFilterUsesTheAssignedLanguage(array $options, bool $included): void
    {
        $run = $this->embedRun($options + ['languages' => ['en']], ['Movie.srt']);
        self::assertSame($included, self::outcome($run['result'])->changed);
        self::assertSame(!$included, self::outcome($run['result'])->isSkipped());
    }

    /** @return iterable<string, array{string, string, string, bool}> */
    public static function undeterminedDetections(): iterable
    {
        yield 'short text' => ['srt', "1\n00:00:01,000 --> 00:00:02,000\nI am here.\n", 'too little text', true];
        yield 'SUP image' => ['sup', 'image bytes', 'this format has no readable text', false];
        yield 'VobSub image' => ['idx', 'index bytes', 'this format has no readable text', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('undeterminedDetections')]
    public function testUnsureAndImageDetectionsStayUndeterminedAtVerbose(string $extension, string $text, string $reason, bool $measured): void
    {
        $logger = self::createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');
        $logger->expects(self::once())->method('verbose')->with(self::callback(
            static fn(string $message): bool => str_contains($message, 'Undetermined, ' . $reason) && str_contains($message, '(confidence ') === $measured,
        ), self::anything());
        $sidecars = ['Movie.' . $extension];
        if ($extension === 'idx') {
            $sidecars[] = 'Movie.sub';
        }
        $run = $this->embedRun(['unnamed_subtitles' => 'detect', 'subtitle_extensions' => []], $sidecars, contents: [$sidecars[0] => $text], logger: $logger);
        self::assertSame([$sidecars[0] => ['language' => '', 'title' => '']], self::embeddedTracks($run['tracks']));
        self::assertTrue(self::outcome($run['result'])->changed);
    }

    public function testDetectNeverReadsNamedSidecars(): void
    {
        $loader = $this->unreadCueLoader();
        $run = $this->embedRun(['unnamed_subtitles' => 'detect'], ['Movie.en.srt'], cueLoader: $loader);
        self::assertSame(['Movie.en.srt' => ['language' => 'en', 'title' => 'English']], self::embeddedTracks($run['tracks']));
    }

    public function testDefaultDoesNotReadUnnamedTextOrAddReportDetails(): void
    {
        $loader = $this->unreadCueLoader();
        $run = $this->embedRun([], ['Movie.srt'], dryRun: true, cueLoader: $loader);
        $report = self::outcome($run['result'])->report;
        self::assertNotNull($report);
        self::assertCount(1, $report->details);
        self::assertSame([['text' => 'Undetermined, SRT', 'title' => 'Movie.srt']], $report->details[0]->items);
    }

    /** @return iterable<string, array{string, string}> */
    public static function dryLanguageModes(): iterable
    {
        yield 'detected' => ['detect', 'English, detected from the text (confidence '];
        yield 'set' => ['set', 'French, set by Language to Set'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('dryLanguageModes')]
    public function testDryRunReportsLanguageAndItsSourceWithoutChangingSidecar(string $mode, string $expected): void
    {
        $text = file_get_contents(__DIR__ . '/../../../../Fixtures/LanguageDetection/The Harbor House (2020).en.srt');
        self::assertIsString($text);
        $run = $this->embedRun(['unnamed_subtitles' => $mode, 'unnamed_subtitle_language' => ['fr']], ['Movie.srt'], dryRun: true, contents: ['Movie.srt' => $text]);
        $outcome = self::outcome($run['result']);
        self::assertTrue($outcome->wouldChange);
        self::assertFalse($outcome->changed);
        self::assertFalse($run['result']->isDryRunNoOp());
        self::assertNotNull($outcome->report);
        self::assertStringContainsString($expected, $outcome->report->details[1]->text);
        self::assertSame($text, file_get_contents($this->tmp . '/Movie.srt'));
        self::assertSame('', $run['muxer']);
        self::assertSame([], glob($this->tmp . '/proc/*.srt'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function plannedUnnamedLanguages(): iterable
    {
        foreach (['detect', 'set'] as $mode) {
            yield $mode . ' German' => [$mode, 'de'];
            yield $mode . ' undetermined' => [$mode, ''];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('plannedUnnamedLanguages')]
    public function testPlanLanguagesOverrideUnnamedOptions(string $mode, string $language): void
    {
        $loader = $this->unreadCueLoader();
        $run = $this->embedRun(
            ['unnamed_subtitles' => $mode, 'unnamed_subtitle_language' => ['fr'], 'languages' => ['en']],
            ['Movie.srt'],
            planned: ['Movie.srt' => $language],
            cueLoader: $loader,
        );
        self::assertSame(['Movie.srt' => ['language' => $language, 'title' => $language === '' ? '' : 'German']], self::embeddedTracks($run['tracks']));
        self::assertNotNull(self::outcome($run['result'])->report);
        self::assertCount(1, self::outcome($run['result'])->report->details);
    }

    /**
     * A language list keeps the sidecars named for it, in any spelling of the code, and
     * drops an untagged sidecar because its language is unknown.
     */
    public function testLanguagesSelectByNormalizedCodeAndDropUntagged(): void
    {
        $run = $this->embedRun(['languages' => ['eng', 'french']], ['Movie.srt', 'Movie.en.srt', 'Movie.fre.srt', 'Movie.de.srt']);

        self::assertSame(['Movie.en.srt', 'Movie.fre.srt'], array_keys(self::embeddedTracks($run['tracks'])));
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Movie.srt', 'an unselected sidecar stays beside the video');
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Movie.de.srt');
    }

    /**
     * `und` selects a sidecar whose name carries no language, and a regional code selects
     * only its own region.
     */
    public function testUndSelectsTheUntaggedSidecarAndARegionOnlyItself(): void
    {
        $run = $this->embedRun(['languages' => ['und', 'pt-BR']], ['Movie.srt', 'Movie.pt-BR.srt', 'Movie.pt.srt', 'Movie.en.srt']);

        self::assertSame(['Movie.pt-BR.srt', 'Movie.srt'], array_keys(self::embeddedTracks($run['tracks'])));
    }

    public function testASkipForLanguagesSaysWhereTheLanguageGoes(): void
    {
        $run = $this->embedRun(['languages' => 'es'], ['Movie.srt', 'Movie.en.srt']);

        self::assertTrue(self::outcome($run['result'])->isSkipped());
        self::assertStringContainsString('named for Spanish', $run['result']->getMessage());
        self::assertStringContainsString('Movie.en.srt', $run['result']->getMessage());
    }

    /** A blank format list stands for every format mkvmerge reads, not for none. */
    public function testBlankSubExtsEmbedEveryEmbeddableFormat(): void
    {
        $run = $this->embedRun(['subtitle_extensions' => []], ['Movie.en.srt', 'Movie.en.vtt', 'Movie.en.sup', 'Movie.en.txt']);

        self::assertSame(['Movie.en.srt', 'Movie.en.sup', 'Movie.en.vtt'], array_keys(self::embeddedTracks($run['tracks'])));
    }

    /** A requested format mkvmerge cannot read is dropped rather than failing the mux. */
    public function testAnUnembeddableRequestedFormatIsIgnored(): void
    {
        $run = $this->embedRun(['subtitle_extensions' => ['srt', 'smi']], ['Movie.en.srt', 'Movie.en.smi']);

        self::assertSame(['Movie.en.srt'], array_keys(self::embeddedTracks($run['tracks'])));
    }

    public function testTracksAreTitledWithTheirLanguageAndType(): void
    {
        $run = $this->embedRun([], ['Movie.en.srt', 'Movie.en.sdh.srt', 'Movie.pt-BR.forced.srt', 'Movie.xx.srt', 'Movie.srt']);

        self::assertSame([
            'Movie.en.sdh.srt'       => ['language' => 'en', 'title' => 'English (SDH)'],
            'Movie.en.srt'           => ['language' => 'en', 'title' => 'English'],
            'Movie.pt-BR.forced.srt' => ['language' => 'pt-BR', 'title' => 'Portuguese (Brazil, Forced)'],
            'Movie.srt'              => ['language' => '', 'title' => ''],
            'Movie.xx.srt'           => ['language' => 'xx', 'title' => ''],
        ], self::embeddedTracks($run['tracks']));
    }

    public function testTrackTitlesCanBeTurnedOff(): void
    {
        $run = $this->embedRun(['track_titles' => false], ['Movie.en.srt']);

        self::assertSame('', self::embeddedTracks($run['tracks'])['Movie.en.srt']['title']);
    }

    public function testTheDefaultKeepsTheVideosSubtitleTracks(): void
    {
        self::assertTrue($this->embedRun([], ['Movie.en.srt'])['keepExisting']);
    }

    public function testKeepExistingSubtitlesOffReachesTheEmbedder(): void
    {
        self::assertFalse($this->embedRun(['keep_existing_subtitles' => false], ['Movie.en.srt'])['keepExisting']);
    }

    /** An Edit Subtitles run names its files, so the plan replaces the search and both lists. */
    public function testAPlanRunEmbedsThePlannedFilesWithTheLanguageThePlanGives(): void
    {
        $run = $this->embedRun(
            ['languages' => ['en'], 'subtitle_extensions' => ['ass']],
            ['Movie.en.srt', 'Movie.fr.srt', 'Show 1x01.srt'],
            planned: ['Show 1x01.srt' => 'de', 'Movie.fr.srt' => 'fr'],
        );

        self::assertTrue($run['result']->isSuccess(), $run['result']->getMessage());
        self::assertSame(['Movie.fr.srt', 'Show 1x01.srt'], array_keys(self::embeddedTracks($run['tracks'])));
        self::assertSame('de', self::embeddedTracks($run['tracks'])['Show 1x01.srt']['language'], 'A file matched by its episode number embeds under the language the tree showed.');
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Movie.en.srt', 'A file the plan does not name stays.');
    }

    public function testConsumedSidecarsAreTrashedAndDeclared(): void
    {
        $run = $this->embedRun([], ['Movie.en.srt']);

        self::assertFileDoesNotExist($this->tmp . DIRECTORY_SEPARATOR . 'Movie.en.srt');
        $outcome = self::outcome($run['result']);
        self::assertCount(1, $outcome->outputs);
        self::assertSame(OutputKind::TrashConsumed, $outcome->outputs[0]->kind);
        self::assertSame('Embedded 1 subtitle', $outcome->report?->summary);
        // The run records where the file went, so nothing reads it as a run that ended early.
        self::assertSame($this->tmp . DIRECTORY_SEPARATOR . 'trash' . DIRECTORY_SEPARATOR . 'Movie.en.srt', $outcome->outputs[0]->trashPath);
    }

    /**
     * The task records each file it embedded with its language and the hash of its content, so
     * the check a person gave that file on this video moves into the track it became.
     */
    public function testTheEmbeddedFilesAreRecordedForTheirChecksInTheOrderTheyWereEmbedded(): void
    {
        $run = $this->embedRun([], ['Movie.en.srt', 'Movie.ger.srt'], contents: ['Movie.en.srt' => self::THREE_CUES, 'Movie.ger.srt' => self::ONE_GERMAN_CUE]);

        self::assertTrue(self::outcome($run['result'])->changed);
        $recorded = EmbeddedTrackFacts::of($run['file'])->sidecars;
        self::assertEqualsCanonicalizing(
            [['Movie.en.srt', 'en', null, SubtitleContentHash::ofBytes(self::THREE_CUES)], ['Movie.ger.srt', 'de', null, SubtitleContentHash::ofBytes(self::ONE_GERMAN_CUE)]],
            array_map(static fn(EmbeddedSidecar $sidecar): array => [basename($sidecar->path), $sidecar->language, $sidecar->cueCount, $sidecar->contentHash], $recorded),
        );
        $muxOrder = [];
        foreach ($run['tracks'] as $track) {
            $muxOrder[] = basename($track->getSubtitleFile()->getRealPath());
        }
        self::assertSame($muxOrder, array_map(static fn(EmbeddedSidecar $sidecar): string => basename($sidecar->path), $recorded));
    }

    public function testADryRunRecordsNoEmbeddedFile(): void
    {
        $run = $this->embedRun([], ['Movie.en.srt'], dryRun: true, contents: ['Movie.en.srt' => self::THREE_CUES]);

        self::assertSame([], EmbeddedTrackFacts::of($run['file'])->sidecars);
    }

    /** Embedding and consuming one video's subtitle leaves its longer rival's files intact. */
    public function testARivalVideosSubtitleIsNeitherEmbeddedNorTrashed(): void
    {
        $rivalVideo = $this->touch('Movie.Extended.mkv');
        $rivalSubtitle = $this->tmp . '/Movie.Extended.en.srt';
        file_put_contents($rivalSubtitle, 'extended subtitle');

        $run = $this->embedRun([], ['Movie.en.srt'], realInstall: true);
        $outcome = self::outcome($run['result']);

        self::assertTrue($outcome->changed);
        self::assertSame(['Movie.en.srt'], array_keys(self::embeddedTracks($run['tracks'])));
        self::assertSame('extended subtitle', file_get_contents($rivalSubtitle));
        self::assertSame('x', file_get_contents($rivalVideo));
        self::assertFileDoesNotExist($this->tmp . '/trash/Movie.Extended.en.srt');
        self::assertFileDoesNotExist($this->tmp . '/Movie.en.srt');
        self::assertSame('x', file_get_contents($this->tmp . '/trash/Movie.en.srt'));
        self::assertCount(1, $outcome->outputs);
        self::assertSame(OutputKind::TrashConsumed, $outcome->outputs[0]->kind);
        self::assertSame('Movie.en.srt', basename($outcome->outputs[0]->path));
    }

    private const string ONE_GERMAN_CUE = "1\n00:00:01,000 --> 00:00:02,000\nEins.\n";

    private const string THREE_CUES = "1\n00:00:01,000 --> 00:00:02,000\nOne.\n\n2\n00:00:03,000 --> 00:00:04,000\nTwo.\n\n3\n00:00:05,000 --> 00:00:06,000\nThree.\n";

    /**
     * With Keep Embedded Subtitle Files on, a second run found the file still beside the video and
     * embedded it again. A track of the same format, language and flags with as many lines,
     * as mkvmerge records it, is the file already embedded, and nothing is written.
     */
    public function testASubtitleFileTheVideoAlreadyCarriesIsNotEmbeddedAgain(): void
    {
        $this->videoTextTracks = [new MediaInfoText(format: 'UTF-8', codecId: 'S_TEXT/UTF8', elementCount: 3, title: 'English', language: 'en', forced: false)];

        $run = $this->embedRun(['keep_subtitle_files' => true], ['Movie.en.srt'], contents: ['Movie.en.srt' => self::THREE_CUES]);

        $outcome = self::outcome($run['result']);
        self::assertTrue($outcome->isSkipped());
        self::assertSame('The video already carries every subtitle this run would embed', $outcome->report?->summary);
        self::assertSame('Already embedded: Movie.en.srt', $outcome->report->details[0]->text);
        self::assertSame('', $run['muxer'], 'nothing is muxed');
    }

    /** Another file of the same language, with a different number of lines, is still embedded. */
    public function testAnotherFileOfTheSameLanguageIsStillEmbedded(): void
    {
        $this->videoTextTracks = [new MediaInfoText(format: 'UTF-8', codecId: 'S_TEXT/UTF8', elementCount: 812, language: 'en', forced: false)];

        $run = $this->embedRun(['keep_subtitle_files' => true], ['Movie.en.srt'], contents: ['Movie.en.srt' => self::THREE_CUES]);

        self::assertSame(['Movie.en.srt'], array_keys(self::embeddedTracks($run['tracks'])));
    }

    /** Only the files the video lacks are embedded, and the report names the ones it carries. */
    public function testOnlyTheFilesTheVideoLacksAreEmbedded(): void
    {
        $this->videoTextTracks = [new MediaInfoText(format: 'UTF-8', codecId: 'S_TEXT/UTF8', elementCount: 3, language: 'en', forced: false)];

        $run = $this->embedRun(['keep_subtitle_files' => true], ['Movie.en.srt', 'Movie.fr.srt'], contents: ['Movie.en.srt' => self::THREE_CUES, 'Movie.fr.srt' => self::THREE_CUES]);

        self::assertSame(['Movie.fr.srt'], array_keys(self::embeddedTracks($run['tracks'])));
        self::assertSame('Already embedded: Movie.en.srt', self::outcome($run['result'])->report?->details[1]->text ?? null);
    }

    /** With the files moved to the trash after embedding, or the tracks replaced, the check does not apply. */
    public function testTheCheckAppliesOnlyWhileBothKeepOptionsAreOn(): void
    {
        $this->videoTextTracks = [new MediaInfoText(format: 'UTF-8', codecId: 'S_TEXT/UTF8', elementCount: 3, language: 'en', forced: false)];

        $run = $this->embedRun(['keep_subtitle_files' => true, 'keep_existing_subtitles' => false], ['Movie.en.srt'], contents: ['Movie.en.srt' => self::THREE_CUES]);

        self::assertSame(['Movie.en.srt'], array_keys(self::embeddedTracks($run['tracks'])));
    }

    public function testKeepSubtitleFilesLeavesThemBesideTheVideo(): void
    {
        $run = $this->embedRun(['keep_subtitle_files' => true], ['Movie.en.srt']);

        self::assertTrue($run['result']->isSuccess());
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Movie.en.srt');
        self::assertSame([], self::outcome($run['result'])->outputs);
    }

    /** A VobSub index embeds with its .sub, and both leave the folder together. */
    public function testAVobSubIndexCarriesItsSubFile(): void
    {
        $run = $this->embedRun(['subtitle_extensions' => ['idx']], ['Movie.en.idx', 'Movie.en.sub']);

        self::assertSame(['Movie.en.idx'], array_keys(self::embeddedTracks($run['tracks'])));
        self::assertFileDoesNotExist($this->tmp . DIRECTORY_SEPARATOR . 'Movie.en.sub');
        self::assertCount(2, self::outcome($run['result'])->outputs);
    }

    public function testAVobSubIndexWithoutItsSubFileIsLeftAlone(): void
    {
        $run = $this->embedRun(['subtitle_extensions' => ['idx']], ['Movie.en.idx']);

        self::assertTrue(self::outcome($run['result'])->isSkipped());
        self::assertFileExists($this->tmp . DIRECTORY_SEPARATOR . 'Movie.en.idx');
    }
    /** MP4 skips an image sidecar and still embeds the later text sidecar. */
    public function testMp4ImageSelectionDoesNotStopLaterTextSelection(): void
    {
        $run = $this->embedRun(['subtitle_extensions' => ['sup', 'srt'], 'keep_subtitle_files' => true], ['Movie.en.sup', 'Movie.en.forced.sdh.srt'], 'mp4');
        self::assertTrue($run['result']->isSuccess(), $run['result']->getMessage());
        self::assertSame('ffmpeg', $run['muxer']);
        self::assertCount(1, $run['tracks']);
        $track = iterator_to_array($run['tracks'])[0];
        self::assertSame('srt', $track->getExtension());
        self::assertTrue($track->isTextSubtitles());
        self::assertTrue($track->isForced());
        self::assertTrue($track->isHearingImpaired());
        self::assertSame('en', $track->getLanguage());
        self::assertFileExists($this->tmp . '/Movie.en.sup');
        self::assertFileExists($this->tmp . '/Movie.en.forced.sdh.srt');
    }

    /** A VobSub index without its companion does not prevent another sidecar from embedding. */
    public function testMissingVobSubCompanionSkipsOnlyThatSidecar(): void
    {
        $run = $this->embedRun(['subtitle_extensions' => ['idx', 'srt'], 'keep_subtitle_files' => true], ['Movie.en.idx', 'Movie.fr.srt']);
        self::assertTrue($run['result']->isSuccess(), $run['result']->getMessage());
        self::assertCount(1, $run['tracks']);
        self::assertSame('fr', iterator_to_array($run['tracks'])[0]->getLanguage());
        self::assertFileExists($this->tmp . '/Movie.en.idx');
    }

    /** A video converted to MKV retains image sidecars in the selected track collection. */
    public function testMp4ConversionToMkvAdmitsImageSidecars(): void
    {
        $run = $this->embedRun(['subtitle_extensions' => ['sup', 'srt'], 'convert_to_mkv' => true, 'keep_subtitle_files' => true], ['Movie.en.sup', 'Movie.fr.srt'], 'mp4');
        self::assertTrue($run['result']->isSuccess(), $run['result']->getMessage());
        self::assertSame('mkvmerge', $run['muxer']);
        self::assertSame('mkv', $run['installedExtension']);
        self::assertSame(['sup', 'srt'], array_map(static fn(\App\MediaProcessing\Subtitles\SubtitleTrack $track): string => $track->getExtension(), iterator_to_array($run['tracks'])));
    }

    /** VobSub companion lookup accepts the uppercase SUB spelling. */
    public function testUppercaseVobSubCompanionIsEmbeddedAndPreserved(): void
    {
        $run = $this->embedRun(['subtitle_extensions' => ['idx'], 'keep_subtitle_files' => true], ['Movie.en.idx', 'Movie.en.SUB']);
        self::assertTrue($run['result']->isSuccess(), $run['result']->getMessage());
        self::assertCount(1, $run['tracks']);
        self::assertFileExists($this->tmp . '/Movie.en.SUB');
    }

    /** @return iterable<string, array{string}> */
    public static function unusableMuxOutputs(): iterable
    {
        yield 'empty mux output' => ['empty'];
        yield 'missing mux output' => ['missing'];
    }

    /** Missing or empty mux output fails before installation or sidecar consumption. */
    #[\PHPUnit\Framework\Attributes\DataProvider('unusableMuxOutputs')]
    public function testUnusableMuxOutputPreservesVideoAndSidecars(string $state): void
    {
        $run = $this->embedRun([], ['Movie.en.srt'], outputState: $state);
        self::assertTrue($run['result']->isCommandFailure());
        self::assertSame("Embed produced no output file\nThe output was not created or is empty.", $run['result']->getMessage());
        self::assertSame('x', file_get_contents($this->tmp . '/Movie.mkv'));
        self::assertSame('x', file_get_contents($this->tmp . '/Movie.en.srt'));
    }

    /** CLI format and language lists normalize case, whitespace, and empty entries. */
    public function testSidecarSelectionNormalizesCsvValues(): void
    {
        self::assertStringContainsString('Would embed 1 subtitle', $this->wouldEmbedCount(['subtitle_extensions' => ' SRT , ', 'languages' => ' EN , ']));
    }


    /** @return iterable<string, array{string, string, bool, bool, bool, bool, list<array{string, FileReportTagTone}>}> */
    public static function reportPaths(): iterable
    {
        yield 'missing sidecars' => ['missing-sidecars', 'No subtitle file beside the video shares its name', false, false, false, true, []];
        yield 'format skip' => ['format-skip', NameMark::fromStars('An MP4 or M4V video takes text subtitles only. Turn on *Convert Video to MKV* to embed image subtitles'), false, false, false, true, []];
        yield 'changed' => ['changed', 'Embedded 1 subtitle', true, false, false, false, [['Embedded', FileReportTagTone::Added]]];
        yield 'dry' => ['dry', 'Would embed 1 subtitle', false, true, false, false, [['Would embed', FileReportTagTone::Added]]];
        yield 'convert dry' => ['convert-dry', 'Would embed 1 subtitle and convert to MKV', false, true, false, false, [['Would embed', FileReportTagTone::Added]]];
        yield 'convert changed' => ['convert', 'Embedded 1 subtitle and converted to MKV', true, false, false, false, [['Embedded', FileReportTagTone::Added]]];
        yield 'mux failure' => ['embed-fail', 'Could not embed the subtitles', false, false, true, false, []];
        yield 'install failure' => ['install-fail', 'Could not install the edited file', false, false, true, false, []];
        yield 'missing output' => ['missing', 'Embed produced no output file', false, false, true, false, []];
        yield 'empty output' => ['empty', 'Embed produced no output file', false, false, true, false, []];
        yield 'no replacement' => ['no-replacement', 'Install returned no file replacement', false, false, true, false, []];
    }

    /** @param list<array{string, FileReportTagTone}> $tags */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $path, string $summary, bool $changed, bool $dry, bool $failure, bool $skipped, array $tags): void
    {
        $convert = str_starts_with($path, 'convert');
        $extension = $convert || $path === 'format-skip' ? 'mp4' : 'mkv';
        $sidecars = $path === 'missing-sidecars' ? [] : [$path === 'format-skip' ? 'Movie.en.sup' : 'Movie.en.srt'];
        $run = $this->embedRun(['convert_to_mkv' => $convert, 'keep_subtitle_files' => true], $sidecars, $extension, dryRun: $dry, outputState: $path);
        $result = $run['result'];
        $source = $this->tmp . '/Movie.' . $extension;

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
        self::assertSame($skipped ? ItemResolution::Skipped : ItemResolution::Evaluated, $outcome->resolution);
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

        if (!$skipped) {
            self::assertSame('English, SRT', $outcome->report->details[0]->items[0]['text']);
            self::assertSame('Movie.en.srt', $outcome->report->details[0]->items[0]['title']);
        }
    }

}
