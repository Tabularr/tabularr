<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\AppDataRoot;
use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Database\StoredSubtitleTracks;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Embedding\AddedSubtitleTracks;
use App\MediaProcessing\Subtitles\Embedding\EmbeddedTrackRewriter;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackRewrite;
use App\MediaProcessing\Subtitles\Embedding\SubtitleTrackAddition;
use App\MediaProcessing\Subtitles\Extraction\PictureSubtitleExtractor;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\Ocr\PictureSubtitleOcr;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\TaskModel;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Subtitles\ConvertImageBasedSubtitlesToSrtTracks;
use App\Tasks\User\Subtitles\ImageBasedModelNeeds;
use App\Tasks\User\Subtitles\ImageBasedTrackReader;
use App\Tools\Provisioning\OcrModel;
use App\Tools\Provisioning\OcrModelCatalog;
use App\Tools\Provisioning\OcrModels;
use App\Tools\Provisioning\OcrModelSet;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Convert Image-Based Subtitles to SRT Tracks reads each image-based track as Add SRT Tracks from
 * Image-Based Subtitles does and writes the text in the place of the track it was read from, so no
 * image-based track it read is left, and the new video waits in Staged Files. The reading is a
 * double, and the mux is a double that records the tracks it was asked to replace.
 */
#[AllowMockObjectsWithoutExpectations]
final class ConvertImageBasedSubtitlesToSrtTracksTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    private string|false $previousDataDir = false;

    /** @var list<list<SubtitleTrackAddition>> The tracks a mux was asked to add beside, which a conversion never asks. */
    private array $added = [];

    /** @var list<TrackRewrite> The tracks the mux was asked to replace. */
    private array $rewrites = [];

    /** @var list<string> The SRT text of each track written, read when the mux was asked. */
    private array $texts = [];

    /** How many times the output was installed or held. */
    private int $finalized = 0;

    /** @var array<string, list<array{format: string, language: string}>> The subtitle tracks MediaInfo stored of each path. */
    private array $stored = [];

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('image-based-convert-tracks');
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

    /** The SRT text takes the place of the PGS track at its own position, with nothing added beside it, and the video waits. */
    public function testThePgsTrackIsReplacedByItsSrtTextAndTheVideoWaits(): void
    {
        $file = new TaskRunFile($this->video('Movie.mkv'));
        $outcome = $this->runOn($file, [$this->track(3, 'eng', title: 'English')]);

        self::assertSame([], $this->added, 'a conversion adds no track beside the one it read');
        self::assertCount(1, $this->rewrites);
        self::assertSame(3, $this->rewrites[0]->streamIndex);
        self::assertSame('uid3', $this->rewrites[0]->expectedUid);
        self::assertSame("1\n00:00:01,000 --> 00:00:02,500\nI'm here.\n", $this->texts[0]);
        self::assertTrue($file->holdsOutput(), 'Every output waits, whatever Finished Output says.');
        self::assertSame(1, $this->finalized);
        self::assertTrue($outcome->changed);
        self::assertSame('Converted 1 image-based subtitle track to SRT', $outcome->report?->summary);
        self::assertSame(['Subtitle 3 became an SRT track, which holds 1 cue.'], self::lines($outcome));
    }

    /** An SRT track an earlier Add run left beside the track does not stop the conversion, because the image-based track is what goes. */
    public function testAnSrtTrackAnAddRunLeftDoesNotStopTheConversion(): void
    {
        $this->runOn(new TaskRunFile($this->video('Movie.mkv')), [$this->track(3, 'eng', title: 'English'), $this->srt(4, 'eng', 'English (Converted from PGS)')]);

        self::assertCount(1, $this->rewrites);
        self::assertSame(3, $this->rewrites[0]->streamIndex);
    }

    private function video(string $name): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, 'video');

        return $path;
    }

    /** @param list<SubtitleTrack> $tracks */
    private function runOn(TaskRunFile $file, array $tracks): ProcessOutcome
    {
        $result = $this->task($tracks, false)->processItem($file);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    /** @param list<SubtitleTrack> $tracks */
    private function task(array $tracks, bool $dryRun): ConvertImageBasedSubtitlesToSrtTracks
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
        $container = self::createStub(ContainerSubtitleTracks::class);
        $container->method('read')->willReturn(Result::successWithObject(new SubtitleTrackCollection($tracks), 'ok'));
        $catalog = new OcrModelCatalog(['eng' => ['English', hash('sha256', 'english'), 7, OcrModelSet::English]]);
        $extractor = self::createStub(PictureSubtitleExtractor::class);
        $extractor->method('extract')->willReturn(Result::success());
        $ocr = self::createStub(PictureSubtitleOcr::class);
        $ocr->method('read')->willReturnCallback(static fn(string $path, OcrModel $model): Result => Result::successWithArray(['cues' => [[1000, 2500, "I'm here."]], 'unread' => 0]));
        $rewriter = self::createStub(EmbeddedTrackRewriter::class);
        $rewriter->method('addBeside')->willReturnCallback(function (): Result {
            $this->added[] = [];

            return Result::logicFailure('A conversion adds no track beside the one it read.');
        });
        $rewriter->method('rewrite')->willReturnCallback(function (TaskRunFile $video, array $rewrites): Result {
            foreach ($rewrites as $rewrite) {
                self::assertInstanceOf(TrackRewrite::class, $rewrite);
                $this->rewrites[] = $rewrite;
                $this->texts[] = (string) file_get_contents((string) $rewrite->contentPath);
            }

            return Result::successWithString($this->dir . '/output.mkv');
        });
        $workflow = self::createStub(SubtitlesWorkflow::class);
        $workflow->method('finalize')->willReturnCallback(function (): Result {
            $this->finalized++;

            return Result::success();
        });
        $resultHandler = new ResultHandler(FileTransferFactory::silentLogger());
        $storedTracks = self::createStub(StoredSubtitleTracks::class);
        $storedTracks->method('byPaths')->willReturnCallback(fn(array $paths): Result => Result::successWithArray(array_filter($this->stored, static fn(string $path): bool => in_array($path, $paths, true), ARRAY_FILTER_USE_KEY)));

        return new ConvertImageBasedSubtitlesToSrtTracks(
            $config,
            self::createStub(LoggerInterface::class),
            $resultHandler,
            new ImageBasedTrackReader($mkvMerge, $provider, $container, $catalog, new OcrModels($catalog), $languageUtils, new LanguageMatcher($languageUtils), $resultHandler),
            self::createStub(SubtitleHelper::class),
            $extractor,
            $ocr,
            $rewriter,
            $workflow,
            FileTransferFactory::sameDevice(),
            LiveFileQueryFactory::create(),
            $taskOptions,
            new ImageBasedModelNeeds(new OcrModels($catalog), $catalog, $storedTracks, $languageUtils, new LanguageMatcher($languageUtils), $resultHandler),
        );
    }

    private function track(int $id, string $language, string $extension = 'sup', string $title = ''): SubtitleTrack
    {
        $track = new SubtitleTrack();
        $track->setId($id);
        $track->setStreamOrder($id);
        $track->setUid('uid' . $id);
        $track->setSourcePosition($id - 1, 4);
        $track->setLanguage($language);
        $track->setTitle($title);
        $track->setExtension($extension);
        $track->setTextSubtitles(false);
        $path = $this->dir . '/track' . $id . '.' . $extension;
        file_put_contents($path, 'PG');
        $track->setSubtitleFile(new SubtitleFile($path, new SubtitleCleanerFileData()));

        return $track;
    }

    private function srt(int $id, string $language, string $title): SubtitleTrack
    {
        $track = $this->track($id, $language, 'srt', $title);
        $track->setTextSubtitles(true);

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
}
