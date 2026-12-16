<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Audio\Processors;

use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Audio\Models\AudioFile;
use App\MediaProcessing\Audio\Models\AudioTrack;
use App\MediaProcessing\Audio\Processors\AudioEmbedderProcessor;
use App\MediaProcessing\Audio\Processors\AudioExtractorProcessor;
use App\MediaProcessing\Audio\Processors\AudioProcessor;
use App\MediaProcessing\Audio\Processors\AudioTempFileRegistry;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\FlatTrashPathProvider;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * `AudioProcessor::fixAudioDelay()`, the pad-with-silence pass, and the loop in
 * `extractFixDelayEmbed()` that decides which tracks reach it.
 *
 * {@see AudioProcessorTest} covers the two early refusals and the trash-ledger entry.
 * Everything between them was ungraded at the Infection baseline: the ffprobe-derived sample
 * rate and channel count, the bitrate fallback, the DTS `-strict -2` special case, and
 * the two guards that decide whether ffmpeg's output is usable. All of those end up in
 * one ffmpeg argument vector, so that is what is asserted, as a list, not a string.
 */
#[AllowMockObjectsWithoutExpectations]
final class AudioProcessorDelayFixTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var list<list<string>> */
    private array $argvs = [];

    /** @var FfprobeClient&MockObject */ private FfprobeClient $ffprobe;
    /** @var AudioTempFileRegistry&MockObject */ private AudioTempFileRegistry $registry;
    /** @var AudioExtractorProcessor&Stub */ private AudioExtractorProcessor $extractor;
    /** @var AudioEmbedderProcessor&MockObject */ private AudioEmbedderProcessor $embedder;
    /** @var Config&Stub */ private Config $config;

    private AudioProcessor $processor;
    private SpyLogger $logger;

    private string $workDir;
    private string $sourcePath;
    private string $paddedPath;
    private string $probeOutput = "codec_type=audio\nsample_rate=48000\nchannels=6\n";

    /** Whether the fake ffmpeg writes its output file, and whether it reports success. */
    private bool $ffmpegWritesOutput = true;
    private bool $ffmpegSucceeds = true;
    private string $ffmpegOutput = 'yyyyyyyyyyyy';

    protected function setUp(): void
    {
        $this->argvs = [];
        $this->workDir = $this->createTemporaryDirectory('audiodelay') . '/audiodelay';
        mkdir($this->workDir . '/trash', 0777, true);
        $this->sourcePath = $this->workDir . '/track.aac';
        $this->paddedPath = $this->workDir . '/track_padded.aac';
        file_put_contents($this->sourcePath, str_repeat('x', 100));

        $this->logger = new SpyLogger();
        $this->config = self::createStub(Config::class);
        $this->config->method('getTrashDir')->willReturn($this->workDir . '/trash');

        $this->ffprobe = $this->createMock(FfprobeClient::class);
        $this->ffprobe->method('showStreams')
            ->willReturnCallback(fn(): Result => Result::successWithString($this->probeOutput));

        $this->registry = $this->createMock(AudioTempFileRegistry::class);
        $this->registry->method('getTempFile')->willReturn($this->paddedPath);

        $this->extractor = self::createStub(AudioExtractorProcessor::class);
        $this->extractor->method('extractAudio')->willReturn(Result::success());
        $this->embedder = $this->createMock(AudioEmbedderProcessor::class);

        $exec = self::createStub(CommandRunner::class);
        $exec->method('run')->willReturnCallback(function (CommandLine $command): Result {
            $this->argvs[] = $command->argv();
            if ($this->ffmpegWritesOutput) {
                file_put_contents($this->paddedPath, $this->ffmpegOutput);
            }
            return $this->ffmpegSucceeds ? Result::success() : Result::commandFailure('rc=1');
        });
        $exec->method('output')->willReturn('');

        $installer = self::createStub(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());

        $this->processor = new AudioProcessor(
            $this->logger,
            new ResultHandler($this->logger),
            $this->extractor,
            $this->embedder,
            $this->registry,
            $installer,
            $exec,
            $this->ffprobe,
            ToolPaths::offPath(),
            new FlatTrashPathProvider(fn(): string => $this->config->getTrashDir()),
            FileTransferFactory::sameDevice(),
        );
    }

    protected function tearDown(): void
    {
        @rmdir($this->workDir . '/trash');
    }

    private function track(float $delay, ?string $path = null): AudioTrack
    {
        $file = new AudioFile($path ?? $this->sourcePath);
        $track = new AudioTrack();
        $track->setId(1);
        $track->setAudioFile($file);
        $track->setDelay($delay);
        $track->setChannels('6');
        $track->setBitrate('128k');
        $track->setEncoder('aac');
        $track->setCodec('AAC');
        return $track;
    }

    /** @return list<string> */
    private function lastArgv(): array
    {
        self::assertNotSame([], $this->argvs, 'ffmpeg was never run');
        return $this->argvs[count($this->argvs) - 1];
    }

    /** The value that follows $flag in the last argv. */
    private function argAfter(string $flag): string
    {
        $argv = $this->lastArgv();
        $at = array_search($flag, $argv, true);
        self::assertIsInt($at, $flag . ' is not in the command');
        return $argv[$at + 1];
    }

    // the vector, whole

    public function testThePadCommandConcatenatesGeneratedNoiseAheadOfTheTrack(): void
    {
        self::assertTrue($this->processor->fixAudioDelay($this->track(0.5))->isSuccess());

        self::assertSame([
            'ffmpeg',
            '-y', '-f', 'lavfi',
            // The lavfi source is ONE argv element: the delay and the sample rate are
            // inside a filter description, not separate arguments.
            '-i', 'anoisesrc=a=0.0001:d=0.5:c=pink:r=48000',
            '-ac', '6',
            '-i', $this->sourcePath,
            // The filtergraph likewise. The brackets are the graph's syntax, and the
            // quotes this used to carry were the shell's, which is out of the picture.
            '-filter_complex', '[0:a][1:a]concat=n=2:v=0:a=1[aout]',
            '-map', '[aout]',
            '-c:a', 'aac',
            '-ac', '6',
            '-b:a', '128k',
            $this->paddedPath,
        ], $this->lastArgv());
    }

    // what the probe decides

    public function testTheSampleRateAndChannelCountComeFromTheProbeNotTheDefaults(): void
    {
        $this->probeOutput = "codec_type=audio\nsample_rate=96000\nchannels=8\n";

        self::assertTrue($this->processor->fixAudioDelay($this->track(1.0))->isSuccess());

        // The generated silence has to match the track it is prepended to; a mismatch
        // makes ffmpeg resample or refuse the concat.
        self::assertSame('anoisesrc=a=0.0001:d=1:c=pink:r=96000', $this->argAfter('-i'));
        self::assertSame('8', $this->argAfter('-ac'));
    }

    public function testASilentProbeFallsBackToTheDefaultRateAndTheTracksOwnChannelCount(): void
    {
        // The stream is audio (so the guard passes) but reports neither field.
        $this->probeOutput = "codec_type=audio\n";
        $track = $this->track(2.0);
        $track->setChannels('2');

        self::assertTrue($this->processor->fixAudioDelay($track)->isSuccess());

        self::assertSame('anoisesrc=a=0.0001:d=2:c=pink:r=44100', $this->argAfter('-i'));
        self::assertSame('2', $this->argAfter('-ac'));
    }

    public function testATrackReportingNoChannelCountFallsBackToSixNotZero(): void
    {
        $this->probeOutput = "codec_type=audio\n";
        $track = $this->track(2.0);
        $track->setChannels('');

        self::assertTrue($this->processor->fixAudioDelay($track)->isSuccess());

        // `-ac 0` is not a channel layout; 5.1 is the shape these tracks actually are.
        self::assertSame('6', $this->argAfter('-ac'));
    }

    public function testAProbeThatDoesNotSayAudioStopsBeforeFfmpegRuns(): void
    {
        // A track-ID mismatch extracts a video or subtitle stream, and padding it with
        // audio noise would produce a file the embed step then puts back.
        $this->probeOutput = "codec_type=video\nsample_rate=48000\n";

        $result = $this->processor->fixAudioDelay($this->track(0.5));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('not an audio stream', $result->getMessage());
        self::assertSame([], $this->argvs);
    }

    public function testAFailedProbeAlsoStopsBeforeFfmpegRuns(): void
    {
        $this->ffprobe = $this->createMock(FfprobeClient::class);
        $this->probeOutput = '';

        self::assertTrue($this->processor->fixAudioDelay($this->track(0.5))->isFailure());
        self::assertSame([], $this->argvs);
    }

    public function testTheProbeAsksForTheFormatSectionToo(): void
    {
        $ffprobe = $this->createMock(FfprobeClient::class);
        $ffprobe->expects($this->once())
            ->method('showStreams')->with($this->sourcePath, true)
            ->willReturn(Result::successWithString($this->probeOutput));
        $this->rebuildWith($ffprobe);

        self::assertTrue($this->processor->fixAudioDelay($this->track(0.5))->isSuccess());
    }

    // the bitrate and codec decisions

    public function testATrackWithNoBitrateGetsTheDefaultRatherThanAnEmptyArgument(): void
    {
        $track = $this->track(0.5);
        $track->setBitrate('');

        self::assertTrue($this->processor->fixAudioDelay($track)->isSuccess());

        self::assertSame('128k', $this->argAfter('-b:a'));
    }

    public function testATrackWithItsOwnBitrateKeepsIt(): void
    {
        $track = $this->track(0.5);
        $track->setBitrate('640k');

        self::assertTrue($this->processor->fixAudioDelay($track)->isSuccess());

        self::assertSame('640k', $this->argAfter('-b:a'));
    }

    /** FFmpeg's MP2 encoder takes the rates of the format alone, and mkvmerge measures one a little off. */
    public function testAnMp2TrackGetsTheRateItsMeasuredRateIsNearest(): void
    {
        $track = $this->track(0.5);
        $track->setEncoder('mp2');
        $track->setBitrate('383986');

        self::assertTrue($this->processor->fixAudioDelay($track)->isSuccess());

        self::assertSame('384000', $this->argAfter('-b:a'));
    }

    public function testADtsEncodeIsMarkedExperimentalAndNothingElseIs(): void
    {
        $track = $this->track(0.5);
        $track->setEncoder('dca');

        self::assertTrue($this->processor->fixAudioDelay($track)->isSuccess());

        // ffmpeg's DTS encoder is experimental and refuses to run without this.
        $argv = $this->lastArgv();
        self::assertContains('-strict', $argv);
        self::assertSame('-2', $this->argAfter('-strict'));

        $this->argvs = [];
        self::assertTrue($this->processor->fixAudioDelay($this->track(0.5))->isSuccess());
        self::assertNotContains('-strict', $this->lastArgv());
    }

    public function testATrackWithNoEncoderIsRefusedBeforeFfmpegRuns(): void
    {
        $track = $this->track(0.5);
        $track->setEncoder('');

        $result = $this->processor->fixAudioDelay($track);

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isInvalidArgumentFailure());
        // Both the track and its codec: the fix is to add that codec to the encoder
        // map, and the track number is how the operator finds it in the file.
        self::assertSame(
            'FFmpeg encoder not found for Track ID #1. Codec: AAC',
            $result->getMessage(),
        );
        self::assertSame([], $this->argvs);
    }

    // the guards around ffmpeg

    public function testAnEmptyExtractedFileIsRefusedRatherThanPadded(): void
    {
        // 0 bytes, not missing: the extract step creates the file before it writes, so
        // a failed extraction leaves an empty one behind.
        $empty = $this->workDir . '/empty.aac';
        file_put_contents($empty, '');

        $result = $this->processor->fixAudioDelay($this->track(0.5, $empty));

        self::assertTrue($result->isFailure());
        self::assertSame('Audio file not found or empty: ' . $empty, $result->getMessage());
        self::assertSame([], $this->argvs);
    }

    public function testAFailedFfmpegRunLeavesTheTrackPointingAtTheOriginalFile(): void
    {
        $this->ffmpegSucceeds = false;
        $track = $this->track(0.5);

        $result = $this->processor->fixAudioDelay($track);
        self::assertTrue($result->isFailure());
        // Which track failed, by path. One message covers every track in the file.
        self::assertSame(
            'FFmpeg failed to process the audio track ' . PathNormalizer::forDisplay($this->sourcePath) . ': rc=1',
            $result->getMessage(),
        );

        // The padded file is what the embed step would put back; on a failure the
        // track must not be redirected to it.
        self::assertSame($this->sourcePath, $track->getAudioFile()->getRealPath());
    }

    public function testASuccessfulRunThatProducedNoFileIsStillAFailure(): void
    {
        // ffmpeg exiting 0 without writing anything is the shape a bad filtergraph
        // takes; without the file check the track would point at a path that is not
        // there and the embed would fail far from the cause.
        $this->ffmpegWritesOutput = false;

        $track = $this->track(0.5);
        self::assertTrue($this->processor->fixAudioDelay($track)->isFailure());
        self::assertSame($this->sourcePath, $track->getAudioFile()->getRealPath());
    }

    public function testASuccessfulRunRepointsTheTrackAtThePaddedFile(): void
    {
        $track = $this->track(0.5);

        self::assertTrue($this->processor->fixAudioDelay($track)->isSuccess());

        // Without this the embed step puts the ORIGINAL, still-misaligned track back.
        self::assertSame($this->paddedPath, $track->getAudioFile()->getRealPath());
    }

    public function testThePaddedTempFileIsRegisteredForCleanup(): void
    {
        $registry = $this->createMock(AudioTempFileRegistry::class);
        $registry->method('getTempFile')->willReturn($this->paddedPath);
        // A temp file nothing registered is a temp file nothing deletes.
        $registry->expects($this->once())->method('addTempFile')->with($this->paddedPath);
        $this->rebuildWith(null, $registry);

        self::assertTrue($this->processor->fixAudioDelay($this->track(0.5))->isSuccess());
    }

    // extractFixDelayEmbed: which tracks reach the fix

    public function testATrackWithNoDelayIsSkippedRatherThanPadded(): void
    {
        // Exactly zero, which is what an aligned track reports.
        $taskRunFile = new TaskRunFile($this->workDir . '/Show - S01E01.mkv');
        $this->embedder->expects($this->never())->method('embed');

        $result = $this->processor->extractFixDelayEmbed($taskRunFile, [$this->track(0.0)], [0, 1]);

        self::assertTrue($result->isNoOp());
        self::assertSame([], $this->argvs);
    }

    public function testANegativeDelayIsSkippedToo(): void
    {
        $taskRunFile = new TaskRunFile($this->workDir . '/Show - S01E01.mkv');

        self::assertTrue($this->processor->extractFixDelayEmbed($taskRunFile, [$this->track(-1.5)], [0, 1])->isNoOp());
        self::assertSame([], $this->argvs);
    }

    public function testASkippedTrackDoesNotStopTheLoopBeforeTheDelayedOneBehindIt(): void
    {
        // The aligned track is `continue`d past, not `break`ed on: a file whose first
        // audio track happens to be aligned would otherwise leave every later track
        // unpadded, and report success.
        $secondPath = $this->workDir . '/track2.aac';
        file_put_contents($secondPath, str_repeat('x', 100));
        $delayed = $this->track(0.75, $secondPath);
        $taskRunFile = new TaskRunFile($this->workDir . '/Show - S01E01.mkv');
        $this->embedder->expects($this->once())->method('embed')->willReturn(Result::success());

        $result = $this->processor->extractFixDelayEmbed($taskRunFile, [$this->track(0.0), $delayed], [0, 1]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(1, $this->argvs);
        self::assertSame('anoisesrc=a=0.0001:d=0.75:c=pink:r=48000', $this->argAfter('-i'));
    }

    public function testADelayedTrackThatCannotBePaddedFailsTheFile(): void
    {
        // Embedding the track as extracted would drop its delay and leave it playing
        // early, while the check after reads no delay and passes.
        $badPath = $this->workDir . '/missing.aac';
        $goodPath = $this->workDir . '/track2.aac';
        file_put_contents($goodPath, str_repeat('x', 100));
        $taskRunFile = new TaskRunFile($this->workDir . '/Show - S01E01.mkv');
        $this->embedder->expects($this->never())->method('embed');

        $result = $this->processor->extractFixDelayEmbed($taskRunFile, [
            $this->track(0.5, $badPath),
            $this->track(0.9, $goodPath),
        ], [0, 1, 2]);

        self::assertTrue($result->isCommandFailure());
        self::assertStringStartsWith('Could not pad audio track', $result->getMessage());
    }

    public function testATrackFfmpegWroteNothingForFailsTheFile(): void
    {
        $this->ffmpegWritesOutput = false;
        $taskRunFile = new TaskRunFile($this->workDir . '/Show - S01E01.mkv');
        $this->embedder->expects($this->never())->method('embed');

        $result = $this->processor->extractFixDelayEmbed($taskRunFile, [$this->track(0.5)], [0, 1]);

        self::assertTrue($result->isFailure());
    }

    public function testAModifiedTrackIsEmbeddedAndTheBackupCopyIsOnDisk(): void
    {
        $taskRunFile = new TaskRunFile($this->workDir . '/Show - S01E01.mkv');
        $this->embedder->expects($this->once())->method('embed')->willReturn(Result::success());

        self::assertTrue($this->processor->extractFixDelayEmbed($taskRunFile, [$this->track(0.5)], [0, 1])->isSuccess());

        // The FIXED copy is a real file, not only a ledger row: the ledger is what
        // retention reads, the file is what a restore needs.
        $copies = glob($this->workDir . '/trash/*') ?: [];
        self::assertNotSame([], $copies);
    }

    /** A copy that was not made is not recorded, and the fix itself still counts. */
    public function testABackupCopyThatCouldNotBeMadeIsNotRecorded(): void
    {
        $taskRunFile = new TaskRunFile($this->workDir . '/Show - S01E01.mkv');
        $this->embedder->expects($this->once())->method('embed')->willReturn(Result::success());
        $blocked = $this->workDir . '/blocked';
        file_put_contents($blocked, 'a file where the trash folder should be');
        $this->config = self::createStub(Config::class);
        $this->config->method('getTrashDir')->willReturn($blocked . '/trash');

        self::assertTrue($this->processor->extractFixDelayEmbed($taskRunFile, [$this->track(0.5)], [0, 1])->isSuccess());

        self::assertNull($taskRunFile->getItemDataValue('__trash_files'));
    }

    public function testATrackFfmpegWroteNoBytesForFailsTheFileWithAReason(): void
    {
        $this->ffmpegOutput = '';
        $this->embedder->expects($this->never())->method('embed');

        $result = $this->processor->extractFixDelayEmbed(new TaskRunFile($this->workDir . '/Show - S01E01.mkv'), [$this->track(0.5)], [0, 1]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('FFmpeg wrote no output', (string) $result->getCause()?->getMessage());
    }

    public function testAFailedEmbedFailsTheWholeOperation(): void
    {
        $taskRunFile = new TaskRunFile($this->workDir . '/Show - S01E01.mkv');
        $this->embedder->method('embed')->willReturn(Result::commandFailure('mkvmerge refused'));

        $result = $this->processor->extractFixDelayEmbed($taskRunFile, [$this->track(0.5)], [0, 1]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('mkvmerge refused', $result->getMessage());
    }

    public function testAFailedExtractionStopsBeforeAnyTrackIsPadded(): void
    {
        $extractor = self::createStub(AudioExtractorProcessor::class);
        $extractor->method('extractAudio')->willReturn(Result::commandFailure('mkvextract refused'));
        $this->rebuildWith(null, null, $extractor);
        $taskRunFile = new TaskRunFile($this->workDir . '/Show - S01E01.mkv');

        self::assertTrue($this->processor->extractFixDelayEmbed($taskRunFile, [$this->track(0.5)], [0, 1])->isFailure());
        self::assertSame([], $this->argvs);
    }

    /**
     * Rebuild the subject swapping one collaborator; everything else stays as setUp
     * wired it.
     */
    private function rebuildWith(
        ?FfprobeClient            $ffprobe = null,
        ?AudioTempFileRegistry    $registry = null,
        ?AudioExtractorProcessor  $extractor = null,
    ): void {
        $exec = self::createStub(CommandRunner::class);
        $exec->method('run')->willReturnCallback(function (CommandLine $command): Result {
            $this->argvs[] = $command->argv();
            if ($this->ffmpegWritesOutput) {
                file_put_contents($this->paddedPath, str_repeat('y', 120));
            }
            return $this->ffmpegSucceeds ? Result::success() : Result::commandFailure('rc=1');
        });
        $exec->method('output')->willReturn('');

        $installer = self::createStub(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());

        $this->processor = new AudioProcessor(
            $this->logger,
            new ResultHandler($this->logger),
            $extractor ?? $this->extractor,
            $this->embedder,
            $registry ?? $this->registry,
            $installer,
            $exec,
            $ffprobe ?? $this->ffprobe,
            ToolPaths::offPath(),
            new FlatTrashPathProvider(fn(): string => $this->config->getTrashDir()),
            FileTransferFactory::sameDevice(),
        );
    }

    // fallback bitrate

    public function testATrackWithNoBitrateIsReEncodedAtTheFallback(): void
    {
        $track = $this->track(0.5);
        $track->setBitrate('');

        self::assertTrue($this->processor->fixAudioDelay($track)->isSuccess());
        self::assertSame(AudioProcessor::DEFAULT_FALLBACK_BITRATE, $this->argAfter('-b:a'));

        self::assertTrue($this->processor->fixAudioDelay($track, '256k')->isSuccess());
        self::assertSame('256k', $this->argAfter('-b:a'));
    }

    public function testATrackWithItsOwnBitrateIgnoresTheFallback(): void
    {
        self::assertTrue($this->processor->fixAudioDelay($this->track(0.5), '256k')->isSuccess());

        self::assertSame('128k', $this->argAfter('-b:a'));
    }
}
