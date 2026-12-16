<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Audio\Processors;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Audio\Models\AudioFile;
use App\MediaProcessing\Audio\Models\AudioTrack;
use App\MediaProcessing\Audio\Processors\AudioExtractorProcessor;
use App\MediaProcessing\Audio\Processors\AudioTempFileRegistry;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * AudioExtractorProcessor picks mkvextract vs ffmpeg by codec and builds the extraction
 * command. The binaries are never run: CommandRunner is mocked and returns a failure so the
 * captured command can be asserted before the post-extraction file_exists() validation.
 *
 * escapeshellarg() is platform-sensitive, so expected fragments are built with it here.
 */
#[AllowMockObjectsWithoutExpectations]
final class AudioExtractorProcessorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string PATH = '/media/movies/Some Movie.mkv';

    /** @var LoggerInterface&Stub */
    private LoggerInterface $logger;
    /** @var ResultHandler&Stub */
    private ResultHandler $resultHandler;
    /** @var AudioTempFileRegistry&MockObject */
    private AudioTempFileRegistry $audioHelper;
    /** @var CommandRunner&Stub */
    private CommandRunner $execCommand;
    /** @var FfprobeClient&MockObject */
    private FfprobeClient $ffprobeClient;

    private AudioExtractorProcessor $processor;
    private TaskRunFile $taskRunFile;

    protected function setUp(): void
    {
        $this->logger = self::createStub(LoggerInterface::class);
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->audioHelper = $this->createMock(AudioTempFileRegistry::class);
        $this->execCommand = self::createStub(CommandRunner::class);
        $this->ffprobeClient = $this->createMock(FfprobeClient::class);

        $this->processor = new AudioExtractorProcessor(
            $this->logger,
            $this->resultHandler,
            $this->audioHelper,
            $this->execCommand,
            $this->ffprobeClient,
            ToolPaths::offPath(),
        );

        $this->taskRunFile = new TaskRunFile(self::PATH);
    }

    // Guard

    public function testExtractAudioRejectsEmptyTrackList(): void
    {
        $result = $this->processor->extractAudio($this->taskRunFile, []);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('Audio tracks not found', $result->getMessage());
    }

    // mkvextract path (default codec)

    public function testNormalCodecBuildsMkvExtractCommand(): void
    {
        $track = $this->track(id: 0, codec: 'AAC', outPath: '/tmp/out0.mka');
        // A non-ffmpeg codec must NOT consult ffprobe for stream mapping.
        $this->ffprobeClient->expects($this->never())->method('audioStreams');

        $command = $this->captureCommand([$track]);

        // `<id>:<path>` is ONE mkvextract argument, and it needs no quoting of its
        // own. Quoting was only ever there to survive a shell that is no longer in
        // the picture.
        $this->assertSame(
            'mkvextract tracks ' . CommandLine::quote(self::PATH) . ' 0:/tmp/out0.mka',
            $command,
        );
    }

    /** mkvextract ends with a warning, and the track it wrote is cut short. */
    public function testASourceThatCouldNotBeReadToItsEndIsAFailure(): void
    {
        $this->execCommand->method('run')->willReturn(Result::success());
        $this->execCommand->method('output')->willReturn('This usually indicates a damaged file structure. The file will not be processed further.');
        $this->audioHelper->expects($this->once())->method('deleteTempFiles');

        $result = $this->processor->extractAudio($this->taskRunFile, [$this->track(id: 0, codec: 'AAC', outPath: '/tmp/out0.mka')]);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('could not be read to its end', $result->getMessage());
    }

    public function testMkvExtractFailurePropagatesAndCleansUp(): void
    {
        $track = $this->track(id: 0, codec: 'AAC', outPath: '/tmp/out0.mka');
        $this->execCommand->method('run')->willReturn(Result::commandFailure('x'));
        $this->execCommand->method('output')->willReturn('err');
        $this->audioHelper->expects($this->once())->method('deleteTempFiles');

        $result = $this->processor->extractAudio($this->taskRunFile, [$track]);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('MKVExtract failed', $result->getMessage());
    }

    // ffmpeg path (the special codec)

    public function testSpecialCodecBuildsFfmpegCommandWithMappedStreamIndex(): void
    {
        // This exact codec string is the one that flips the processor to ffmpeg.
        $track = $this->track(id: 5, codec: 'unknown, format tag 0x0161', outPath: '/tmp/out5.wav');
        // ffprobe maps mkvmerge track id 5. The first audio stream (index 0).
        $this->ffprobeClient->method('audioStreams')
            ->willReturn(Result::successWithArray([['tags' => ['mkv_track_id' => 5]]]));

        $command = $this->captureCommand([$track]);

        // `-map 0:a:0` is one token: the stream index used to be escaped on its own
        // and spliced into the middle of it, which produced `0:a:"0"`.
        $this->assertSame(
            'ffmpeg -y -i ' . CommandLine::quote(self::PATH)
            . ' -map 0:a:0 -c:a copy /tmp/out5.wav',
            $command,
        );
    }

    /**
     * mkvmerge track ids are not ffmpeg audio-stream indexes: ffmpeg counts audio
     * streams from zero in file order, mkvmerge numbers every track in the container.
     * The mapping comes from the `mkv_track_id` tag, and getting it wrong extracts a
     * different track under this one's name.
     */
    public function testTheMkvTrackIdIsMatchedByTagNotByPosition(): void
    {
        $track = $this->track(id: 7, codec: 'unknown, format tag 0x0161', outPath: '/tmp/out7.wav');
        $this->ffprobeClient->method('audioStreams')->willReturn(Result::successWithArray([
            ['tags' => ['mkv_track_id' => 3]],
            ['tags' => ['mkv_track_id' => 7]],   // ← the one we want: audio index 1
            ['tags' => ['mkv_track_id' => 9]],
        ]));

        self::assertStringContainsString('-map 0:a:1 ', $this->captureCommand([$track]));
    }

    public function testAStreamWithNoMkvTrackIdTagIsCountedButNeverMatched(): void
    {
        // An untagged stream still advances the audio index. Skipping it would shift
        // every later track by one.
        $track = $this->track(id: 7, codec: 'unknown, format tag 0x0161', outPath: '/tmp/out7.wav');
        $this->ffprobeClient->method('audioStreams')->willReturn(Result::successWithArray([
            ['tags' => []],
            ['tags' => ['mkv_track_id' => 7]],
        ]));

        self::assertStringContainsString('-map 0:a:1 ', $this->captureCommand([$track]));
    }

    public function testATrackIdNoStreamClaimsIsRefusedRatherThanMappedToZero(): void
    {
        $track = $this->track(id: 7, codec: 'unknown, format tag 0x0161', outPath: '/tmp/out7.wav');
        $this->ffprobeClient->method('audioStreams')->willReturn(Result::successWithArray([
            ['tags' => ['mkv_track_id' => 3]],
        ]));

        $result = $this->processor->extractAudio($this->taskRunFile, [$track]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('#7', $result->getMessage());
    }

    public function testTheTagIsComparedAsAnIntegerSoAStringIdStillMatches(): void
    {
        // ffprobe reports tag values as strings; a strict comparison against the int
        // track id would never match, and every ffmpeg-path extraction would refuse.
        $track = $this->track(id: 5, codec: 'unknown, format tag 0x0161', outPath: '/tmp/out5.wav');
        $this->ffprobeClient->method('audioStreams')->willReturn(Result::successWithArray([
            ['tags' => ['mkv_track_id' => '5']],
        ]));

        self::assertStringContainsString('-map 0:a:0 ', $this->captureCommand([$track]));
    }

    public function testAnUnprobeableFileFailsTheFfmpegExtractionPath(): void
    {
        $track = $this->track(id: 5, codec: 'unknown, format tag 0x0161', outPath: '/tmp/out5.wav');
        $this->ffprobeClient->method('audioStreams')->willReturn(Result::commandFailure('ffprobe missing'));

        $result = $this->processor->extractAudio($this->taskRunFile, [$track]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Could not retrieve audio streams', $result->getMessage());
    }

    public function testEveryExtractionTargetIsRegisteredForCleanupOnBothPaths(): void
    {
        // A temp file nothing registered is a temp file nothing deletes, and these are
        // whole audio tracks, so the leak is measured in gigabytes.
        $mkvTrack = $this->track(id: 1, codec: 'AAC', outPath: '/tmp/out1.aac');
        $this->audioHelper->expects($this->once())->method('addTempFile')->with('/tmp/out1.aac');

        $this->captureCommand([$mkvTrack]);
    }

    public function testTheFfmpegPathRegistersItsTargetsToo(): void
    {
        $track = $this->track(id: 5, codec: 'unknown, format tag 0x0161', outPath: '/tmp/out5.wav');
        $this->ffprobeClient->method('audioStreams')
            ->willReturn(Result::successWithArray([['tags' => ['mkv_track_id' => 5]]]));
        $this->audioHelper->expects($this->once())->method('addTempFile')->with('/tmp/out5.wav');

        $this->captureCommand([$track]);
    }

    public function testAFailedFfmpegExtractionCleansUpAndReportsIt(): void
    {
        $track = $this->track(id: 5, codec: 'unknown, format tag 0x0161', outPath: '/tmp/out5.wav');
        $this->ffprobeClient->method('audioStreams')
            ->willReturn(Result::successWithArray([['tags' => ['mkv_track_id' => 5]]]));
        $this->execCommand->method('run')->willReturn(Result::commandFailure('rc=1'));
        $this->execCommand->method('output')->willReturn('ffmpeg said no');
        // Half-written extracts must not survive a failed run and be embedded later.
        $this->audioHelper->expects($this->once())->method('deleteTempFiles');

        $result = $this->processor->extractAudio($this->taskRunFile, [$track]);

        self::assertTrue($result->isFailure());
        self::assertSame('FFmpeg failed: rc=1', $result->getMessage());
    }

    /** @return array<string, array{bool, string}> */
    public static function extractionOutcomes(): array
    {
        $cases = [];
        foreach (['mkvextract' => false, 'ffmpeg' => true] as $name => $ffmpeg) {
            foreach (['audio', 'missing', 'video', 'probe failure'] as $outcome) {
                $cases[$name . ' ' . $outcome] = [$ffmpeg, $outcome];
            }
        }
        return $cases;
    }

    /** Extraction validates each output through the injected command and probe boundaries. */
    #[DataProvider('extractionOutcomes')]
    public function testExtractionValidatesTheOutputWithoutRunningABinary(bool $ffmpeg, string $outcome): void
    {
        $path = $this->createTemporaryDirectory('audio-extract') . '/audio 100%.mka';
        if ($outcome !== 'missing') {
            file_put_contents($path, 'fixture');
        }
        $track = $this->track(7, $ffmpeg ? 'unknown, format tag 0x0161' : 'AAC', $path);
        $this->ffprobeClient->method('audioStreams')->willReturn(Result::successWithArray([
            ['tags' => ['mkv_track_id' => 3]],
            ['tags' => ['mkv_track_id' => '7']],
        ]));
        $probe = $outcome === 'probe failure'
            ? Result::commandFailure('Output probe failed.')
            : Result::successWithString('codec_type=' . ($outcome === 'video' ? 'video' : 'audio'));
        $this->ffprobeClient->expects($outcome === 'missing' ? self::never() : self::once())
            ->method('showStreams')->with($path)->willReturn($probe);
        $argv = $ffmpeg
            ? ['ffmpeg', '-y', '-i', self::PATH, '-map', '0:a:1', '-c:a', 'copy', $path]
            : ['mkvextract', 'tracks', self::PATH, '7:' . $path];
        $runner = $this->createMock(CommandRunner::class);
        $runner->expects(self::once())->method('run')
            ->with(self::callback(static fn(CommandLine $command): bool => $command->argv() === $argv))
            ->willReturn(Result::success());
        $processor = new AudioExtractorProcessor(
            $this->logger,
            $this->resultHandler,
            $this->audioHelper,
            $runner,
            $this->ffprobeClient,
            ToolPaths::offPath(),
        );

        $result = $processor->extractAudio($this->taskRunFile, [$track]);

        if ($outcome === 'probe failure') {
            self::assertSame($probe, $result);
            return;
        }
        if ($outcome === 'audio') {
            self::assertTrue($result->isSuccess());
            return;
        }
        self::assertTrue($result->isCommandFailure());
        self::assertSame(
            $outcome === 'missing' ? 'Failed to extract audio track: ' . PathNormalizer::forDisplay($path) : 'Extracted file is not an audio stream.',
            $result->getMessage(),
        );
    }

    // Helpers

    /**
     * @param AudioTrack[] $tracks
     */
    private function captureCommand(array $tracks): string
    {
        $command = null;
        // Return a failure so the method returns right after building+running the
        // command, before the on-disk file_exists() validation.
        $this->execCommand->method('run')->willReturnCallback(function (CommandLine $c) use (&$command): Result {
            $command = $c->render();
            return Result::commandFailure('stopped-for-capture');
        });
        $this->execCommand->method('output')->willReturn('');

        $result = $this->processor->extractAudio($this->taskRunFile, $tracks);
        $this->assertTrue($result->isFailure());

        $this->assertIsString($command, 'CommandRunner::run was never called');
        return $command;
    }

    /**
     * @return AudioTrack&MockObject
     */
    private function track(int $id, string $codec, string $outPath): AudioTrack
    {
        /** @var AudioFile&MockObject $audioFile */
        $audioFile = self::createStub(AudioFile::class);
        $audioFile->method('getRealPath')->willReturn($outPath);

        /** @var AudioTrack&MockObject $track */
        $track = self::createStub(AudioTrack::class);
        $track->method('getId')->willReturn($id);
        $track->method('getCodec')->willReturn($codec);
        $track->method('getAudioFile')->willReturn($audioFile);

        return $track;
    }
}
