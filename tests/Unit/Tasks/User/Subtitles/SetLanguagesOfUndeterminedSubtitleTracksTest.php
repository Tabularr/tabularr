<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\ToolAvailability;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MediaInfo\Database\StoredSubtitleTracks;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagChecker;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageVocabulary;
use App\MediaProcessing\Subtitles\Analysis\Language\SubtitleTextStripper;
use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;
use App\MediaProcessing\Subtitles\Extraction\PictureSubtitleExtractor;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\ContainerTrackFailure;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\Ocr\PictureSubtitleOcr;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Results\BlockedReasons;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\TrackEdit\TrackPropertyRecorder;
use App\Tasks\User\Subtitles\SetLanguagesOfUndeterminedSubtitleTracks;
use App\Tools\Provisioning\OcrModel;
use App\Tools\Provisioning\OcrModelCatalog;
use App\Tools\Provisioning\OcrModels;
use App\Tools\Provisioning\OcrModelSet;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolAvailabilityFactory;

/**
 * Set Languages of Undetermined Subtitle Tracks tags each text track tagged undetermined with the
 * language its text reads as, and leaves an image-based subtitle and a track it is not sure of tagged
 * as they are, each named in the result for a person to set in Edit Tracks. The detector is the
 * real one, and the writers are doubles that record what they were asked to write.
 */
#[AllowMockObjectsWithoutExpectations]
final class SetLanguagesOfUndeterminedSubtitleTracksTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ENGLISH_FIXTURE = __DIR__ . '/../../../../Fixtures/LanguageDetection/The Harbor House (2020).en.srt';
    private const string SPANISH_FIXTURE = __DIR__ . '/../../../../Fixtures/LanguageDetection/La Casa del Puerto (2020).fr.srt';
    private const string SHORT_TEXT = "1\n00:00:01,000 --> 00:00:02,000\nHello there.\n";

    private string $dir;

    /** @var list<array{track: string, language: string}> */
    private array $mkvLanguages = [];

    /** @var list<array<int, string>> */
    private array $ffmpegLanguages = [];

    /** @var array<string, list<array{format: string, language: string}>> The subtitle tracks the library stores of each path. */
    private array $stored = [];

    /** Whether Tesseract runs, so a PGS track can be read. */
    private bool $tesseract = false;

    /** What a reading of a PGS track's sample gives. */
    private string $pictureText = '';

    /** @var list<string>|null The texts of the sampled cues, one by one, when they are not the picture text's lines. */
    private ?array $pictureTexts = null;

    /** @var list<array{models: list<string>, cues: int}> Each reading of a PGS track's sample. */
    private array $pictureReads = [];

    private string|false $previousDataDir = false;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('undetermined-subtitle-tracks');
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->dir . '/data');
        AppDataRoot::resetForTests();
        mkdir(OcrModels::directory(), 0o777, true);
        file_put_contents(OcrModels::directory() . '/eng.traineddata', 'model');
    }

    protected function tearDown(): void
    {
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
    }

    public function testAnUndeterminedEnglishTrackOfAnMkvIsTaggedEnglishWhereTheFileStands(): void
    {
        $outcome = $this->runOn('Movie.mkv', [$this->track(2, 'und', self::english(), uid: '9001')]);

        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate, 'A changed file asks the media servers for a library scan of its title.');
        self::assertSame([['track' => '9001', 'language' => 'en']], $this->mkvLanguages);
        self::assertSame([], $this->ffmpegLanguages);
        self::assertSame('Set the language of 1 subtitle track', $outcome->report?->summary);
        self::assertSame(['Subtitle 2: English'], self::tags($outcome));
    }

    /**
     * An MP4's timed text is read through the container reader, which numbers a track among the
     * subtitle streams for FFmpeg's extraction and gives its place among every stream for the
     * language, and an MP4 keeps a language only as three letters.
     */
    public function testAnMp4IsCopiedWithTheThreeLetterLanguageOnTheTracksStream(): void
    {
        $track = $this->track(0, 'und', self::spanish(), uid: '');
        $track->setStreamOrder(3);
        $track->setTextSubtitles(false);

        $outcome = $this->runOn('Movie.mp4', [$track]);

        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate, 'A changed file asks the media servers for a library scan of its title.');
        self::assertSame([[3 => 'spa']], $this->ffmpegLanguages);
        self::assertSame([], $this->mkvLanguages);
    }

    /** mkvmerge says nothing of whether a WebVTT track holds text, so its format decides. */
    public function testAWebVttTrackMkvmergeDoesNotFlagAsTextIsRead(): void
    {
        $outcome = $this->runOn('Movie.mkv', [$this->track(3, 'und', self::english(), 'vtt', uid: '9004', isText: false)]);

        self::assertTrue($outcome->changed);
        self::assertSame([['track' => '9004', 'language' => 'en']], $this->mkvLanguages);
    }

    /** A non-MKV video whose stored media information is older than the file is left, because its tracks may not be the file's. */
    public function testAnMp4WithStaleMediaInfoIsLeft(): void
    {
        $outcome = $this->runOn('Movie.mp4', [], staleMediaInfo: true);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('The stored media information is older than the file', $outcome->report?->summary);
        self::assertSame([], $this->ffmpegLanguages);
    }

    public function testATaggedTrackIsLeftAlone(): void
    {
        $outcome = $this->runOn('Movie.mkv', [$this->track(2, 'eng', self::spanish())]);

        self::assertFalse($outcome->changed);
        self::assertSame('No subtitle track is undetermined', $outcome->report?->summary);
        self::assertSame([], $this->mkvLanguages);
    }

    /**
     * Before its first file, a run asks which files wait for Tesseract: a file whose every
     * undetermined track is an image-based subtitle waits, and a file with an undetermined text track, or
     * with no undetermined track, does not.
     */
    public function testTheFilesWaitingForTesseractAreToldFromTheStoredTracks(): void
    {
        $this->stored = [
            '/tv/A.mkv' => [['format' => 'PGS', 'language' => ''], ['format' => 'PGS', 'language' => 'en']],
            '/tv/B.mkv' => [['format' => 'PGS', 'language' => 'und'], ['format' => 'UTF-8', 'language' => '']],
            '/tv/C.mkv' => [['format' => 'UTF-8', 'language' => 'en']],
            '/tv/D.mkv' => [['format' => 'VobSub', 'language' => 'und'], ['format' => 'DVB Subtitle', 'language' => '']],
        ];
        $task = $this->task([], [], false);

        $missing = $task->missingNeeds();
        self::assertSame(['No executable exists at the path configured for Tesseract (' . $this->dir . '/no-such-folder/tesseract)'], array_map(static fn($need): string => $need->cause, $missing));
        self::assertSame(['/tv/A.mkv' => 'tesseract', '/tv/D.mkv' => 'tesseract'], $task->filesWaitingFor(['/tv/A.mkv', '/tv/B.mkv', '/tv/C.mkv', '/tv/D.mkv'], $missing));
    }

    /** With Tesseract there and no model installed, the English model is what a picture track waits for. */
    public function testWithoutAModelTheEnglishModelIsMissing(): void
    {
        $this->tesseract = true;
        unlink(OcrModels::directory() . '/eng.traineddata');

        self::assertSame(["Tesseract's English model is not installed"], array_map(static fn($need): string => $need->cause, $this->task([], [], false)->missingNeeds()));
    }

    /** With Tesseract and a model there, a run checks no file. */
    public function testWithTesseractAndAModelNothingIsMissing(): void
    {
        $this->tesseract = true;

        self::assertSame([], $this->task([], [], false)->missingNeeds());
    }

    /**
     * A PGS track keeps its tag while Tesseract cannot run, and Tesseract is the cause the result
     * names, with why it cannot run and where to set it.
     */
    public function testAPgsTrackKeepsItsTagWhileTesseractCannotRun(): void
    {
        $outcome = $this->runOn('Movie.mkv', [$this->track(4, 'und', '', 'sup', isText: false)]);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('Tesseract cannot run', $outcome->report?->summary);
        self::assertTrue(BlockedReasons::contain(SetLanguagesOfUndeterminedSubtitleTracks::class, 'Tesseract cannot run'));
        self::assertSame([
            'No executable exists at the path configured for Tesseract (' . $this->dir . '/no-such-folder/tesseract).',
            ToolAvailability::FIX_HINT,
            NameMark::fromStars('To choose a language, select the video and open *Edit Tracks*.'),
        ], self::lines($outcome));
        self::assertSame([], $this->mkvLanguages);
        self::assertSame([], $this->pictureReads);
    }

    /** With Tesseract there and no model installed, the English model is the cause, with the button that installs it. */
    public function testAPgsTrackKeepsItsTagWhileNoModelIsInstalled(): void
    {
        $this->tesseract = true;
        unlink(OcrModels::directory() . '/eng.traineddata');

        $outcome = $this->runOn('Movie.mkv', [$this->track(4, 'und', '', 'sup', isText: false)]);

        self::assertTrue($outcome->isSkipped());
        self::assertSame("Tesseract's English model is not installed", $outcome->report?->summary);
        self::assertSame([
            NameMark::fromStars('Press *Install* beside *Tesseract* on *' . SettingsPath::Tools->value . '*.'),
            NameMark::fromStars('To choose a language, select the video and open *Edit Tracks*.'),
        ], self::lines($outcome));
    }

    /** Tracks left for different causes keep the general reason, which counts them and their causes. */
    public function testAnUnsureTrackAndAPictureTrackWithoutTesseractKeepTheGeneralReason(): void
    {
        $outcome = $this->runOn('Movie.mkv', [
            $this->track(3, 'und', self::SHORT_TEXT, uid: '9002'),
            $this->track(4, 'und', '', 'sup', uid: '9003', isText: false),
        ]);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('2 undetermined subtitle tracks were left, for 2 different reasons', $outcome->report?->summary);
        self::assertTrue(BlockedReasons::contain(SetLanguagesOfUndeterminedSubtitleTracks::class, (string) $outcome->report->summary));
    }

    /** A VobSub track of an MKV is read as a PGS track is, and takes the language its pictures read as. */
    public function testAVobSubTrackOfAnMkvTakesTheLanguageItsPicturesReadAs(): void
    {
        $this->tesseract = true;
        $this->pictureText = self::cueTextOf(self::english());

        $outcome = $this->runOn('Movie.mkv', [$this->track(4, 'und', 'idx', 'idx', uid: '9004', isText: false)]);

        self::assertTrue($outcome->changed);
        self::assertSame([['track' => '9004', 'language' => 'en']], $this->mkvLanguages);
    }

    /** A DVB track is read as a PGS track is, and takes the language its pictures read as. */
    public function testADvbTrackTakesTheLanguageItsPicturesReadAs(): void
    {
        $this->tesseract = true;
        $this->pictureText = self::cueTextOf(self::english());
        $dvb = $this->track(4, 'und', '', 'bin', uid: '9005', isText: false);
        $dvb->setExtension('');
        $dvb->setCodecId('S_DVBSUB');

        $outcome = $this->runOn('Movie.mkv', [$dvb]);

        self::assertTrue($outcome->changed);
        self::assertSame([['track' => '9005', 'language' => 'en']], $this->mkvLanguages);
        self::assertCount(1, $this->pictureReads);
    }

    /**
     * With Tesseract and a model installed, a PGS track's sample of cues is read with every
     * installed model and its language set by the rule a text track's is.
     */
    public function testAPgsTrackTakesTheLanguageItsPicturesReadAs(): void
    {
        $this->tesseract = true;
        $this->pictureText = self::cueTextOf(self::english());

        $outcome = $this->runOn('Movie.mkv', [$this->track(4, 'und', 'PG', 'sup', uid: '9004', isText: false)]);

        self::assertTrue($outcome->changed);
        self::assertSame([['track' => '9004', 'language' => 'en']], $this->mkvLanguages);
        self::assertSame([['models' => ['eng'], 'cues' => SetLanguagesOfUndeterminedSubtitleTracks::PICTURE_SAMPLE_CUES]], $this->pictureReads);
    }

    /** A reading Tabularr is not sure of leaves the PGS track tagged undetermined, with its reason. */
    public function testAnUnsureReadingOfAPgsTrackKeepsItsTag(): void
    {
        $this->tesseract = true;
        $this->pictureText = 'Hello there.';

        $outcome = $this->runOn('Movie.mkv', [$this->track(4, 'und', 'PG', 'sup', uid: '9004', isText: false)]);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('Tabularr is not sure of the language of any undetermined subtitle track', $outcome->report?->summary);
        self::assertStringStartsWith('Subtitle 4: Tabularr is not sure which language the text is in', self::lines($outcome)[0] ?? '');
        self::assertSame([], $this->mkvLanguages);
    }

    /**
     * A track whose cues alternate long English cues and short Spanish ones stays undetermined,
     * because Spanish holds half its cues, though the reading of its whole text is sure of
     * English. A dual subtitle, whose every cue holds both languages, stays undetermined too.
     */
    public function testATrackWhoseCuesAlternateTwoLanguagesKeepsItsTag(): void
    {
        $outcome = $this->runOn('Movie.mkv', [
            $this->track(2, 'und', self::srtOf(self::twoLanguageCues()), uid: '9001'),
            $this->track(3, 'und', self::mixed(static fn(int $i, string $en, string $es): string => $en . "\n" . $es), uid: '9002'),
        ]);

        self::assertTrue($outcome->isSkipped());
        self::assertSame([], $this->mkvLanguages);
        self::assertStringStartsWith('Subtitle 2: Tabularr is not sure which language the text is in, because another language holds more than a third of its cues. It reads most like English.', self::lines($outcome)[0] ?? '');
        self::assertStringStartsWith('Subtitle 3: Tabularr is not sure which language the text is in, because ', self::lines($outcome)[1] ?? '');
    }

    /** A track of one language with a cue of another now and then, such as a song, is still set. */
    public function testATrackWithAFewCuesOfAnotherLanguageIsStillSet(): void
    {
        $outcome = $this->runOn('Movie.mkv', [
            $this->track(2, 'und', self::mixed(static fn(int $i, string $en, string $es): string => $i % 8 === 7 ? $es : $en), uid: '9001'),
        ]);

        self::assertTrue($outcome->changed);
        self::assertSame([['track' => '9001', 'language' => 'en']], $this->mkvLanguages);
    }

    /** A picture track's sampled cues are judged the same way, cue by cue. */
    public function testAPictureTrackWhoseCuesAlternateTwoLanguagesKeepsItsTag(): void
    {
        $this->tesseract = true;
        $cues = self::twoLanguageCues();
        $this->pictureTexts = $cues;
        $this->pictureText = implode("\n", $cues);

        $outcome = $this->runOn('Movie.mkv', [$this->track(4, 'und', '', 'sup', uid: '9004', isText: false)]);

        self::assertTrue($outcome->isSkipped());
        self::assertStringContainsString('another language holds more than a third of its cues', self::lines($outcome)[0] ?? '');
    }

    public function testATrackTooShortToTellIsListedForAPerson(): void
    {
        $outcome = $this->runOn('Movie.mkv', [$this->track(3, 'und', self::SHORT_TEXT)]);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('Tabularr is not sure of the language of any undetermined subtitle track', $outcome->report?->summary);
        self::assertStringStartsWith('Subtitle 3: Tabularr is not sure which language the text is in, because there is too little text to tell.', self::lines($outcome)[0] ?? '');
        self::assertSame([], $this->mkvLanguages);
    }

    public function testASureTrackIsSetAndAnUnsureOneBesideItIsListed(): void
    {
        $outcome = $this->runOn('Movie.mkv', [
            $this->track(2, 'und', self::english(), uid: '9001'),
            $this->track(3, 'und', self::SHORT_TEXT, uid: '9002'),
            $this->track(4, 'und', '', 'sup', uid: '9003', isText: false),
        ]);

        self::assertTrue($outcome->changed);
        self::assertSame([['track' => '9001', 'language' => 'en']], $this->mkvLanguages);
        $lines = self::lines($outcome);
        self::assertCount(4, $lines);
        self::assertStringStartsWith('Subtitle 4 is an image-based subtitle (PGS)', $lines[0]);
        self::assertStringStartsWith('Subtitle 3: Tabularr is not sure', $lines[1]);
        self::assertSame(ToolAvailability::FIX_HINT, $lines[2]);
        self::assertSame(NameMark::fromStars('To choose a language Tabularr left, select the video and open *Edit Tracks*.'), $lines[3]);
    }

    public function testALanguageOutsideLanguagesToSetKeepsTheTag(): void
    {
        $outcome = $this->runOn('Movie.mkv', [$this->track(2, 'und', self::spanish())], ['languages' => ['en']]);

        self::assertTrue($outcome->isSkipped());
        self::assertSame(NameMark::fromStars('No undetermined subtitle track reads as a language in *Languages to Set*'), $outcome->report?->summary);
        self::assertSame([], $this->mkvLanguages);
    }

    public function testADryRunSaysWhatItWouldSetAndWritesNothing(): void
    {
        $outcome = $this->runOn('Movie.mkv', [$this->track(2, 'und', self::english())], dryRun: true);

        self::assertTrue($outcome->wouldChange);
        self::assertSame('Would set the language of 1 subtitle track', $outcome->report?->summary);
        self::assertSame([], $this->mkvLanguages);
    }

    /**
     * @param list<SubtitleTrack> $tracks
     * @param array<string, mixed> $options
     */
    private function runOn(string $video, array $tracks, array $options = [], bool $dryRun = false, bool $staleMediaInfo = false): ProcessOutcome
    {
        $path = $this->dir . '/' . $video;
        file_put_contents($path, 'video');
        $result = $this->task($tracks, $options, $dryRun, $staleMediaInfo)->processItem(new TaskRunFile($path));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    /**
     * @param list<SubtitleTrack> $tracks
     * @param array<string, mixed> $options
     */
    private function task(array $tracks, array $options, bool $dryRun, bool $staleMediaInfo = false): SetLanguagesOfUndeterminedSubtitleTracks
    {
        $containerTracks = self::createStub(ContainerSubtitleTracks::class);
        $containerTracks->method('read')->willReturn($staleMediaInfo
            ? Result::invalidMetadataFailure('stale')->withFailureReason(ContainerTrackFailure::StaleMediaInfo)
            : Result::successWithObject(new SubtitleTrackCollection($tracks), 'ok'));
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => $dryRun]));
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $languageUtils = new LanguageUtils();

        $provider = self::createStub(SubtitleTrackProvider::class);
        $provider->method('getTrackCollection')->willReturn(Result::successWithObject(new SubtitleTrackCollection($tracks), 'ok'));
        $mkvMerge = self::createStub(MkvMergeProvider::class);
        $mkvMerge->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $extractor = self::createStub(PictureSubtitleExtractor::class);
        $extractor->method('extract')->willReturn(Result::success());

        $mkvPropEdit = $this->createMock(MkvPropEditProcessor::class);
        $mkvPropEdit->method('setTrackLanguage')->willReturnCallback(function (string $track, string $language) use (&$mkvPropEdit): MkvPropEditProcessor {
            $this->mkvLanguages[] = ['track' => $track, 'language' => $language];

            return $mkvPropEdit;
        });
        $mkvPropEdit->method('applyTrackProperties')->willReturn(Result::success());
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->method('updateTrackLanguages')->willReturnCallback(function (TaskRunFile $file, array $languages): Result {
            /** @var array<int, string> $languages */
            $this->ffmpegLanguages[] = $languages;

            return Result::success();
        });
        $ffmpeg->method('finalize')->willReturn(Result::success());
        $recorder = self::createStub(TrackPropertyRecorder::class);
        $recorder->method('read')->willReturn(Result::successWithArray([]));
        $availability = ToolAvailabilityFactory::configured(['tesseract' => $this->tesseract ? $this->plantedTesseract() : $this->dir . '/no-such-folder/tesseract']);
        $catalog = new OcrModelCatalog(['eng' => ['English', hash('sha256', 'model'), 5, OcrModelSet::English]]);
        $storedTracks = self::createStub(StoredSubtitleTracks::class);
        $storedTracks->method('byPaths')->willReturnCallback(fn(array $paths): Result => Result::successWithArray(array_filter($this->stored, static fn(string $path): bool => in_array($path, $paths, true), ARRAY_FILTER_USE_KEY)));
        $ocr = self::createStub(PictureSubtitleOcr::class);
        $ocr->method('sample')->willReturnCallback(
            function (string $path, array $models, int $count): Result {
                $codes = [];
                foreach ($models as $model) {
                    $codes[] = $model instanceof OcrModel ? $model->code : '';
                }
                $this->pictureReads[] = ['models' => $codes, 'cues' => $count];

                return Result::successWithArray(['text' => $this->pictureText, 'cues' => $count, 'texts' => $this->pictureTexts ?? explode("\n", $this->pictureText)]);
            },
        );

        return new SetLanguagesOfUndeterminedSubtitleTracks(
            $config,
            self::createStub(LoggerInterface::class),
            new ResultHandler(FileTransferFactory::silentLogger()),
            $mkvMerge,
            $provider,
            $containerTracks,
            self::createStub(SubtitleHelper::class),
            $extractor,
            CueListLoaderFactory::real(),
            new LanguageTagChecker(new TextLanguageDetector(new SubtitleTextStripper(), new LanguageVocabulary()), $languageUtils),
            $languageUtils,
            new LanguageMatcher($languageUtils),
            $mkvPropEdit,
            $ffmpeg,
            $recorder,
            LiveFileQueryFactory::create(),
            $taskOptions,
            $availability,
            new OcrModels($catalog),
            $catalog,
            $ocr,
            $storedTracks,
        );
    }

    /** A program standing in for Tesseract, which the run asks whether it can run and never starts. */
    private function plantedTesseract(): string
    {
        $path = $this->dir . '/bin/tesseract' . (DIRECTORY_SEPARATOR === '\\' ? '.bat' : '');
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o777, true);
        }
        file_put_contents($path, DIRECTORY_SEPARATOR === '\\' ? "@echo off\r\necho tesseract 5.5.0\r\n" : "#!/bin/sh\necho tesseract 5.5.0\n");
        chmod($path, 0o755);

        return $path;
    }

    /** The text of an SRT file's cues, one line each, as a reading of its pictures would give it. */
    private static function cueTextOf(string $srt): string
    {
        return implode("\n", array_filter(
            preg_split('/\R/', $srt) ?: [],
            static fn(string $line): bool => trim($line) !== '' && !ctype_digit(trim($line)) && !str_contains($line, '-->'),
        ));
    }

    /** A subtitle track whose extracted copy already holds the given text. */
    private function track(int $id, string $language, string $text, string $extension = 'srt', string $uid = '', bool $isText = true): SubtitleTrack
    {
        $track = new SubtitleTrack();
        $track->setId($id);
        $track->setStreamOrder($id);
        $track->setSourcePosition($id - 1, 4);
        $track->setUid($uid);
        $track->setLanguage($language);
        $track->setExtension($extension);
        $track->setTextSubtitles($isText);
        $path = $this->dir . '/track' . $id . '.' . $extension;
        file_put_contents($path, $text);
        $track->setSubtitleFile(new SubtitleFile($path, new SubtitleCleanerFileData()));

        return $track;
    }

    /**
     * An SRT file of the English fixture's cue times whose each cue's text `$text` makes from its
     * number and the English and Spanish fixtures' texts of the same number.
     *
     * @param \Closure(int, string, string): string $text
     */
    private static function mixed(\Closure $text): string
    {
        $blocks = static fn(string $srt): array => array_values(array_filter(preg_split('/\R\R+/', trim($srt)) ?: []));
        $english = $blocks(self::english());
        $spanish = $blocks(self::spanish());
        $out = [];
        foreach ($english as $i => $block) {
            $lines = preg_split('/\R/', $block) ?: [];
            $other = preg_split('/\R/', $spanish[$i % count($spanish)]) ?: [];
            $out[] = ($i + 1) . "\n" . ($lines[1] ?? '') . "\n" . $text($i, implode("\n", array_slice($lines, 2)), implode("\n", array_slice($other, 2))) . "\n";
        }

        return implode("\n", $out);
    }

    /**
     * Sixty cues that alternate English and Spanish: each English cue holds the text of two of the
     * English fixture's cues, and each Spanish cue is one word that Portuguese has too, so the whole text
     * reads surely as English and only the count of the cues shows the second language.
     *
     * @return list<string>
     */
    private static function twoLanguageCues(): array
    {
        $texts = static fn(string $srt): array => array_values(array_map(
            static fn(string $block): string => implode("\n", array_slice(preg_split('/\R/', $block) ?: [], 2)),
            array_filter(preg_split('/\R\R+/', trim($srt)) ?: []),
        ));
        $english = $texts(self::english());
        $spanish = ['Todo.', 'Está.', 'Nada.'];
        $cues = [];
        for ($i = 0; $i < 60; $i++) {
            $cues[] = $i % 2 === 0
                ? $english[$i % count($english)] . "\n" . $english[($i + 1) % count($english)]
                : $spanish[intdiv($i, 2) % count($spanish)];
        }

        return $cues;
    }

    /**
     * An SRT file of the given cues, two seconds each.
     *
     * @param list<string> $cues
     */
    private static function srtOf(array $cues): string
    {
        $time = static fn(int $seconds): string => sprintf('00:%02d:%02d,000', intdiv($seconds, 60), $seconds % 60);
        $out = [];
        foreach ($cues as $i => $text) {
            $out[] = ($i + 1) . "\n" . $time($i * 3) . ' --> ' . $time($i * 3 + 2) . "\n" . $text . "\n";
        }

        return implode("\n", $out);
    }

    private static function english(): string
    {
        return (string) file_get_contents(self::ENGLISH_FIXTURE);
    }

    private static function spanish(): string
    {
        return (string) file_get_contents(self::SPANISH_FIXTURE);
    }

    /** @return list<string> */
    private static function lines(ProcessOutcome $outcome): array
    {
        return array_values(array_map(
            static fn(FileReportDetail $detail): string => $detail->text,
            array_filter($outcome->report->details ?? [], static fn(FileReportDetail $detail): bool => $detail->kind === FileReportDetail::TEXT),
        ));
    }

    /** @return list<string> */
    private static function tags(ProcessOutcome $outcome): array
    {
        $tags = [];
        foreach ($outcome->report->details ?? [] as $detail) {
            foreach ($detail->kind === FileReportDetail::TAGS ? $detail->items : [] as $item) {
                $tags[] = $item['text'];
            }
        }

        return $tags;
    }
}
