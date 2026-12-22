<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\AppDataRoot;
use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Database\StoredSubtitleTracks;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\MovLanguageRefusal;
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
use App\Tasks\Batch\Results\OutputCues;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\TaskModel;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Subtitles\AddSrtTrackFromImageBasedSubtitles;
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
 * Add SRT Tracks from Image-Based Subtitles reads each image-based track with the model of its
 * language, adds what it read as an SRT track right after the track, and holds the new video in
 * Staged Files for a person to check, whatever Finished Output says. The reading is a double, and
 * the mux is a double that records the tracks it was asked to add.
 */
#[AllowMockObjectsWithoutExpectations]
final class AddSrtTrackFromImageBasedSubtitlesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var Result<null>|null What the rewriter answers a dry run's question, success when null. */
    private ?Result $dryRunRefusal = null;

    private string $dir;

    private string|false $previousDataDir = false;

    /** @var list<list<SubtitleTrackAddition>> The tracks each mux was asked to add. */
    private array $added = [];

    /** @var list<string> The SRT text of each track added, read when the mux was asked. */
    private array $texts = [];

    /** How many times the output was installed or held. */
    private int $finalized = 0;

    /** @var array<string, list<array{format: string, language: string}>> The subtitle tracks MediaInfo stored of each path. */
    private array $stored = [];

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('image-based-tracks');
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

    public function testAnEnglishPgsTrackGetsAnSrtTrackBesideItAndTheVideoWaits(): void
    {
        $file = new TaskRunFile($this->video('Movie.mkv'));
        $outcome = $this->runOn($file, [$this->track(3, 'eng', title: 'English')]);

        self::assertCount(1, $this->added);
        self::assertEquals(TrackRewrite::atStreamIndex(3, 'uid3'), $this->added[0][0]->after);
        self::assertSame('English (Converted from PGS)', $this->added[0][0]->name);
        self::assertFalse($this->added[0][0]->takesDefault, 'The new track is not the Default, so a player shows what it showed before.');
        self::assertSame("1\n00:00:01,000 --> 00:00:02,500\nI'm here.\n", $this->texts[0]);
        self::assertTrue($file->holdsOutput(), 'Every output waits, whatever Finished Output says.');
        self::assertSame(1, $this->finalized);
        self::assertTrue($outcome->changed);
        self::assertSame('Tesseract can misread a cue of an image-based subtitle, so the video waits for you to check its new SRT tracks.', $outcome->reviewReason);
        self::assertSame('Added 1 SRT track read from an image-based subtitle', $outcome->report?->summary);
        self::assertSame([], self::lines($outcome), 'a track whose every cue was read gives the row no line');
        self::assertEquals([new OutputCues(OutputCues::track(0), 1)], $outcome->report->outputCues, 'the cue count goes with the new track, to the Outputs table');
    }

    public function testAnMp4TrackIsAddressedByItsPlaceAmongTheSubtitles(): void
    {
        $this->runOn(new TaskRunFile($this->video('Movie.mp4')), [$this->track(1, 'eng', 'sup')]);

        self::assertEquals(TrackRewrite::atSubtitleOrdinal(1), $this->added[0][0]->after);
        self::assertSame('Converted from PGS', $this->added[0][0]->name);
    }

    /** A second run adds nothing twice: the SRT track an earlier run added is found by its title and language. */
    public function testATrackThatAlreadyHasItsSrtTrackIsLeftWithALine(): void
    {
        $result = $this->task([$this->track(3, 'eng', title: 'English'), $this->srt(4, 'eng', 'English (Converted from PGS)')], false)
            ->processItem(new TaskRunFile($this->video('Movie.mkv')));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([], $this->added);
        self::assertSame('Every image-based subtitle track already has the SRT track an earlier run added', $outcome->report?->summary);
        self::assertSame(['Subtitle 3 already has the SRT track English (Converted from PGS), which an earlier run added.'], self::lines($outcome));
    }

    /** Tracks left for different causes are counted in the headline, with a line for each track below it. */
    public function testTracksLeftForDifferentCausesAreCountedWithALineForEach(): void
    {
        $result = $this->task([$this->track(3, 'eng', title: 'English'), $this->srt(4, 'eng', 'English (Converted from PGS)'), $this->track(5, 'und')], false)
            ->processItem(new TaskRunFile($this->video('Movie.mkv')));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([], $this->added);
        self::assertSame('2 image-based subtitle tracks cannot be read, for 2 different reasons', $outcome->report?->summary);
        self::assertSame([
            'Subtitle 3 already has the SRT track English (Converted from PGS), which an earlier run added.',
            'Subtitle 5 is tagged undetermined, so Tabularr does not know which language to read it in.',
            NameMark::of('Set Languages of Undetermined Subtitle Tracks') . ' reads the language of a track tagged undetermined.',
        ], self::lines($outcome));
    }

    /**
     * Without the English model, Run Task names it on the task's tile and a run's check before its
     * first file finds each video whose English track waits for it, as for Convert Embedded
     * Image-Based Subtitles to SRT Files.
     */
    public function testAVideoWhoseTrackWaitsForTheEnglishModelIsFoundBeforeTheRun(): void
    {
        unlink(OcrModels::directory() . '/eng.traineddata');
        $this->stored = [
            '/tv/A.mkv' => [['format' => 'PGS', 'language' => 'en']],
            '/tv/B.mkv' => [['format' => 'UTF-8', 'language' => 'en']],
            '/tv/C.mp4' => [['format' => 'VobSub', 'language' => 'en'], ['format' => 'PGS', 'language' => 'und']],
        ];
        $task = $this->task([], false);

        $missing = $task->missingNeeds();
        self::assertSame(["Tesseract's English model is not installed"], array_map(static fn($need): string => $need->cause, $missing));
        self::assertSame(['/tv/A.mkv' => 'tesseract', '/tv/C.mp4' => 'tesseract'], $task->filesWaitingFor(['/tv/A.mkv', '/tv/B.mkv', '/tv/C.mp4'], $missing));
        self::assertContains(TaskModel::TesseractEnglish, (new TaskRegistry())->get('2cb5ac23')?->getModels() ?? []);
    }

    public function testADryRunReadsAndAddsNothing(): void
    {
        $result = $this->task([$this->track(3, 'eng')], true)->processItem(new TaskRunFile($this->video('Movie.mkv')));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->wouldChange);
        self::assertSame([], $this->added);
        self::assertSame('Would add 1 SRT track read from an image-based subtitle', $outcome->report?->summary);
    }

    /** A dry run over a MOV the rewrite would skip for a language its table lacks says so, as the real run skips it. */
    public function testADryRunOverAMovTheRewriteWouldSkipIsTheRefusal(): void
    {
        $this->dryRunRefusal = Result::invalidArgumentFailure('A MOV file cannot hold the language code "fil". Convert this video to MKV first', LogLevel::Info, MovLanguageRefusal::NotHeld);

        $result = $this->task([$this->track(3, 'eng')], true)->processItem(new TaskRunFile($this->video('Movie.mov')));

        self::assertNotNull(MovLanguageRefusal::in($result), $result->getMessage());
        self::assertSame([], $this->added);
    }

    /** Finished Output defaults to Always Wait, as Split Multi-Episode Files declares it. */
    public function testFinishedOutputDefaultsToAlwaysWait(): void
    {
        $definition = (new TaskRegistry())->get('2cb5ac23');

        self::assertNotNull($definition);
        self::assertSame(FinishedOutput::AlwaysWait->value, $definition->getDefaultOptions()[FinishedOutput::OPTION] ?? null);
        self::assertTrue($definition->stagesOutput());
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
    private function task(array $tracks, bool $dryRun): AddSrtTrackFromImageBasedSubtitles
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
        $rewriter->method('checkInADryRun')->willReturnCallback(fn(): Result => $this->dryRunRefusal ?? Result::success());
        $rewriter->method('addBeside')->willReturnCallback(function (TaskRunFile $video, array $additions): Result {
            $added = [];
            foreach ($additions as $addition) {
                self::assertInstanceOf(SubtitleTrackAddition::class, $addition);
                $added[] = $addition;
                $this->texts[] = (string) file_get_contents($addition->contentPath);
            }
            $this->added[] = $added;

            return Result::successWithObject(new AddedSubtitleTracks($this->dir . '/output.mkv', array_map(static fn(int $i): array => ['ordinal' => 2 * $i + 1, 'sourceOrdinal' => 2 * $i], array_keys($added))));
        });
        $workflow = self::createStub(SubtitlesWorkflow::class);
        $workflow->method('finalize')->willReturnCallback(function (): Result {
            $this->finalized++;

            return Result::success();
        });
        $resultHandler = new ResultHandler(FileTransferFactory::silentLogger());
        $storedTracks = self::createStub(StoredSubtitleTracks::class);
        $storedTracks->method('byPaths')->willReturnCallback(fn(array $paths): Result => Result::successWithArray(array_filter($this->stored, static fn(string $path): bool => in_array($path, $paths, true), ARRAY_FILTER_USE_KEY)));

        return new AddSrtTrackFromImageBasedSubtitles(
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
