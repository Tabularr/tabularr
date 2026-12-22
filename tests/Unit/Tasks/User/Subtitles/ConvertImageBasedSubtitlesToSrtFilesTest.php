<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Database\StoredSubtitleTracks;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\HeldOutput;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\TrackRemovalWriter;
use App\MediaProcessing\Subtitles\Extraction\PictureSubtitleExtractor;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\Ocr\PictureSubtitleOcr;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\User\Subtitles\ConvertImageBasedSubtitlesToSrtFiles;
use App\Tasks\User\Subtitles\ImageBasedModelNeeds;
use App\Tools\Provisioning\OcrModelCatalog;
use App\Tools\Provisioning\OcrModels;
use App\Tools\Provisioning\OcrModelSet;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\OutputTempPaths;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Convert Image-Based Subtitles to SRT Files writes each SRT file as Add SRT Files from Image-Based
 * Subtitles does and stages the video without the tracks they were read from beside them, so the
 * tracks leave the video only when a person accepts the row. The reading is a double, and the
 * track removal is a double that holds its output as the installer does for a run that holds it.
 */
#[AllowMockObjectsWithoutExpectations]
final class ConvertImageBasedSubtitlesToSrtFilesTest extends TestCase
{
    use CreatesTemporaryDirectories;
    /**
     * What the writer answers when a dry run asks whether the copy would lose a language, or null for nothing lost.
     *
     * @var Result<mixed>|null
     */
    private ?Result $dryRunAnswer = null;

    private string $dir;

    private string|false $previousDataDir = false;

    /** @var list<array<mixed>> The stream orders each removal was asked to remove. */
    private array $removed = [];

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('image-based-convert-files');
        mkdir($this->dir . '/tmp');
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->dir . '/data');
        AppDataRoot::resetForTests();
        mkdir(OcrModels::directory(), 0o777, true);
        file_put_contents(OcrModels::directory() . '/eng.traineddata', 'english');
    }

    protected function tearDown(): void
    {
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
    }

    /** The run leaves the video as it is and holds its copy without the read track beside the SRT file, so only Accept removes the track. */
    public function testTheReadTrackLeavesTheVideoOnlyThroughTheStagedCopy(): void
    {
        $video = $this->video('Movie.mkv');
        $file = new TaskRunFile($video);
        $result = $this->task([$this->track(3, 'eng'), $this->track(4, 'und')], false)->processItem($file);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([[3]], $this->removed, 'only the track read as text is removed, and the undetermined one stays');
        self::assertSame('video', file_get_contents($video), 'the video itself is not changed by the run');
        self::assertSame(
            [[StagedFileRole::Beside, 'Movie.en.srt'], [StagedFileRole::Replacement, 'Movie.mkv']],
            array_map(static fn($staged): array => [$staged->role, basename($staged->finalPath)], $outcome->stagedFiles),
        );
        self::assertSame($this->dir . '/.tmp/held.mkv', $outcome->stagedFiles[1]->tempPath);
        self::assertSame('Subtitle 4 is tagged undetermined, so Tabularr does not know which language to read it in.', self::lines($outcome)[0], 'the row names no file and counts no cue');
        self::assertCount(2, self::lines($outcome), 'the undetermined track and the step that reads its language, and nothing of the read track');
        self::assertSame(ConvertImageBasedSubtitlesToSrtFiles::WAITS_WITH_THE_VIDEO, $outcome->reviewReason);
    }

    public function testADryRunRemovesNothing(): void
    {
        $result = $this->task([$this->track(3, 'eng')], true)->processItem(new TaskRunFile($this->video('Movie.mkv')));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $this->removed);
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([], self::lines($outcome));
    }

    /** A container Tabularr removes no track from is left before a track is read, with the step that makes it an MKV file. */
    public function testATransportStreamIsLeftWithItsReason(): void
    {
        $result = $this->task([$this->track(3, 'eng')], false)->processItem(new TaskRunFile($this->video('Movie.ts')));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame('Tabularr removes tracks only from MKV, MP4, M4V, and MOV files', $outcome->report?->summary);
        self::assertSame([], $this->removed);
    }

    private function video(string $name): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, 'video');

        return $path;
    }

    /** @param list<SubtitleTrack> $tracks */
    private function task(array $tracks, bool $dryRun): ConvertImageBasedSubtitlesToSrtFiles
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => $dryRun, 'finished_output' => 'install']));
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize([]);
        $languageUtils = new LanguageUtils();
        $provider = self::createStub(SubtitleTrackProvider::class);
        $provider->method('getTrackCollection')->willReturn(Result::successWithObject(new SubtitleTrackCollection($tracks), 'ok'));
        $mkvMerge = self::createStub(MkvMergeProvider::class);
        $mkvMerge->method('getMetadataResult')->willReturn(Result::successWithArray(['tracks' => []]));
        $extractor = self::createStub(PictureSubtitleExtractor::class);
        $extractor->method('extract')->willReturn(Result::success());
        $container = self::createStub(ContainerSubtitleTracks::class);
        $container->method('read')->willReturn(Result::successWithObject(new SubtitleTrackCollection($tracks), 'ok'));
        $catalog = new OcrModelCatalog(['eng' => ['English', hash('sha256', 'english'), 7, OcrModelSet::English]]);
        $ocr = self::createStub(PictureSubtitleOcr::class);
        $ocr->method('read')->willReturn(Result::successWithArray(['cues' => [[1000, 2500, "I'm here."]], 'unread' => 0]));
        $writer = self::createStub(TrackRemovalWriter::class);
        $writer->method('checkInADryRun')->willReturnCallback(fn(): Result => $this->dryRunAnswer ?? Result::success());
        $writer->method('remove')->willReturnCallback(function (TaskRunFile $file, string $kind, array $orders): Result {
            self::assertSame('subtitle', $kind);
            self::assertTrue($file->holdsOutput(), 'the copy is held for Staged Files, never installed by the run');
            $this->removed[] = $orders;
            self::assertTrue($file->holdOutput(new HeldOutput($this->dir . '/.tmp/held.mkv', $file->getRealPath()))->isSuccess());

            return Result::success();
        });
        $resultHandler = new ResultHandler(FileTransferFactory::silentLogger());

        return new ConvertImageBasedSubtitlesToSrtFiles(
            $config,
            self::createStub(LoggerInterface::class),
            $resultHandler,
            $mkvMerge,
            $provider,
            $container,
            self::createStub(SubtitleHelper::class),
            $extractor,
            $ocr,
            $catalog,
            new OcrModels($catalog),
            $languageUtils,
            new LanguageMatcher($languageUtils),
            OutputTempPaths::under($this->dir . '/tmp'),
            FileTransferFactory::sameDevice(),
            LiveFileQueryFactory::create(),
            $taskOptions,
            new ImageBasedModelNeeds(new OcrModels($catalog), $catalog, self::createStub(StoredSubtitleTracks::class), $languageUtils, new LanguageMatcher($languageUtils), $resultHandler),
            $writer,
        );
    }

    private function track(int $id, string $language): SubtitleTrack
    {
        $track = new SubtitleTrack();
        $track->setId($id);
        $track->setStreamOrder($id);
        $track->setSourcePosition($id - 1, 4);
        $track->setLanguage($language);
        $track->setExtension('sup');
        $track->setTextSubtitles(false);
        $path = $this->dir . '/track' . $id . '.sup';
        file_put_contents($path, 'PG');
        $track->setSubtitleFile(new SubtitleFile($path, new SubtitleCleanerFileData()));

        return $track;
    }

    /** @return list<string> */
    private static function lines(ProcessOutcome $outcome): array
    {
        return array_values(array_map(
            static fn(FileReportDetail $detail): string => $detail->text,
            array_filter($outcome->report->details ?? [], static fn(FileReportDetail $detail): bool => $detail->kind === FileReportDetail::TEXT),
        ));
    }

    /** A dry run over a MOV whose copy without the read tracks would lose a language gives the reason the real run skips it with. */
    public function testADryRunOverAMovWhoseCopyWouldLoseALanguageGivesTheReason(): void
    {
        $this->dryRunAnswer = Result::commandFailure('Could not remove the tracks')->withCause(Result::invalidArgumentFailure(\App\MediaProcessing\Pipeline\Services\MovLanguageRefusal::sentence('the language code "fil"'), \App\Core\Models\LogLevel::Info, \App\MediaProcessing\Pipeline\Services\MovLanguageRefusal::NotHeld));

        $result = $this->task([$this->track(3, 'eng')], true)->processItem(new TaskRunFile($this->video('Movie.mov')));

        self::assertNotNull(\App\MediaProcessing\Pipeline\Services\MovLanguageRefusal::in($result));
        self::assertSame([], $this->removed);
    }
}
