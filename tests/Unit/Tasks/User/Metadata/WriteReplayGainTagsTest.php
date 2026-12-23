<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Metadata;

use App\Config\Config;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\FileStop;
use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStops;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\TitleAudioFiles;
use App\MediaProcessing\Loudness\LoudnessMeter;
use App\MediaProcessing\Loudness\LoudnessReading;
use App\MediaProcessing\MusicTags\MusicTagFiles;
use App\MediaProcessing\MusicTags\MusicTagFormat;
use App\MediaProcessing\Pipeline\Models\FileReplacement;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Metadata\WriteReplayGainTags;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MusicTags\MusicFixtures;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Write ReplayGain Tags measures each file, pools an album's files for its album gain, and writes
 * the four tags, or the R128 gains in an Opus file, over real FLAC and Opus files with FFmpeg's
 * readings stood in for.
 */
#[AllowMockObjectsWithoutExpectations]
final class WriteReplayGainTagsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $album;

    /** @var array<string, LoudnessReading> Each file's reading, by its name. */
    private array $readings = [];

    /** @var list<string> The names of the files the meter was asked about. */
    private array $measured = [];

    /** @var list<string> The files installed, by name. */
    private array $installed = [];

    /** @var Result<never>|null What the meter answers for a file with no reading, or null for a file FFmpeg cannot decode. */
    private ?Result $unmeasured = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->album = $this->createTemporaryDirectory('replaygain-album');
        // Track one sits at -12 LUFS and track two at -16, so their gains are -6 and -2 dB.
        $this->readings = [
            '01.flac' => new LoudnessReading(array_fill(0, 10, -12.0), 0.9),
            '02.flac' => new LoudnessReading(array_fill(0, 30, -16.0), 1.05),
        ];
        file_put_contents($this->album . '/01.flac', MusicFixtures::flac([[0, MusicFixtures::streamInfo()], [4, MusicFixtures::vorbisComment(['TITLE=One'])]]));
        file_put_contents($this->album . '/02.flac', MusicFixtures::flac([[0, MusicFixtures::streamInfo()]]));
    }

    public function testATrackTakesItsOwnGainAndTheAlbumsPooledGain(): void
    {
        $outcome = $this->runTask('01.flac');

        self::assertTrue($outcome->changed);
        self::assertSame(['01.flac'], $this->installed);
        self::assertSame([
            'TITLE=One',
            'REPLAYGAIN_TRACK_GAIN=-6.00 dB',
            'REPLAYGAIN_TRACK_PEAK=0.900000',
            // Thirty blocks at -16 LUFS and ten at -12 average, in energy, to about -14.61 LUFS.
            'REPLAYGAIN_ALBUM_GAIN=-3.39 dB',
            'REPLAYGAIN_ALBUM_PEAK=1.050000',
        ], $this->comments('01.flac'));
        self::assertSame('Wrote a track gain of -6.00 dB and an album gain of -3.39 dB', $outcome->report?->summary);
        self::assertSame(['01.flac', '02.flac'], $this->measured, 'The whole album is measured, though the run holds one file.');
    }

    public function testEachAlbumFileIsMeasuredOnceInABatch(): void
    {
        $task = $this->task();
        $this->process($task, '01.flac');
        $this->process($task, '02.flac');

        self::assertSame(['01.flac', '02.flac'], $this->measured);
        self::assertContains('REPLAYGAIN_ALBUM_GAIN=-3.39 dB', $this->comments('02.flac'));
    }

    public function testWithoutAlbumGainOnlyTheTrackIsWrittenAndMeasured(): void
    {
        $this->runTask('01.flac', ['album_gain' => false]);

        self::assertSame(['TITLE=One', 'REPLAYGAIN_TRACK_GAIN=-6.00 dB', 'REPLAYGAIN_TRACK_PEAK=0.900000'], $this->comments('01.flac'));
        self::assertSame(['01.flac'], $this->measured);
    }

    public function testAFileThatHasTheTagsIsSkippedWithoutBeingMeasured(): void
    {
        file_put_contents($this->album . '/01.flac', MusicFixtures::flac([[0, MusicFixtures::streamInfo()], [4, MusicFixtures::vorbisComment(['replaygain_track_gain=-1 dB', 'replaygain_album_gain=-1 dB'])]]));

        $outcome = $this->runTask('01.flac');

        self::assertTrue($outcome->isSkipped() || !$outcome->changed);
        self::assertSame('The file already has ReplayGain tags', $outcome->report?->summary);
        self::assertSame([], $this->measured);
        self::assertSame([], $this->installed);
    }

    public function testReplaceMeasuresAgainAndTakesTheOldTagsOut(): void
    {
        file_put_contents($this->album . '/01.flac', MusicFixtures::flac([[0, MusicFixtures::streamInfo()], [4, MusicFixtures::vorbisComment(['replaygain_track_gain=-1 dB', 'replaygain_album_gain=-1 dB'])]]));

        $this->runTask('01.flac', ['existing_tags' => 'replace']);

        self::assertSame(['REPLAYGAIN_TRACK_GAIN=-6.00 dB', 'REPLAYGAIN_TRACK_PEAK=0.900000', 'REPLAYGAIN_ALBUM_GAIN=-3.39 dB', 'REPLAYGAIN_ALBUM_PEAK=1.050000'], $this->comments('01.flac'));
    }

    public function testATrackGainWithoutAnAlbumGainIsNotDoneWhileAlbumGainIsOn(): void
    {
        file_put_contents($this->album . '/01.flac', MusicFixtures::flac([[0, MusicFixtures::streamInfo()], [4, MusicFixtures::vorbisComment(['REPLAYGAIN_TRACK_GAIN=-1 dB'])]]));

        self::assertTrue($this->runTask('01.flac')->changed);
    }

    public function testADryRunReportsTheGainsAndWritesNothing(): void
    {
        $before = (string) file_get_contents($this->album . '/01.flac');

        $outcome = $this->runTask('01.flac', [], ['dry_run' => true]);

        self::assertTrue($outcome->wouldChange);
        self::assertSame('Would write a track gain of -6.00 dB and an album gain of -3.39 dB', $outcome->report?->summary);
        self::assertSame($before, file_get_contents($this->album . '/01.flac'));
        self::assertSame([], $this->installed);
    }

    public function testTheTargetLoudnessMovesEveryGain(): void
    {
        $this->runTask('01.flac', ['target_loudness' => -14.0, 'album_gain' => false]);

        self::assertContains('REPLAYGAIN_TRACK_GAIN=-2.00 dB', $this->comments('01.flac'));
    }

    public function testAnOpusFileTakesR128GainsAndLosesItsReplayGainTags(): void
    {
        $this->opus('03.opus', ['REPLAYGAIN_TRACK_GAIN=-1 dB', 'TITLE=Three']);
        $this->readings['03.opus'] = new LoudnessReading(array_fill(0, 10, -9.0), 1.2);

        $this->runTask('03.opus', ['album_gain' => false]);

        self::assertSame(['TITLE=Three', 'R128_TRACK_GAIN=-3584'], $this->opusComments('03.opus'));
    }

    public function testOpusCanTakeReplayGainTagsInstead(): void
    {
        $this->opus('03.opus', ['R128_TRACK_GAIN=12']);
        $this->readings['03.opus'] = new LoudnessReading(array_fill(0, 10, -9.0), 1.2);

        $this->runTask('03.opus', ['album_gain' => false, 'opus_tags' => 'replaygain']);

        self::assertSame(['REPLAYGAIN_TRACK_GAIN=-9.00 dB', 'REPLAYGAIN_TRACK_PEAK=1.200000'], $this->opusComments('03.opus'));
    }

    public function testDecodingErrorsHoldTheFileUnderWaitWhenUnsure(): void
    {
        $this->readings['01.flac'] = new LoudnessReading(array_fill(0, 10, -12.0), 0.9, 3);

        $outcome = $this->runTask('01.flac', ['album_gain' => false], ['finished_output' => 'wait-when-unsure']);

        self::assertSame(NameMark::fromStars('*Finished Output* is *Wait When Unsure*, and FFmpeg reported 3 errors while it decoded the file, so its measured loudness may be off, so the tagged file waits in *Staged Files*.'), $outcome->reviewReason);
    }

    public function testAnAlbumFileThatCannotBeMeasuredIsLeftOutAndHoldsTheOthers(): void
    {
        unset($this->readings['02.flac']);

        $outcome = $this->runTask('01.flac', [], ['finished_output' => 'wait-when-unsure']);

        self::assertContains('REPLAYGAIN_ALBUM_GAIN=-6.00 dB', $this->comments('01.flac'));
        self::assertSame(NameMark::fromStars('*Finished Output* is *Wait When Unsure*, and the album gain leaves out 02.flac, which could not be measured, so the tagged file waits in *Staged Files*.'), $outcome->reviewReason);
    }

    /** An album gain without that file would be wrong, though the file is sound. */
    public function testAnAlbumFileTheTimeLimitStoppedWritesNoAlbumGain(): void
    {
        unset($this->readings['02.flac']);
        $this->unmeasured = Result::commandFailure('Not started')->withFailureReason(RunStop::TimeLimit);
        $before = file_get_contents($this->album . '/01.flac');

        $result = $this->process($this->task(), '01.flac', true);

        self::assertInstanceOf(Result::class, $result);

        self::assertSame([RunStop::TimeLimit, []], [WorkStops::in($result), $this->installed]);
        self::assertSame($before, file_get_contents($this->album . '/01.flac'));
    }

    /**
     * The time limit per file ends the read of one file for the file in work, whose album holds it, so
     * the next file of the batch, which has its own time, measures it again rather than read as stopped too.
     */
    public function testAReadTheTimeLimitPerFileStoppedIsMeasuredAgainForTheNextFile(): void
    {
        $second = $this->readings['02.flac'];
        unset($this->readings['02.flac']);
        $this->unmeasured = Result::commandFailure('Not started')->withFailureReason(FileStop::TimeLimit);
        $task = $this->task();

        $first = $this->process($task, '01.flac', true);
        self::assertInstanceOf(Result::class, $first);
        self::assertSame(FileStop::TimeLimit, WorkStops::in($first));
        $this->readings['02.flac'] = $second;
        $next = $this->process($task, '02.flac', true);

        self::assertInstanceOf(Result::class, $next);
        self::assertTrue($next->isSuccess(), $next->getMessage());
        self::assertSame(['01.flac', '02.flac', '02.flac'], $this->measured, 'only the read that was stopped is measured again');
        self::assertSame(['02.flac'], $this->installed);
    }

    public function testUnderInstallNothingIsHeld(): void
    {
        $this->readings['01.flac'] = new LoudnessReading(array_fill(0, 10, -12.0), 0.9, 3);

        self::assertNull($this->runTask('01.flac', ['album_gain' => false])->reviewReason);
    }

    public function testASilentFileIsSkipped(): void
    {
        $this->readings['01.flac'] = new LoudnessReading([-90.0, -INF], 0.0);

        $outcome = $this->runTask('01.flac', ['album_gain' => false]);

        self::assertSame('The file has no loudness to measure, because it is silent or shorter than 0.4 seconds', $outcome->report?->summary);
        self::assertSame([], $this->installed);
    }

    public function testAFileThatIsNoMusicIsSkipped(): void
    {
        file_put_contents($this->album . '/clip.mkv', "\x1A\x45\xDF\xA3video");

        $outcome = $this->runTask('clip.mkv');

        self::assertSame('The file is not in a music format Tabularr can write tags in', $outcome->report?->summary);
        self::assertSame([], $this->measured);
    }

    public function testAFileFfmpegCannotDecodeFails(): void
    {
        unset($this->readings['01.flac']);

        $result = $this->process($this->task(), '01.flac', returnResult: true);

        self::assertInstanceOf(Result::class, $result);
        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('Could not measure the loudness', $result->getMessage());
    }

    /**
     * FFmpeg has no OptimFROG decoder, so an OptimFROG file is skipped with that reason before the
     * meter is asked.
     */
    public function testAnOptimFrogFileIsSkippedBecauseFfmpegCannotDecodeIt(): void
    {
        file_put_contents($this->album . '/03.ofr', 'OFR ' . str_repeat("\0", 60));

        $outcome = $this->runTask('03.ofr');

        self::assertTrue($outcome->isSkipped());
        self::assertSame('FFmpeg cannot decode OptimFROG audio', $outcome->report?->summary);
        self::assertSame([], $this->measured);
    }

    /**
     * TAK 1.0 writes codec type 0, which FFmpeg refuses as not yet implemented, so such a TAK file is
     * skipped with that reason before the meter is asked, while a file TAK 2 wrote, codec type 2, is
     * measured. The headers are those of the TAK 1.0 and 2.2 samples of samples.ffmpeg.org.
     */
    public function testATakFileOfTheFirstTakIsSkippedAndOneOfTakTwoIsMeasured(): void
    {
        $streamInfo = static fn(string $firstByte): string => 'tBaK' . "\x01\x0D\x00\x00" . $firstByte . "\x14\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00";
        file_put_contents($this->album . '/04.tak', $streamInfo("\x80") . "\x02\x7D\x02\x00" . str_repeat("\0", 700));
        file_put_contents($this->album . '/05.tak', $streamInfo("\x82") . "\x07\x0B\x00\x00" . str_repeat("\0", 700));

        $old = $this->runTask('04.tak');

        self::assertTrue($old->isSkipped());
        self::assertSame('FFmpeg cannot decode TAK audio that TAK 1 wrote', $old->report?->summary);
        self::assertSame([], $this->measured);
        self::assertFalse(\App\MediaProcessing\Audio\TakStreamInfo::ffmpegCannotDecode($this->album . '/05.tak'));
        self::assertSame(2, \App\MediaProcessing\Audio\TakStreamInfo::codecType($this->album . '/05.tak'));
        self::assertNull(\App\MediaProcessing\Audio\TakStreamInfo::codecType($this->album . '/03.missing.tak'));
    }

    /** Every task that decodes a file's audio with FFmpeg skips an OptimFROG file for the same reason. */
    public function testEveryTaskThatDecodesAudioSkipsAnOptimFrogFile(): void
    {
        foreach ([
            \App\Tasks\AudioTracks\AbstractAddAudioTrackTask::class,
            \App\Tasks\User\Audio\FixAudioDelay::class,
            \App\Tasks\User\Audio\FixIncompatibleAac::class,
            \App\Tasks\User\Audio\SetUndeterminedAudioLanguages::class,
            \App\Tasks\User\Check\CheckVideoIntegrity::class,
            WriteReplayGainTags::class,
        ] as $task) {
            self::assertContains(\App\Tasks\Batch\Results\SkipsAudioFfmpegCannotDecode::class, class_uses($task), $task);
            $source = (string) file_get_contents((string) (new \ReflectionMethod($task, 'processItem'))->getFileName());
            self::assertMatchesRegularExpression('/function processItem\(TaskRunFile \$taskRunFile\): Result\s*\{\s*\$undecodable = self::undecodableAudioSkip\(\$taskRunFile\);/', $source, $task);
        }
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $runOptions
     */
    private function runTask(string $name, array $options = [], array $runOptions = []): ProcessOutcome
    {
        $outcome = $this->process($this->task($options, $runOptions), $name);
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    /** @return ProcessOutcome|Result<ProcessOutcome> */
    private function process(WriteReplayGainTags $task, string $name, bool $returnResult = false): ProcessOutcome|Result
    {
        $file = new TaskRunFile($this->album . '/' . $name);
        $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => 1, 'media_entry_ids' => [], 'title_path' => '']);
        $result = $task->processItem($file);
        if ($returnResult) {
            return $result;
        }
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $runOptions
     */
    private function task(array $options = [], array $runOptions = []): WriteReplayGainTags
    {
        $this->measured = [];
        $this->installed = [];
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with($runOptions));
        $meter = self::createStub(LoudnessMeter::class);
        $meter->method('measure')->willReturnCallback(function (string $path): Result {
            $this->measured[] = basename($path);

            return isset($this->readings[basename($path)]) ? Result::successWithObject($this->readings[basename($path)]) : $this->unmeasured ?? Result::commandFailure('FFmpeg could not decode ' . basename($path));
        });
        $titleFiles = self::createStub(TitleAudioFiles::class);
        $titleFiles->method('ofFile')->willReturnCallback(fn(): Result => Result::successWithArray(['titleId' => 7, 'kind' => null, 'titlePath' => $this->album, 'files' => [$this->album . '/01.flac', $this->album . '/02.flac']]));
        $temps = self::createStub(OutputTempPathProvider::class);
        $temps->method('forSource')->willReturnCallback(static fn(string $source): Result => Result::successWithString($source . '.tmp-out'));
        $installer = self::createStub(FileInstaller::class);
        $installer->method('installNewVersion')->willReturnCallback(function (TaskRunFile $file, string $temp): Result {
            $this->installed[] = basename($file->getEffectivePath());
            rename($temp, $file->getEffectivePath());

            return Result::successWithObject(FileReplacement::make($file->getEffectivePath(), $file->getEffectivePath(), null));
        });
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize([...WriteReplayGainTags::DEFAULTS, ...$options]);
        $logger = new SpyLogger();

        return new WriteReplayGainTags($config, $logger, new ResultHandler($logger), new MusicTagFiles(), $temps, $installer, $meter, $titleFiles, $taskOptions);
    }

    /** @return list<string> */
    private function comments(string $name): array
    {
        $file = MusicFixtures::readFlac((string) file_get_contents($this->album . '/' . $name));
        foreach ($file['blocks'] as $block) {
            if ($block['type'] === 4) {
                return MusicFixtures::readComments($block['body']);
            }
        }

        return [];
    }

    /** @param list<string> $comments */
    private function opus(string $name, array $comments): void
    {
        file_put_contents(
            $this->album . '/' . $name,
            MusicFixtures::oggPacketsPage(2, 0, 5, 0, 'OpusHead' . str_repeat("\x00", 11))
            . MusicFixtures::oggPacketsPage(0, 0, 5, 1, 'OpusTags' . MusicFixtures::vorbisComment($comments))
            . MusicFixtures::oggPacketsPage(4, 960, 5, 2, 'AUDIO'),
        );
        self::assertSame(MusicTagFormat::OggOpus, (new MusicTagFiles())->formatOf($this->album . '/' . $name)->getValue());
    }

    /** @return list<string> */
    private function opusComments(string $name): array
    {
        $packets = MusicFixtures::oggPackets(MusicFixtures::readOgg((string) file_get_contents($this->album . '/' . $name)));

        return MusicFixtures::readComments(substr($packets[1], 8));
    }
}
