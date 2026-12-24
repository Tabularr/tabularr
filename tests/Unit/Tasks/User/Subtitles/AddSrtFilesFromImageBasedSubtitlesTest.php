<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MediaInfo\Database\StoredSubtitleTracks;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Dvd\DvdSubtitleStream;
use App\MediaProcessing\Subtitles\Extraction\PictureSubtitleExtractor;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\Ocr\PictureSubtitleOcr;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Results\BlockedReasons;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\OutputCues;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\User\Subtitles\AddSrtFilesFromImageBasedSubtitles;
use App\Tasks\User\Subtitles\ImageBasedModelNeeds;
use App\Tools\Provisioning\OcrModel;
use App\Tools\Provisioning\OcrModelCatalog;
use App\Tools\Provisioning\OcrModels;
use App\Tools\Provisioning\OcrModelSet;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\OutputTempPaths;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Add SRT Files from Image-Based Subtitles reads each PGS track with the model of its
 * language and holds the SRT file beside the video in Staged Files for a person to check, whatever
 * Finished Output says. A track it cannot read is named with the reason. The reading is a double
 * that answers the cues a track would give, and the extraction writes nothing.
 */
#[AllowMockObjectsWithoutExpectations]
final class AddSrtFilesFromImageBasedSubtitlesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    /** How many cues the OCR double says it read no text in. */
    private int $unread = 0;

    private string|false $previousDataDir = false;

    /** @var list<string> The model each reading used. */
    private array $reads = [];

    /** How many times the run extracted tracks. */
    private int $extractions = 0;

    /** @var Result<null>|null What the extraction answers, a success when null. */
    private ?Result $extraction = null;

    /** The logger of the task's result handler, which a test reads. */
    private ?SpyLogger $logs = null;

    /** @var array<string, list<array{format: string, language: string}>> The subtitle tracks the library stores of each path. */
    private array $stored = [];

    /** @var list<bool> Whether each read of another container's tracks kept its DVB tracks. */
    private array $withDvb = [];

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('picture-subtitles');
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

    public function testAnEnglishPgsTrackWaitsAsAnSrtFileBesideTheVideo(): void
    {
        $outcome = $this->runOn('Movie.mkv', [$this->track(3, 'eng')]);

        self::assertTrue($outcome->isStaged());
        self::assertSame(AddSrtFilesFromImageBasedSubtitles::WAITS, $outcome->reviewReason);
        self::assertCount(1, $outcome->stagedFiles);
        $file = $outcome->stagedFiles[0];
        self::assertSame(StagedFileRole::Beside, $file->role);
        self::assertSame($this->dir . DIRECTORY_SEPARATOR . 'Movie.en.srt', $file->finalPath);
        self::assertSame("1\n00:00:01,000 --> 00:00:02,500\nI'm here.\n\n2\n00:00:03,000 --> 00:00:04,000\n♪ Hello ♪\n", file_get_contents($file->tempPath));
        self::assertSame(['eng'], $this->reads);
        self::assertSame('Read 1 image-based subtitle track as text', $outcome->report?->summary);
        self::assertSame([], self::lines($outcome), 'a track whose every cue was read gives the row no line');
        self::assertEquals([new OutputCues('Movie.en.srt', 2)], $outcome->report->outputCues, 'the cue count goes with the file, to the Outputs table');
    }

    /** A track with a cue Tesseract read no text in gives the row one short line, and its file the same note. */
    public function testACueLeftOutIsTheRowsOnlyLine(): void
    {
        $this->unread = 1;
        $outcome = $this->runOn('Movie.mkv', [$this->track(3, 'eng')]);

        self::assertSame(['Track 3 [EN]: 1 cue left out, Tesseract read no text in it.'], self::lines($outcome));
        self::assertNotNull($outcome->report);
        self::assertEquals([new OutputCues('Movie.en.srt', 2, '1 cue left out, Tesseract read no text in it.')], $outcome->report->outputCues);
    }

    /**
     * The reason on the Staged Files row stands for a file of every language the task reads, and
     * a share of cues that still need a correction was measured on real subtitles of English alone,
     * while drawn subtitles of the other languages needed more, up to 29 cues in a hundred in Greek.
     */
    public function testTheStagedReasonNamesNoShareMeasuredOnEnglishAlone(): void
    {
        self::assertDoesNotMatchRegularExpression('/\bin a hundred\b|\bpercent\b|%|\b(one|two|three|\d+) (to|or) (one|two|three|\d+)\b/i', AddSrtFilesFromImageBasedSubtitles::WAITS);
    }

    /** The reason stands on the Staged Files row as a sentence of its own, as every other task's reason does. */
    public function testTheStagedReasonEndsAsASentence(): void
    {
        self::assertStringEndsWith('.', AddSrtFilesFromImageBasedSubtitles::WAITS);
    }

    /**
     * The reason says Tesseract can misread a cue, as Add SRT Tracks from Image-Based Subtitles
     * says it, because a run whose cues all read right waits all the same.
     */
    public function testTheStagedReasonSaysTesseractCanMisreadACue(): void
    {
        self::assertSame(
            'Tesseract can misread a cue of an image-based subtitle, so the SRT file waits for you to check it in Edit Subtitles.',
            NameMark::plain(AddSrtFilesFromImageBasedSubtitles::WAITS),
        );
    }

    public function testAVobSubTrackOfAnMkvWaitsAsAnSrtFileToo(): void
    {
        $outcome = $this->runOn('Movie.mkv', [$this->track(3, 'eng', 'idx')]);

        self::assertTrue($outcome->isStaged());
        self::assertSame($this->dir . DIRECTORY_SEPARATOR . 'Movie.en.srt', $outcome->stagedFiles[0]->finalPath);
        self::assertSame(['eng'], $this->reads);
    }

    public function testADvbTrackOfAnMkvWaitsAsAnSrtFileToo(): void
    {
        $dvb = $this->track(3, 'eng', '');
        $dvb->setCodecId('S_DVBSUB');

        $outcome = $this->runOn('Movie.mkv', [$dvb]);

        self::assertTrue($outcome->isStaged());
        self::assertSame($this->dir . DIRECTORY_SEPARATOR . 'Movie.en.srt', $outcome->stagedFiles[0]->finalPath);
        self::assertSame(['eng'], $this->reads);
        self::assertSame(1, $this->extractions);
    }

    /**
     * A VobSub track and a DVB track of a container other than MKV, such as a recording kept as an
     * MP4 or a transport stream, are read as an MKV's are, through the tracks FFmpeg numbers.
     */
    public function testAVobSubAndADvbTrackOfAnotherContainerWaitAsSrtFiles(): void
    {
        $vobSub = $this->track(0, 'eng', 'idx');
        $dvb = $this->track(1, 'spa', 'ts');
        $dvb->setCodecId('S_DVBSUB');
        file_put_contents(OcrModels::directory() . '/spa.traineddata', 'spanish');

        // A cleared Track Languages to Convert reads every language, the Spanish track too.
        $outcome = $this->runOn('Movie.mp4', [$vobSub, $dvb], options: ['languages' => []]);

        self::assertTrue($outcome->isStaged());
        self::assertSame(['Movie.en.srt', 'Movie.es.srt'], array_map(static fn($file): string => basename($file->finalPath), $outcome->stagedFiles));
        self::assertSame(['eng', 'spa'], $this->reads);
        self::assertSame([true], $this->withDvb);
    }

    public function testAForcedAndAHearingImpairedTrackTakeTheirOwnNames(): void
    {
        $forced = $this->track(3, 'eng');
        $forced->setForced(true);
        $sdh = $this->track(4, 'eng');
        $sdh->setHearingImpaired(true);

        $outcome = $this->runOn('Movie.mkv', [$forced, $sdh]);

        self::assertSame(['Movie.en.forced.srt', 'Movie.en.sdh.srt'], array_map(static fn($file): string => basename($file->finalPath), $outcome->stagedFiles));
    }

    /**
     * A model that is not installed is the cause the person acts on, so it is the file's headline and
     * the button that installs it follows, rather than a headline that says only that nothing could be
     * converted.
     */
    public function testATrackWhoseModelIsNotInstalledNamesTheModelAndTheButtonThatInstallsIt(): void
    {
        $outcome = $this->runOn('Movie.mkv', [$this->track(3, 'spa')], options: ['languages' => []]);

        self::assertTrue($outcome->isSkipped());
        self::assertSame("Tesseract's Spanish model is not installed", $outcome->report?->summary);
        self::assertSame([NameMark::fromStars('Press *Install* beside *Other Subtitle Languages* on *' . SettingsPath::Tools->value . '*.')], self::lines($outcome));
        self::assertTrue(BlockedReasons::contain(AddSrtFilesFromImageBasedSubtitles::class, (string) $outcome->report->summary));
        self::assertSame([], $this->reads);
    }

    /** Run #9915: every file's English track met a missing English model, so that is each file's headline. */
    public function testTwoEnglishTracksWithoutTheEnglishModelNameTheModelOnce(): void
    {
        unlink(OcrModels::directory() . '/eng.traineddata');

        $outcome = $this->runOn('Movie.mkv', [$this->track(1, 'eng'), $this->track(2, 'eng')]);

        self::assertTrue($outcome->isSkipped());
        self::assertSame("Tesseract's English model is not installed", $outcome->report?->summary);
        self::assertSame([NameMark::fromStars('Press *Install* beside *Tesseract* on *' . SettingsPath::Tools->value . '*.')], self::lines($outcome));
    }

    /**
     * Before its first file, a run asks which files wait for a model that is not installed, from the
     * tracks the library stores: a file whose picture tracks all wait for the English model waits, a
     * file with a track another model reads does not, and an undetermined track waits for no model.
     */
    public function testTheFilesWaitingForAModelAreToldFromTheStoredTracks(): void
    {
        unlink(OcrModels::directory() . '/eng.traineddata');
        $this->stored = [
            '/tv/A.mkv' => [['format' => 'PGS', 'language' => 'en'], ['format' => 'UTF-8', 'language' => 'fr']],
            '/tv/B.mkv' => [['format' => 'PGS', 'language' => 'en'], ['format' => 'PGS', 'language' => '']],
            '/tv/C.mkv' => [['format' => 'PGS', 'language' => '']],
            '/tv/D.mkv' => [['format' => 'VobSub', 'language' => 'en'], ['format' => 'DVB Subtitle', 'language' => 'es']],
        ];
        $task = $this->task([], false);

        $missing = $task->missingNeeds();
        self::assertSame(["Tesseract's English model is not installed", 'The Tesseract models of other subtitle languages are not installed'], array_map(static fn($need): string => $need->cause, $missing));
        self::assertSame([NameMark::fromStars('Press *Install* beside *Tesseract* on *' . SettingsPath::Tools->value . '*.'), NameMark::fromStars('Press *Install* beside *Other Subtitle Languages* on *' . SettingsPath::Tools->value . '*.')], array_map(static fn($need): string => $need->step, $missing));
        self::assertSame(['/tv/A.mkv' => 'tesseract', '/tv/B.mkv' => 'tesseract', '/tv/D.mkv' => 'tesseract'], $task->filesWaitingFor(['/tv/A.mkv', '/tv/B.mkv', '/tv/C.mkv', '/tv/D.mkv', '/tv/E.mkv'], $missing));
    }

    /** A file with a track an installed model reads can be worked on, and a language the option leaves out waits for nothing. */
    public function testAFileWithATrackAnInstalledModelReadsIsNotWaiting(): void
    {
        $this->stored = [
            '/tv/A.mkv' => [['format' => 'PGS', 'language' => 'en'], ['format' => 'PGS', 'language' => 'es']],
            '/tv/B.mkv' => [['format' => 'PGS', 'language' => 'es']],
        ];
        $task = $this->task([], false, ['languages' => []]);
        $missing = $task->missingNeeds();

        self::assertSame(['tesseract-languages'], array_map(static fn($need): string => $need->key, $missing));
        self::assertSame(['/tv/B.mkv' => 'tesseract-languages'], $task->filesWaitingFor(['/tv/A.mkv', '/tv/B.mkv'], $missing));
        self::assertSame([], $this->task([], false, ['languages' => ['en']])->filesWaitingFor(['/tv/B.mkv'], $missing));
    }

    /** With every model installed, a run checks no file. */
    public function testWithEveryModelInstalledNothingIsMissing(): void
    {
        file_put_contents(OcrModels::directory() . '/spa.traineddata', 'spanish');

        self::assertSame([], $this->task([], false)->missingNeeds());
    }

    /** Track Languages to Convert is the person's own choice, so a file it leaves wholly is skipped and not blocked. */
    public function testEveryTrackLeftOutByTheLanguagesOptionIsAnOrdinarySkip(): void
    {
        $outcome = $this->runOn('Movie.mkv', [$this->track(3, 'spa')], options: ['languages' => ['en']]);

        self::assertTrue($outcome->isSkipped());
        self::assertSame(NameMark::of('Track Languages to Convert') . ' leaves out the language of every image-based subtitle track', $outcome->report?->summary);
        self::assertFalse(BlockedReasons::contain(AddSrtFilesFromImageBasedSubtitles::class, (string) $outcome->report->summary));
    }

    public function testAnUndeterminedTrackAndALanguageWithNoModelAreNamed(): void
    {
        $outcome = $this->runOn('Movie.mkv', [$this->track(3, 'und'), $this->track(4, 'jpn')], options: ['languages' => []]);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('2 image-based subtitle tracks cannot be converted, for 2 different reasons', $outcome->report?->summary);
        self::assertTrue(BlockedReasons::contain(AddSrtFilesFromImageBasedSubtitles::class, (string) $outcome->report->summary));
        self::assertSame([
            'Subtitle 3 is tagged undetermined, so Tabularr does not know which language to read it in.',
            'Subtitle 4 is in Japanese, which Tabularr has no model to read.',
            NameMark::fromStars('*Set Languages of Undetermined Subtitle Tracks* reads the language of a track tagged undetermined.'),
        ], self::lines($outcome));
    }

    /**
     * Set Languages of Undetermined Subtitle Tracks reads only an MKV, an MP4, or an M4V, so the line
     * of an undetermined track of a transport stream names Convert to MKV as the step before it.
     */
    public function testAnUndeterminedTrackOfATransportStreamNamesConvertToMkvFirst(): void
    {
        $dvb = $this->track(1, 'und', 'ts');
        $dvb->setCodecId('S_DVBSUB');

        $outcome = $this->runOn('Movie.ts', [$dvb]);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('Every image-based subtitle track of the video is tagged undetermined', $outcome->report?->summary);
        self::assertSame([
            NameMark::fromStars('*Set Languages of Undetermined Subtitle Tracks* reads the language of a track tagged undetermined once *Convert to MKV* has made the video an MKV file.'),
        ], self::lines($outcome));
    }

    /** A VobSub track of a VOB or an MPG file holds no language and no colors, so its line says it cannot be read. */
    public function testAVobSubTrackOfAVobOrAnMpgFileIsNamedAsUnreadable(): void
    {
        foreach (['vob' => 'VOB', 'mpg' => 'MPG'] as $extension => $container) {
            $outcome = $this->runOn('Movie.' . $extension, [$this->track(1, 'eng', 'idx')]);

            self::assertTrue($outcome->isSkipped());
            self::assertSame('The ' . $container . ' file holds neither the language nor the colors of its VobSub subtitles, so Tabularr cannot read them', $outcome->report?->summary);
            self::assertSame([], self::lines($outcome));
        }
        self::assertSame([], $this->reads);
    }

    /** The same track with its DVD's IFO file beside the VOB is read in the language of that file. */
    public function testAVobSubTrackOfAVobWhoseIfoFileIsKnownIsRead(): void
    {
        $track = $this->track(1, 'en', 'idx');
        $track->setDvdStream(new DvdSubtitleStream(0x20, 'en', array_fill(0, 16, 0), 576));

        $outcome = $this->runOn('VTS_01_1.VOB', [$track]);

        self::assertFalse($outcome->isSkipped());
        self::assertSame('Read 1 image-based subtitle track as text', $outcome->report?->summary);
        self::assertCount(1, $this->reads);
    }

    /** Where the track says why the DVD does not describe it, the row says that under its reason, so a person knows the file to look for. */
    public function testTheRowOfAVobSubTrackNamesTheMissingIfoFile(): void
    {
        $track = $this->track(1, 'eng', 'idx');
        $track->setDvdGap('VTS_01_0.IFO is not beside the VOB file.');

        $outcome = $this->runOn('VTS_01_1.vob', [$track]);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('The VOB file holds neither the language nor the colors of its VobSub subtitles, so Tabularr cannot read them', $outcome->report?->summary);
        self::assertSame(['VTS_01_0.IFO is not beside the VOB file.'], self::lines($outcome));
    }

    public function testAnSrtFileOfTheSameNameIsLeftAndTheTrackIsNamed(): void
    {
        file_put_contents($this->dir . '/Movie.en.srt', "1\n00:00:01,000 --> 00:00:02,000\nMine.\n");

        $outcome = $this->runOn('Movie.mkv', [$this->track(3, 'eng')]);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('A subtitle file of the name the SRT file would take is already beside the video', $outcome->report?->summary);
        self::assertSame(['Subtitle 3 would be written as Movie.en.srt.'], self::lines($outcome));
    }

    public function testAVideoWithoutAPictureSubtitleIsLeft(): void
    {
        $outcome = $this->runOn('Movie.mkv', [$this->track(3, 'eng', 'srt')]);

        self::assertFalse($outcome->changed);
        self::assertSame('The video has no image-based subtitle track', $outcome->report?->summary);
    }

    /**
     * A refused track copy logged "Could not extract the image-based subtitles | cause: ..." twice, once
     * here and once where the batch processor logs the failure the task returns, so the Events page
     * showed it twice. The task returns it with its cause, and the one log is the batch processor's.
     */
    public function testARefusedTrackCopyIsLoggedOnceWhereTheFailureIsReturned(): void
    {
        $this->logs = new SpyLogger();
        $this->extraction = Result::fileSystemFailure('Could not extract the image-based subtitles')
            ->withCause(Result::fileSystemFailure('The disk of /tmp has 598 KB free, less than the 1,005 KB the copy of the image-based subtitles of Movie.mkv needs, so it was not written.'));
        $path = $this->dir . '/Movie.mkv';
        file_put_contents($path, 'video');

        $result = $this->task([$this->track(3, 'eng')], false)->processItem(new TaskRunFile($path));

        self::assertTrue($result->isFailure());
        self::assertSame([], array_values(array_filter(self::loggedLines($this->logs), static fn(string $line): bool => str_contains($line, 'Could not extract'))));
        $result->log(new ResultHandler($this->logs));
        $lines = array_values(array_filter(self::loggedLines($this->logs), static fn(string $line): bool => str_contains($line, 'Could not extract')));
        self::assertCount(1, $lines);
        self::assertStringContainsString('598 KB free', (string) array_first($lines));
    }

    public function testADryRunReadsNothing(): void
    {
        $outcome = $this->runOn('Movie.mkv', [$this->track(3, 'eng')], dryRun: true);

        self::assertTrue($outcome->wouldChange);
        self::assertSame([], $this->reads);
        self::assertSame([], self::lines($outcome), 'a dry run names no file and counts no cue');
    }

    /** @return list<string> Every line the logger was given. */
    private static function loggedLines(SpyLogger $logger): array
    {
        $lines = [];
        foreach ($logger->entries as $entry) {
            foreach (is_array($entry['message']) ? $entry['message'] : [$entry['message']] as $line) {
                $lines[] = is_scalar($line) ? (string) $line : '';
            }
        }

        return $lines;
    }

    /**
     * @param list<SubtitleTrack> $tracks
     * @param array<string, mixed> $options
     */
    private function runOn(string $video, array $tracks, bool $dryRun = false, array $options = []): ProcessOutcome
    {
        $path = $this->dir . '/' . $video;
        file_put_contents($path, 'video');
        $result = $this->task($tracks, $dryRun, $options)->processItem(new TaskRunFile($path));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    /**
     * @param list<SubtitleTrack> $tracks
     * @param array<string, mixed> $options
     */
    private function task(array $tracks, bool $dryRun, array $options = []): AddSrtFilesFromImageBasedSubtitles
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => $dryRun, 'finished_output' => 'install']));
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $languageUtils = new LanguageUtils();
        $provider = self::createStub(SubtitleTrackProvider::class);
        $provider->method('getTrackCollection')->willReturn(Result::successWithObject(new SubtitleTrackCollection($tracks), 'ok'));
        $mkvMerge = self::createStub(MkvMergeProvider::class);
        $mkvMerge->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));
        $extractor = self::createStub(PictureSubtitleExtractor::class);
        $extractor->method('extract')->willReturnCallback(function (): Result {
            $this->extractions++;

            return $this->extraction ?? Result::success();
        });
        $container = self::createStub(ContainerSubtitleTracks::class);
        $container->method('read')->willReturnCallback(function (TaskRunFile $file, bool $withDvb = false) use ($tracks): Result {
            $this->withDvb[] = $withDvb;

            return Result::successWithObject(new SubtitleTrackCollection($tracks), 'ok');
        });
        $catalog = new OcrModelCatalog([
            'eng' => ['English', hash('sha256', 'english'), 7, OcrModelSet::English],
            'spa' => ['Spanish', hash('sha256', 'spanish'), 7, OcrModelSet::OtherLanguages],
        ]);
        $storedTracks = self::createStub(StoredSubtitleTracks::class);
        $storedTracks->method('byPaths')->willReturnCallback(fn(array $paths): Result => Result::successWithArray(array_filter($this->stored, static fn(string $path): bool => in_array($path, $paths, true), ARRAY_FILTER_USE_KEY)));
        $ocr = self::createStub(PictureSubtitleOcr::class);
        $ocr->method('read')->willReturnCallback(function (string $path, OcrModel $model): Result {
            $this->reads[] = $model->code;

            return Result::successWithArray(['cues' => [[1000, 2500, "I'm here."], [3000, 4000, '♪ Hello ♪']], 'unread' => $this->unread]);
        });

        return new AddSrtFilesFromImageBasedSubtitles(
            $config,
            self::createStub(LoggerInterface::class),
            new ResultHandler($this->logs ?? FileTransferFactory::silentLogger()),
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
            new ImageBasedModelNeeds(new OcrModels($catalog), $catalog, $storedTracks, $languageUtils, new LanguageMatcher($languageUtils), new ResultHandler($this->logs ?? FileTransferFactory::silentLogger())),
        );
    }

    private function track(int $id, string $language, string $extension = 'sup'): SubtitleTrack
    {
        $track = new SubtitleTrack();
        $track->setId($id);
        $track->setStreamOrder($id);
        $track->setSourcePosition($id - 1, 4);
        $track->setLanguage($language);
        $track->setExtension($extension);
        $track->setTextSubtitles(!in_array($extension, ['sup', 'idx', ''], true));
        $path = $this->dir . '/track' . $id . '.' . ($extension === '' ? 'bin' : $extension);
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
}
