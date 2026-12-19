<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Audio\Processors;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Audio\Models\AudioFile;
use App\MediaProcessing\Audio\Models\AudioTrack;
use App\MediaProcessing\Audio\Processors\AudioEmbedderProcessor;
use App\MediaProcessing\Audio\Processors\AudioExtractorProcessor;
use App\MediaProcessing\Audio\Processors\AudioProcessor;
use App\MediaProcessing\Audio\Processors\AudioTempFileRegistry;
use App\MediaProcessing\Pipeline\Models\FileReplacement;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\FlatTrashPathProvider;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;
use Tests\Support\UnusedTempPath;

final class AudioProcessorTest extends TestCase
{
    use CreatesTemporaryDirectories;
    /** @var Result<never>|null */
    private ?Result $namePlanRefusal = null;

    /** @var Config&Stub */
    private Config $config;

    /** @var LoggerInterface&Stub */
    private LoggerInterface $logger;

    /** @var ResultHandler&Stub */
    private ResultHandler $resultHandler;

    /** @var AudioExtractorProcessor&Stub */
    private AudioExtractorProcessor $audioExtractor;

    /** @var AudioEmbedderProcessor&Stub */
    private AudioEmbedderProcessor $audioEmbedder;

    /** @var AudioTempFileRegistry&Stub */
    private AudioTempFileRegistry $audioHelper;

    /** @var FileInstaller&Stub */
    private FileInstaller $fileInstaller;

    /** @var CommandRunner&Stub */
    private CommandRunner $execCommand;

    /** @var FfprobeClient&Stub */
    private FfprobeClient $ffprobeClient;

    private AudioProcessor $processor;

    protected function setUp(): void
    {
        $this->config = self::createStub(Config::class);
        $this->logger = self::createStub(LoggerInterface::class);
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->audioExtractor = self::createStub(AudioExtractorProcessor::class);
        $this->audioEmbedder = self::createStub(AudioEmbedderProcessor::class);
        $this->audioHelper = self::createStub(AudioTempFileRegistry::class);
        $this->fileInstaller = self::createStub(FileInstaller::class);
        $this->fileInstaller->method('planNewVersionPath')->willReturnCallback(fn(): Result => $this->namePlanRefusal ?? Result::success());
        $this->execCommand = self::createStub(CommandRunner::class);
        $this->ffprobeClient = self::createStub(FfprobeClient::class);

        $this->processor = new AudioProcessor(
            $this->logger,
            $this->resultHandler,
            $this->audioExtractor,
            $this->audioEmbedder,
            $this->audioHelper,
            $this->fileInstaller,
            $this->execCommand,
            $this->ffprobeClient,
            ToolPaths::offPath(),
            new FlatTrashPathProvider(fn(): string => $this->config->getTrashDir()),
            FileTransferFactory::sameDevice(),
        );
    }

    public function testNameRefusalPreventsAudioExtractionAndEncoding(): void
    {
        $message = 'The new version cannot be installed';
        $this->namePlanRefusal = Result::fileSystemFailure($message);
        $this->audioExtractor->method('extractAudio')->willReturnCallback(static function (): never {
            self::fail('A refused name must stop before audio extraction');
        });
        $item = new TaskRunFile('/media/episode.mp4');

        $result = $this->processor->extractFixDelayEmbed($item, [$this->createTrackWithFile('/tmp/audio.aac', 1.0)], [0, 1]);

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame($message, $result->getMessage());
    }

    // finalize: the installed name follows the Matroska output

    /**
     * mkvmerge wrote the output, so an MP4 source is installed as `.mkv`. Installing it
     * under the source's `.mp4` name would label Matroska bytes as MP4.
     *
     * @return iterable<string, array{string, ?string}>
     */
    public static function sourcesAndForcedExtensions(): iterable
    {
        yield 'an mkv keeps its name' => ['/library/Show.mkv', null];
        yield 'an mp4 becomes an mkv' => ['/library/Show.mp4', 'mkv'];
        yield 'an uppercase MKV keeps its name' => ['/library/Show.MKV', null];
    }

    #[DataProvider('sourcesAndForcedExtensions')]
    public function testFinalizeInstallsTheMatroskaOutputUnderAnMkvName(string $source, ?string $forced): void
    {
        $installer = $this->createMock(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());
        $installer->expects($this->once())->method('installNewVersion')
            ->with(self::isInstanceOf(TaskRunFile::class), '/tmp/out.mkv', $forced)
            ->willReturn(Result::successWithObject(
                FileReplacement::make($source, '/library/Show.mkv', null),
            ));
        $processor = new AudioProcessor(
            $this->logger,
            $this->resultHandler,
            $this->audioExtractor,
            $this->audioEmbedder,
            $this->audioHelper,
            $installer,
            $this->execCommand,
            $this->ffprobeClient,
            ToolPaths::offPath(),
            new FlatTrashPathProvider(fn(): string => $this->config->getTrashDir()),
            FileTransferFactory::sameDevice(),
        );

        self::assertTrue($processor->finalize(new TaskRunFile($source), [], '/tmp/out.mkv')->isSuccess());
    }

    // No tracks

    public function testExtractFixDelayEmbedReturnsNoOpForEmptyTracks(): void
    {
        $taskRunFile = self::createStub(\App\MediaProcessing\Pipeline\Models\TaskRunFile::class);

        $result = $this->processor->extractFixDelayEmbed($taskRunFile, [], [0, 1]);

        $this->assertTrue($result->isNoOp());
    }

    // fixAudioDelay: file not found

    public function testFixAudioDelayReturnsFailureForNonexistentFile(): void
    {
        $track = $this->createTrackWithFile('/nonexistent/audio.aac', 0.0);

        $result = $this->processor->fixAudioDelay($track);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isFileNotFoundFailure());
    }

    // fixAudioDelay: no delay

    public function testFixAudioDelayReturnsNoOpForZeroDelay(): void
    {
        $path = UnusedTempPath::with('test_audio_', '.aac');
        file_put_contents($path, str_repeat('x', 100));
        $track = $this->createTrackWithFile($path, 0.0);

        $result = $this->processor->fixAudioDelay($track);

        $this->assertTrue($result->isNoOp());

        @unlink($path);
    }

    /**
     * The FIXED backup has to reach the ledger, not just the disk.
     *
     * {@see \App\Tasks\Housekeeping\TrashRetentionSweeper} works exclusively from the trash
     * ledgers, that is what makes another application's trash unreachable, so a copy
     * recorded nowhere is a copy nothing can ever expire. This one was written and
     * forgotten, which meant every delay fix leaked a full audio track into the trash
     * permanently, whatever the user set retention to.
     */
    public function testTheFixedAudioBackupIsRecordedInTheTrashLedger(): void
    {
        $this->fixDelayWith($this->processor, true);
    }

    /**
     * The FIXED copy is a courtesy, so a trash disk without the room an output needs leaves it
     * unwritten and unrecorded, and the delay fix goes on.
     */
    public function testAFullTrashDiskWritesNoFixedCopyAndTheFixGoesOn(): void
    {
        $processor = new AudioProcessor(
            $this->logger,
            $this->resultHandler,
            $this->audioExtractor,
            $this->audioEmbedder,
            $this->audioHelper,
            $this->fileInstaller,
            $this->execCommand,
            $this->ffprobeClient,
            ToolPaths::offPath(),
            new FlatTrashPathProvider(fn(): string => $this->config->getTrashDir(), FileTransferFactory::sameDeviceWithFreeSpace(10.0)),
            FileTransferFactory::sameDeviceWithFreeSpace(10.0),
        );

        $this->fixDelayWith($processor, false);
    }

    private function fixDelayWith(AudioProcessor $processor, bool $copyKept): void
    {
        $workDir = $this->createTemporaryDirectory('audioproc') . '/audioproc';
        $trashDir = $workDir . '/trash';
        mkdir($trashDir, 0777, true);

        $source = $workDir . '/track.aac';
        file_put_contents($source, str_repeat('x', 100));

        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->audioExtractor->method('extractAudio')->willReturn(Result::success());
        $this->audioHelper->method('getTempFile')->willReturn($workDir . '/track_padded.aac');
        $this->ffprobeClient->method('showStreams')->willReturn(
            Result::successWithString("codec_type=audio\nsample_rate=48000\nchannels=6\n"),
        );
        // ffmpeg "runs" by producing the padded file the processor then checks for.
        $this->execCommand->method('run')->willReturnCallback(
            static function () use ($workDir): Result {
                file_put_contents($workDir . '/track_padded.aac', str_repeat('y', 120));

                return Result::success();
            },
        );
        $this->audioEmbedder->method('embed')->willReturn(Result::success());

        $track = $this->createTrackWithFile($source, 0.5);
        $track->setBitrate('128k');
        $track->setEncoder('aac');
        $taskRunFile = new TaskRunFile($workDir . '/Show - S01E01.mkv');

        $result = $processor->extractFixDelayEmbed($taskRunFile, [$track], [0, 1]);

        self::assertTrue($result->isSuccess(), $result->getMessage());

        /** @var list<array{role: string, filename: string, track: int|null}> $recorded */
        $recorded = $taskRunFile->getItemDataValue('__trash_files') ?? [];
        $roles = array_column($recorded, 'role');
        if ($copyKept) {
            self::assertContains('fixed_audio', $roles, 'The backup must be recorded, or retention can never reach it.');
        } else {
            self::assertNotContains('fixed_audio', $roles);
            self::assertSame(['.', '..'], scandir($trashDir));
        }

        $this->deleteDirectory($workDir);
    }

    // Helpers

    private function deleteDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach ((array) scandir($path) as $entry) {
            if ($entry === '.' || $entry === '..' || !is_string($entry)) {
                continue;
            }
            $current = $path . '/' . $entry;
            is_dir($current) ? $this->deleteDirectory($current) : @unlink($current);
        }
        @rmdir($path);
    }

    private function createTrackWithFile(string $realPath, float $delay): AudioTrack
    {
        $audioFile = new AudioFile($realPath);

        $track = new AudioTrack();
        $track->setId(1);
        $track->setDelay($delay);
        $track->setCodec('aac');
        $track->setChannels('6');
        $track->setAudioFile($audioFile);

        return $track;
    }
}
