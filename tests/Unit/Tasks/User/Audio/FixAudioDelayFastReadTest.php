<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Audio;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashPathProvider;
use App\MediaInfo\MediaInfoParseSpeed;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Audio\MetadataProviders\AudioTrackProvider;
use App\MediaProcessing\Audio\Models\AudioTrack;
use App\MediaProcessing\Audio\Processors\AudioProcessor;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Audio\FixAudioDelay;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Fix Audio Sync Delay acts on a file whose stored MediaInfo a fast read wrote, in the run that
 * reaches it, and no such file waits for Read Detailed MediaInfo.
 *
 * A fast read can leave an audio track's delay and length empty. mkvmerge reads each track's
 * first timestamp from a Matroska file, so a file where it timed every audio track and found
 * none late is settled without another MediaInfo read. A file with a track to fix, or with a
 * track mkvmerge could not time, is read in detail by the task itself, in memory.
 */
final class FixAudioDelayFastReadTest extends TestCase
{
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;
    use CreatesTemporaryDirectories;

    private const string SOURCE = '/library/Show/S01E01.mkv';

    /** @var AudioProcessor&MockObject */
    private AudioProcessor $audioProcessor;

    private string $tempFile;

    /** @var list<string> The paths the task read in memory, in order. */
    private array $readInMemory = [];

    protected function setUp(): void
    {
        $this->audioProcessor = $this->createMock(AudioProcessor::class);
        $this->tempFile = $this->createTemporaryDirectory(TaskKeys::of(FixAudioDelay::class)) . '/S01E01.tmp.mkv';
        file_put_contents($this->tempFile, 'fixed output');
    }

    public function testAFastReadMatroskaFileWithNoLateTrackIsSettledWithoutADetailedRead(): void
    {
        $this->audioProcessor->expects(self::never())->method('extractFixDelayEmbed');

        $result = $this->process(self::source(0.0), self::stored(MediaInfoParseSpeed::Fast, null, null), self::detailed(0.5));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringContainsString('No audio track has a delay', $result->getMessage());
        self::assertSame([], $this->readInMemory, 'mkvmerge timed every audio track, so MediaInfo is not read again.');
    }

    /** The detailed read gives the cross-check its second source, which a fast read left empty. */
    public function testAFastReadFileWithALateTrackIsReadInDetailBeforeItIsFixed(): void
    {
        $this->audioProcessor->expects(self::never())->method('extractFixDelayEmbed');

        $result = $this->process(self::source(0.5), self::stored(MediaInfoParseSpeed::Fast, null, null), self::detailed(0.7));

        self::assertSame([self::SOURCE], $this->readInMemory);
        self::assertTrue($result->isFailure());
        self::assertSame('The audio tracks report conflicting delays', $result->getMessage());
    }

    public function testAFastReadFileIsFixedInOneRunWithTheLengthOfTheDetailedRead(): void
    {
        $this->audioProcessor->expects(self::once())->method('extractFixDelayEmbed')->willReturn(Result::successWithString($this->tempFile));
        // The output grew by 0.1 s where its delay was 0.5 s, which only the detailed length shows.
        $result = $this->process(self::source(0.5), self::stored(MediaInfoParseSpeed::Fast, null, null), self::detailed(0.5), outputLength: 3000.1);

        self::assertSame([self::SOURCE, $this->tempFile], $this->readInMemory);
        self::assertTrue($result->isFailure());
        self::assertStringStartsWith("The output lost an audio track's delay", $result->getMessage());
    }

    public function testAFastReadFileWithALateTrackIsFixedInTheSameRun(): void
    {
        $this->audioProcessor->expects(self::once())->method('extractFixDelayEmbed')->willReturn(Result::successWithString($this->tempFile));
        $this->audioProcessor->expects(self::once())->method('finalize')->willReturn(Result::success());

        $result = $this->process(self::source(0.5), self::stored(MediaInfoParseSpeed::Fast, null, null), self::detailed(0.5));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
    }

    /** mkvmerge names no first timestamp for a track whose first packet lies past what it reads. */
    public function testAFastReadTrackThatMkvmergeCouldNotTimeIsReadInDetail(): void
    {
        $this->audioProcessor->expects(self::once())->method('extractFixDelayEmbed')->willReturn(Result::successWithString($this->tempFile));
        $this->audioProcessor->expects(self::once())->method('finalize')->willReturn(Result::success());

        $result = $this->process(self::source(null), self::stored(MediaInfoParseSpeed::Fast, null, null), self::detailed(0.5));

        self::assertSame(self::SOURCE, $this->readInMemory[0] ?? null);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->changed);
    }

    public function testADryRunReadsAFastReadFileWithALateTrackInDetailToo(): void
    {
        $this->audioProcessor->expects(self::never())->method('extractFixDelayEmbed');

        $result = $this->process(self::source(0.5), self::stored(MediaInfoParseSpeed::Fast, null, null), self::detailed(0.7), dryRun: true);

        self::assertSame([self::SOURCE], $this->readInMemory);
        self::assertFalse($result->isSuccess());
        self::assertSame('The audio tracks report conflicting delays', $result->getMessage());
    }

    public function testAFileWhoseDetailedReadFailsIsNotFixed(): void
    {
        $this->audioProcessor->expects(self::never())->method('extractFixDelayEmbed');

        $result = $this->process(self::source(0.5), self::stored(MediaInfoParseSpeed::Fast, null, null), null);

        self::assertTrue($result->isFailure());
        self::assertSame(NameMark::fromStars('Could not read the *Detailed MediaInfo*'), $result->getMessage());
    }

    public function testAFileReadInDetailIsNotReadAgain(): void
    {
        $this->audioProcessor->expects(self::once())->method('extractFixDelayEmbed')->willReturn(Result::successWithString($this->tempFile));
        $this->audioProcessor->expects(self::once())->method('finalize')->willReturn(Result::success());

        $result = $this->process(self::source(0.5), self::stored(MediaInfoParseSpeed::Standard, 0.5, 3000.0), self::detailed(0.9));

        self::assertSame([$this->tempFile], $this->readInMemory, 'Only the output is read in memory.');
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /**
     * mkvmerge's reading of the source, with one audio track that starts at `$delay` seconds, or
     * that carries no first timestamp for null.
     *
     * @return array<string, mixed>
     */
    private static function source(?float $delay): array
    {
        $properties = ['number' => 1];
        if ($delay !== null) {
            $properties['minimum_timestamp'] = $delay * 1_000_000_000;
        }

        return [
            'container' => ['type' => 'Matroska', 'properties' => ['duration' => 3600.0 * 1_000_000_000]],
            'tracks'    => [['type' => 'audio', 'id' => 0, 'properties' => $properties]],
        ];
    }

    private static function stored(MediaInfoParseSpeed $speed, ?float $delay, ?float $length): MediaInfoRecord
    {
        return new MediaInfoRecord(
            general    : new MediaInfoGeneral(parseSpeed: $speed),
            audioTracks: [new MediaInfoAudio(trackId: 1, delay: $delay, duration: $length)],
        );
    }

    private static function detailed(float $delay): MediaInfoRecord
    {
        return self::stored(MediaInfoParseSpeed::Standard, $delay, 3000.0);
    }

    /**
     * @param array<string, mixed> $source
     * @param MediaInfoRecord|null $inMemory What the task's own read of the source answers, or null for a read that fails.
     * @return Result<ProcessOutcome>
     */
    private function process(array $source, MediaInfoRecord $stored, ?MediaInfoRecord $inMemory, float $outputLength = 3000.5, bool $dryRun = false): Result
    {
        $output = [
            'container' => ['properties' => ['duration' => 3599.5 * 1_000_000_000]],
            'tracks'    => [['type' => 'audio', 'id' => 0, 'properties' => ['number' => 1]]],
        ];
        $mkvMerge = self::createStub(MkvMergeProvider::class);
        $mkvMerge->method('getMetadataResult')->willReturnOnConsecutiveCalls(Result::successWithArray($source), Result::successWithArray($output));

        $mediaInfo = self::createStub(MediaInfoService::class);
        $mediaInfo->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($stored));
        $mediaInfo->method('getMediaInfoForPathInMemory')->willReturnCallback(function (string $path) use ($inMemory, $outputLength): Result {
            $this->readInMemory[] = $path;
            if ($path === self::SOURCE) {
                return $inMemory === null ? Result::commandFailure('mediainfo timed out') : Result::successWithObject($inMemory);
            }

            return Result::successWithObject(new MediaInfoRecord(audioTracks: [new MediaInfoAudio(trackId: 1, delay: 0.0, duration: $outputLength)]));
        });

        $track = new AudioTrack();
        $track->setId(1);
        $track->setEncoder('aac');
        $track->setCodec('AAC');
        $track->setLanguage('eng');
        $tracks = self::createStub(AudioTrackProvider::class);
        $tracks->method('getTracks')->willReturn(Result::successWithArray([$track]));

        $trash = self::createStub(TrashPathProvider::class);
        $trash->method('getTrashVariantFile')->willReturn(Result::successWithString(dirname($this->tempFile) . '/S01E01.trash.mkv'));
        $trash->method('toTrashRelative')->willReturnArgument(0);
        $factory = self::createStub(TaskRunFileFactory::class);
        $factory->method('createTaskRunFile')->willReturn(new TaskRunFile($this->tempFile));

        $config = self::createStub(Config::class);
        $master = self::createStub(RunOptions::class);
        $master->method('isDryRun')->willReturn($dryRun);
        $config->method('runOptions')->willReturn($master);
        $options = new TaskRunOptions();
        $options->initialize([]);

        $task = new FixAudioDelay(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $mkvMerge,
            $mediaInfo,
            $tracks,
            $this->audioProcessor,
            $trash,
            $factory,
            $options,
            $this->temporaryTransfer(FileTransferFactory::sameDevice()),
            LiveFileQueryFactory::create(),
            self::createStub(MkvMergeProcessor::class),
            self::createStub(FfprobeClient::class),
        );

        return $task->processItem(new TaskRunFile(self::SOURCE));
    }
}
