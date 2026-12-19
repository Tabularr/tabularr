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
use App\Core\Utils\SettingsPath;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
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
use App\Tasks\User\Subtitles\ConvertEmbeddedPictureSubtitlesToSrtFiles;
use App\Tasks\User\Subtitles\ImageBasedTrackReader;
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
 * Convert Embedded Image-Based Subtitles to SRT Files reads each PGS track with the model of its
 * language and holds the SRT file beside the video in Staged Files for a person to check, whatever
 * Finished Output says. A track it cannot read is named with the reason. The reading is a double
 * that answers the cues a track would give, and the extraction writes nothing.
 */
#[AllowMockObjectsWithoutExpectations]
final class ConvertEmbeddedPictureSubtitlesToSrtFilesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    private string|false $previousDataDir = false;

    /** @var list<string> The model each reading used. */
    private array $reads = [];

    /** How many times the run extracted tracks. */
    private int $extractions = 0;

    /** @var Result<null>|null What the extraction answers, a success when null. */
    private ?Result $extraction = null;

    /** The logger of the task's result handler, which a test reads. */
    private ?SpyLogger $logs = null;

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
        self::assertSame(ConvertEmbeddedPictureSubtitlesToSrtFiles::WAITS, $outcome->reviewReason);
        self::assertCount(1, $outcome->stagedFiles);
        $file = $outcome->stagedFiles[0];
        self::assertSame(StagedFileRole::Beside, $file->role);
        self::assertSame($this->dir . DIRECTORY_SEPARATOR . 'Movie.en.srt', $file->finalPath);
        self::assertSame("1\n00:00:01,000 --> 00:00:02,500\nI'm here.\n\n2\n00:00:03,000 --> 00:00:04,000\n♪ Hello ♪\n", file_get_contents($file->tempPath));
        self::assertSame(['eng'], $this->reads);
        self::assertSame('Read 1 image-based subtitle track as text', $outcome->report?->summary);
        self::assertSame(['Movie.en.srt holds 2 cues.'], self::lines($outcome));
    }

    /**
     * The reason on the Staged Files row stands for a file of every language the task reads, and
     * a share of cues that still need a correction was measured on real subtitles of English alone,
     * while drawn subtitles of the other languages needed more, up to 29 cues in a hundred in Greek.
     */
    public function testTheStagedReasonNamesNoShareMeasuredOnEnglishAlone(): void
    {
        self::assertDoesNotMatchRegularExpression('/\bin a hundred\b|\bpercent\b|%|\b(one|two|three|\d+) (to|or) (one|two|three|\d+)\b/i', ConvertEmbeddedPictureSubtitlesToSrtFiles::WAITS);
    }

    /** The reason stands on the Staged Files row as a sentence of its own, as every other task's reason does. */
    public function testTheStagedReasonEndsAsASentence(): void
    {
        self::assertStringEndsWith('.', ConvertEmbeddedPictureSubtitlesToSrtFiles::WAITS);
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

        $outcome = $this->runOn('Movie.mp4', [$vobSub, $dvb]);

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

    public function testATrackWhoseModelIsNotInstalledNamesTheButtonThatInstallsIt(): void
    {
        $outcome = $this->runOn('Movie.mkv', [$this->track(3, 'spa')]);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('No image-based subtitle track of the video can be converted', $outcome->report?->summary);
        self::assertSame(['Subtitle 3 is in Spanish, whose model is not installed. Press Install beside Other Subtitle Languages on ' . SettingsPath::Tools->value . '.'], self::lines($outcome));
        self::assertSame([], $this->reads);
    }

    public function testAnUndeterminedTrackAndALanguageWithNoModelAreNamed(): void
    {
        $outcome = $this->runOn('Movie.mkv', [$this->track(3, 'und'), $this->track(4, 'jpn')]);

        self::assertTrue($outcome->isSkipped());
        self::assertSame([
            'Subtitle 3 is tagged undetermined, so Tabularr does not know which language to read it in. Set Languages of Undetermined Subtitle Tracks reads its language.',
            'Subtitle 4 is in Japanese, which Tabularr has no model to read.',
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
        self::assertSame([
            'Subtitle 1 is tagged undetermined, so Tabularr does not know which language to read it in. Set Languages of Undetermined Subtitle Tracks reads its language once Convert to MKV has made the video an MKV file.',
        ], self::lines($outcome));
    }

    /** A VobSub track of a VOB or an MPG file holds no language and no colors, so its line says it cannot be read. */
    public function testAVobSubTrackOfAVobOrAnMpgFileIsNamedAsUnreadable(): void
    {
        foreach (['vob' => 'a VOB', 'mpg' => 'an MPG'] as $extension => $words) {
            $outcome = $this->runOn('Movie.' . $extension, [$this->track(1, 'eng', 'idx')]);

            self::assertTrue($outcome->isSkipped());
            self::assertSame(['Subtitle 1 is a VobSub track of ' . $words . ' file, which holds neither the language of the track nor its colors, so Tabularr cannot read it.'], self::lines($outcome));
        }
        self::assertSame([], $this->reads);
    }

    public function testAnSrtFileOfTheSameNameIsLeftAndTheTrackIsNamed(): void
    {
        file_put_contents($this->dir . '/Movie.en.srt', "1\n00:00:01,000 --> 00:00:02,000\nMine.\n");

        $outcome = $this->runOn('Movie.mkv', [$this->track(3, 'eng')]);

        self::assertTrue($outcome->isSkipped());
        self::assertSame(['A subtitle file named Movie.en.srt is already beside the video, so Subtitle 3 was not converted.'], self::lines($outcome));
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
        self::assertSame(['Subtitle 3 would become Movie.en.srt, read with the English model.'], self::lines($outcome));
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

    /** @param list<SubtitleTrack> $tracks */
    private function runOn(string $video, array $tracks, bool $dryRun = false): ProcessOutcome
    {
        $path = $this->dir . '/' . $video;
        file_put_contents($path, 'video');
        $result = $this->task($tracks, $dryRun)->processItem(new TaskRunFile($path));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    /** @param list<SubtitleTrack> $tracks */
    private function task(array $tracks, bool $dryRun): ConvertEmbeddedPictureSubtitlesToSrtFiles
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => $dryRun, 'finished_output' => 'install']));
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize([]);
        $languageUtils = new LanguageUtils();
        $provider = self::createStub(SubtitleTrackProvider::class);
        $provider->method('getTrackCollection')->willReturn(Result::successWithObject(new SubtitleTrackCollection($tracks), 'ok'));
        $mkvMerge = self::createStub(MkvMergeProvider::class);
        $mkvMerge->method('getMetadata')->willReturn(['tracks' => []]);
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
        $ocr = self::createStub(PictureSubtitleOcr::class);
        $ocr->method('read')->willReturnCallback(function (string $path, OcrModel $model): Result {
            $this->reads[] = $model->code;

            return Result::successWithArray(['cues' => [[1000, 2500, "I'm here."], [3000, 4000, '♪ Hello ♪']], 'unread' => 0]);
        });

        return new ConvertEmbeddedPictureSubtitlesToSrtFiles(
            $config,
            self::createStub(LoggerInterface::class),
            new ResultHandler($this->logs ?? FileTransferFactory::silentLogger()),
            new ImageBasedTrackReader($mkvMerge, $provider, $container, $catalog, new OcrModels($catalog), $languageUtils, new LanguageMatcher($languageUtils), new ResultHandler($this->logs ?? FileTransferFactory::silentLogger())),
            self::createStub(SubtitleHelper::class),
            $extractor,
            $ocr,
            OutputTempPaths::under($this->dir . '/tmp'),
            FileTransferFactory::sameDevice(),
            LiveFileQueryFactory::create(),
            $taskOptions,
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
