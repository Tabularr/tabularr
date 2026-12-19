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
use App\Library\Files\TrashCopyRole;
use App\MediaInfo\Models\MediaInfoAudio;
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
use App\Web\Presenters\TrashCopyRoleVocabulary;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The four thresholds are pinned by {@see FixAudioDelayOptionsTest}, which reaches (but does
 * not assert the outcome of) the fix. This file pins the emission: a delay past the threshold,
 * fixed and verified within duration tolerance, produces a `changed` ProcessOutcome with
 * needsUpdate; a file with no delay is a real no-op that never invokes the audio processor;
 * and a fix whose output fails duration verification is a command failure that never finalizes
 * (never claims the change) and moves the rejected output aside for inspection.
 */
final class FixAudioDelayTest extends TestCase
{
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    use CreatesTemporaryDirectories;

    /** @var AudioProcessor&MockObject */
    private AudioProcessor $audioProcessor;

    private string $tempDir;
    private string $tempFile;
    private string $trashFile;
    private string $trashName = '';
    private ?TaskRunFile $item = null;

    protected function setUp(): void
    {
        $this->audioProcessor = $this->createMock(AudioProcessor::class);

        $this->tempDir = $this->createTemporaryDirectory(TaskKeys::of(FixAudioDelay::class));
        $this->tempFile = $this->tempDir . '/S01E01.tmp.mkv';
        $this->trashFile = $this->tempDir . '/S01E01.trash.mkv';
    }

    private function audioTrack(string $encoder = 'aac'): AudioTrack
    {
        $track = new AudioTrack();
        $track->setId(1);
        $track->setEncoder($encoder);
        $track->setCodec('AAC');
        $track->setLanguage('eng');
        return $track;
    }

    /**
 * @return array{container: array{properties: array{duration: float}}, tracks: list<array{type: string, id: int, properties: array{number: int, minimum_timestamp?: float|int}}>}
 */
    private function mkvMergeData(float $delaySeconds, float $durationSeconds = 3600.0): array
    {
        return [
            'container' => ['type' => 'Matroska', 'properties' => ['duration' => $durationSeconds * 1_000_000_000]],
            'tracks'    => [[
                'type'       => 'audio',
                'id'         => 0,
                'properties' => ['number' => 1, 'minimum_timestamp' => $delaySeconds * 1_000_000_000],
            ]],
        ];
    }

    /**
 * Output metadata: the fixed file, audio delay removed, in a container of $durationSeconds.
 *
 * @return array{container: array{properties: array{duration: float}}, tracks: list<array{type: string, id: int, properties: array{number: int, minimum_timestamp?: float|int}}>}
 */
    private function fixedMkvMergeData(float $durationSeconds): array
    {
        return [
            'container' => ['properties' => ['duration' => $durationSeconds * 1_000_000_000]],
            'tracks'    => [[
                'type'       => 'audio',
                'id'         => 0,
                'properties' => ['number' => 1],
            ]],
        ];
    }

    /** One audio track of $length seconds; the padded output is longer by the delay. */
    private function mediainfoRecord(float $length = 3000.0): MediaInfoRecord
    {
        return new MediaInfoRecord(audioTracks: [new MediaInfoAudio(trackId: 1, delay: 0.0, duration: $length)]);
    }

    /**
 * @param array<string, mixed>|null $outputMkvMergeData Metadata for the fixed file; null keeps
 * the run at the no-delay / dry-run region without an output to verify.
 * @param array<string, mixed> $options
 * @param array<string, mixed>|null $inputMkv
 * @param list<AudioTrack> $laterTracks
 * @return Result<ProcessOutcome>
 */
    private function process(
        float $delaySeconds,
        ?array $outputMkvMergeData = null,
        string $path = '/library/Show/S01E01.mkv',
        array $options = [],
        ?MediaInfoRecord $outputMediaInfo = null,
        ?array $inputMkv = null,
        ?MediaInfoRecord $inputInfo = null,
        bool $dryRun = false,
        ?ResultHandler $resultHandler = null,
        string $mode = '',
        array $laterTracks = [],
        string $finishedOutput = '',
    ): Result {
        $mkvMergeProvider = self::createStub(MkvMergeProvider::class);
        $mediainfoService = self::createStub(MediaInfoService::class);

        $source = $mode === 'source-tracks' ? Result::commandFailure('The file is locked') : Result::successWithArray($inputMkv ?? $this->mkvMergeData($delaySeconds));
        if ($outputMkvMergeData === null) {
            $mkvMergeProvider->method('getMetadataResult')->willReturn($source);
        } else {
            $mkvMergeProvider->method('getMetadataResult')->willReturnOnConsecutiveCalls(
                $source,
                $mode === 'output-tracks' ? Result::commandFailure('The output is locked') : Result::successWithArray($outputMkvMergeData),
            );
            $mediainfoService->method('getMediaInfoForPathInMemory')
                ->willReturn($mode === 'output-probe' ? Result::commandFailure('/tool/output probe failed') : Result::successWithObject($outputMediaInfo ?? $this->mediainfoRecord(3000.0 + $delaySeconds), 'ok'));
            // The audio processor's would-be output, so a rejection has a real file to move.
            file_put_contents($this->tempFile, 'fixed output');
        }
        $mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn($mode === 'probe' ? Result::commandFailure('/tool/probe failure') : Result::successWithObject($inputInfo ?? $this->mediainfoRecord(), 'ok'));

        $audioTrackProvider = self::createStub(AudioTrackProvider::class);
        $audioTrackProvider->method('getTracks')
            ->willReturn($mode === 'tracks' ? Result::commandFailure('/tool/tracks failure') : Result::successWithArray($mode === 'empty' ? [] : [$this->audioTrack(match ($mode) {
                'encoder' => 'dca',
                'no-encoder' => '',
                default => 'aac',
            }), ...$laterTracks], 'ok'));

        $trashPathProvider = self::createStub(TrashPathProvider::class);
        $trashPathProvider->method('getTrashVariantFile')->willReturnCallback(function (string $anchor, string $name, string $variant) use ($mode): Result {
            $this->trashName = basename($name) . ' ' . $variant;

            return $mode === 'trash' ? Result::fileSystemFailure('/trash/unavailable') : Result::successWithString($this->trashFile);
        });
        $trashPathProvider->method('toTrashRelative')->willReturnArgument(0);

        $taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        if ($mode === 'factory') {
            $taskRunFileFactory->method('createTaskRunFile')->willThrowException(new \DI\DependencyException('/container/factory failed'));
        } else {
            $taskRunFileFactory->method('createTaskRunFile')->willReturn(new TaskRunFile($this->tempFile));
        }

        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn($dryRun);
        $masterOptions->method('getFinishedOutputValue')->willReturn($finishedOutput);

        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        $task = new FixAudioDelay(
            $config,
            self::createStub(LoggerInterface::class),
            $resultHandler ?? self::createStub(ResultHandler::class),
            $mkvMergeProvider,
            $mediainfoService,
            $audioTrackProvider,
            $this->audioProcessor,
            $trashPathProvider,
            $taskRunFileFactory,
            $runOptions,
            $this->temporaryTransfer(FileTransferFactory::sameDevice()),
            LiveFileQueryFactory::create(),
            self::createStub(MkvMergeProcessor::class),
            self::createStub(FfprobeClient::class),
        );

        $this->item = new TaskRunFile($path);

        return $task->processItem($this->item);
    }

    /**
     * mkvmerge embeds the fixed audio and writes only Matroska. An MP4 is skipped unless the
     * run enables Convert Video to MKV, and nothing is extracted or installed.
     */
    public function testAnMp4IsSkippedUnlessConvertToMkvIsOn(): void
    {
        $this->audioProcessor->expects($this->never())->method('extractFixDelayEmbed');
        $this->audioProcessor->expects($this->never())->method('finalize');

        $result = $this->process(0.5, path: '/library/Show/S01E01.mp4');

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertStringContainsString(NameMark::fromStars('Turn on *Convert Video to MKV*'), $result->getMessage());
    }

    /** A WebM is Matroska, so it is fixed as it is, and the report says it became an MKV. */
    public function testAWebmIsFixedAndReportedAsConvertedWhenConvertToMkvIsOn(): void
    {
        $this->audioProcessor->method('extractFixDelayEmbed')
            ->willReturn(Result::successWithString($this->tempFile));
        $this->audioProcessor->expects($this->once())->method('finalize')
            ->willReturn(Result::successWithString('/library/Show/S01E01.mkv'));

        $result = $this->process(0.5, $this->fixedMkvMergeData(3599.5), '/library/Show/S01E01.webm', ['convert_to_mkv' => true]);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertNotNull($outcome->report);
        self::assertStringContainsString('converted to MKV', $outcome->report->summary);
    }

    /**
     * mkvmerge reads no delay and mkvextract no track of an MP4, so it is converted first, and
     * the fix works from the MKV, which holds what the MP4 has.
     *
     * @param list<array<string, mixed>> $streams
     * @param array<string, mixed> $options
     * @return Result<ProcessOutcome>
     */
    private function processMp4(array $streams, MkvMergeProcessor $converter, array $options = [], bool $dryRun = false, int $textTracks = 0): Result
    {
        $mkv = $this->tempDir . '/S01E01.converted.mkv';
        $source = ['container' => ['type' => 'MP4/QuickTime', 'properties' => []], 'tracks' => [['type' => 'audio', 'id' => 1, 'properties' => ['number' => 2]]]];
        $mkvMerge = self::createStub(MkvMergeProvider::class);
        $mkvMerge->method('getMetadataResult')->willReturnOnConsecutiveCalls(Result::successWithArray($source), Result::successWithArray($this->fixedMkvMergeData(3600.0)));
        $mkvMerge->method('readFresh')->willReturnCallback(fn(string $path): Result => $path === $mkv
            ? Result::successWithArray($this->mkvMergeData(0.5))
            : Result::commandFailure('read ' . $path));
        $text = array_fill(0, $textTracks, new \App\MediaInfo\Models\MediaInfoText(format: 'Timed Text', streamOrder: 2));
        $mediaInfo = self::createStub(MediaInfoService::class);
        $mediaInfo->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject(new MediaInfoRecord(audioTracks: [new MediaInfoAudio(trackId: 2, duration: 3000.0)], textTracks: $text)));
        $mediaInfo->method('getMediaInfoForPathInMemory')->willReturnCallback(fn(string $path): Result => Result::successWithObject($this->mediainfoRecord($path === $mkv ? 3000.0 : 3000.5)));
        $provider = self::createStub(AudioTrackProvider::class);
        $provider->method('getTracks')->willReturnCallback(fn(): Result => Result::successWithArray([$this->audioTrack()]));
        $ffprobe = self::createStub(FfprobeClient::class);
        $ffprobe->method('streamData')->willReturn(Result::successWithArray($streams));
        $trash = self::createStub(TrashPathProvider::class);
        $trash->method('getTrashVariantFile')->willReturn(Result::successWithString($this->trashFile));
        $factory = self::createStub(TaskRunFileFactory::class);
        $factory->method('createTaskRunFile')->willReturn(new TaskRunFile($this->tempFile));
        $config = self::createStub(Config::class);
        $master = self::createStub(RunOptions::class);
        $master->method('isDryRun')->willReturn($dryRun);
        $config->method('runOptions')->willReturn($master);
        $runOptions = new TaskRunOptions();
        $runOptions->initialize(['convert_to_mkv' => true, ...$options]);
        $task = new FixAudioDelay(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $mkvMerge,
            $mediaInfo,
            $provider,
            $this->audioProcessor,
            $trash,
            $factory,
            $runOptions,
            $this->temporaryTransfer(FileTransferFactory::sameDevice()),
            LiveFileQueryFactory::create(),
            $converter,
            $ffprobe,
        );
        $this->item = new TaskRunFile('/library/Show/S01E01.mp4');

        return $task->processItem($this->item);
    }

    /** @return MkvMergeProcessor&MockObject */
    private function converter(int $times): MkvMergeProcessor
    {
        $converter = $this->createMock(MkvMergeProcessor::class);
        $converter->expects(self::exactly($times))->method('remux')->willReturn(Result::success());
        $converter->expects(self::exactly($times))->method('setFinalize')->with(false);
        $converter->method('getTempFile')->willReturn($this->tempDir . '/S01E01.converted.mkv');

        return $converter;
    }

    /**
     * A picture from 1.4 s, as a transport stream counts, and one sound so much later.
     *
     * @return list<array<string, mixed>>
     */
    private static function streams(float $delay): array
    {
        return [
            ['codec_type' => 'video', 'start_time' => '0.000000', 'disposition' => ['attached_pic' => 1]],
            ['codec_type' => 'video', 'start_time' => '1.400000', 'disposition' => []],
            ['codec_type' => 'subtitle', 'start_time' => '0.000000', 'disposition' => []],
            ['codec_type' => 'audio', 'start_time' => sprintf('%.6f', 1.4 + $delay), 'disposition' => []],
        ];
    }

    public function testAnMp4IsFixedFromAnMkvOfIt(): void
    {
        $mkv = $this->tempDir . '/S01E01.converted.mkv';
        $this->audioProcessor->expects(self::once())->method('extractFixDelayEmbed')
            ->with(self::callback(static fn(TaskRunFile $file): bool => $file->getRealPath() === '/library/Show/S01E01.mp4'), self::anything(), [0], '128k', $mkv)
            ->willReturn(Result::successWithString($this->tempFile));
        $this->audioProcessor->expects(self::once())->method('finalize')->willReturn(Result::success());

        $result = $this->processMp4(self::streams(0.5), $this->converter(1));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->changed);
        self::assertSame('Fixed the audio delay and converted to MKV', $result->getValue()->report?->summary);
        self::assertFalse($this->item?->holdsOutput());
    }

    /** A track that is not late costs no conversion, and neither does a dry run or an excluded encoder. */
    public function testAnMp4WithNothingToFixIsNotConverted(): void
    {
        $this->audioProcessor->expects(self::never())->method('extractFixDelayEmbed');

        foreach ([-0.5, 0.1] as $delay) {
            $inTime = $this->processMp4(self::streams($delay), $this->converter(0));
            self::assertTrue($inTime->isSuccess());
            self::assertStringContainsString('No audio track has a delay', $inTime->getMessage());
        }
        $excluded = $this->processMp4(self::streams(0.5), $this->converter(0), ['skip_encoders' => ['aac']]);
        self::assertTrue($excluded->isSuccess());
        self::assertStringContainsString('Audio Encoders to Skip', $excluded->getMessage());
        $dry = $this->processMp4(self::streams(0.5), $this->converter(0), dryRun: true);
        self::assertTrue($dry->isSuccess());
        self::assertTrue($dry->getValue()->wouldChange);
        self::assertSame('Would fix the audio delay and convert to MKV', $dry->getValue()->report?->summary);
        $far = $this->processMp4(self::streams(61.0), $this->converter(0));
        self::assertTrue($far->isFailure());
        self::assertStringStartsWith('The audio delay is over the limit', $far->getMessage());
        $other = $this->processMp4([...self::streams(0.5), ['codec_type' => 'audio', 'start_time' => '0.0']], $this->converter(0));
        self::assertTrue($other->isFailure());
        self::assertStringStartsWith('Could not align the audio tracks', $other->getMessage());
    }

    public function testAnMp4ThatCannotBeConvertedIsNotTouched(): void
    {
        $this->audioProcessor->expects(self::never())->method('extractFixDelayEmbed');
        $this->audioProcessor->expects(self::never())->method('finalize');
        $converter = $this->createMock(MkvMergeProcessor::class);
        $converter->expects(self::once())->method('remux')->willReturn(Result::commandFailure('Remuxing failed'));

        $result = $this->processMp4(self::streams(0.5), $converter);

        self::assertTrue($result->isFailure());
        self::assertSame('Could not convert the file to MKV', $result->getMessage());
    }

    /** mkvmerge reads no QuickTime text, so the MKV without it waits for a look. */
    public function testAnMkvWithoutATrackOfTheSourceWaits(): void
    {
        $this->audioProcessor->method('extractFixDelayEmbed')->willReturn(Result::successWithString($this->tempFile));
        $this->audioProcessor->expects(self::once())->method('finalize')->willReturnCallback(static function (TaskRunFile $file): Result {
            self::assertTrue($file->holdsOutput());

            return Result::success();
        });

        $result = $this->processMp4(self::streams(0.5), $this->converter(1), textTracks: 1);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('mkvmerge left out 1 subtitle track.', $result->getValue()->reviewReason);
    }

    /**
 * A 0.5s delay, fixed and verified within the default tolerance (1s + the 0.5s removed),
 * emits a changed outcome carrying needsUpdate.
 */
    public function testAVerifiedFixEmitsChangedAndNeedsUpdate(): void
    {
        // The processor reports the path it wrote; the task verifies THAT file rather than
        // recomputing a name it can no longer predict.
        $this->audioProcessor->method('extractFixDelayEmbed')->willReturn(Result::successWithString($this->tempFile));
        $this->audioProcessor->expects($this->once())->method('finalize')
            ->willReturn(Result::success());

        // 3600 - 3598.8 = 1.2s drift, inside 1s + 0.5s.
        $result = $this->process(0.5, outputMkvMergeData: $this->fixedMkvMergeData(3598.8));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed, 'a verified delay fix must report changed');
        self::assertTrue($outcome->needsUpdate);
        self::assertTrue($outcome->isEvaluated());
    }

    /**
     * Wait When Unsure holds a fix whose delay only one reader sees, because mkvmerge and
     * MediaInfo disagree about it, and installs one both readers see.
     */
    public function testWaitWhenUnsureHoldsADelayOnlyOneReaderSees(): void
    {
        $this->audioProcessor->method('extractFixDelayEmbed')->willReturn(Result::successWithString($this->tempFile));
        $this->audioProcessor->expects($this->once())->method('finalize')->willReturn(Result::success());

        $result = $this->process(0.5, outputMkvMergeData: $this->fixedMkvMergeData(3598.8), finishedOutput: 'wait-when-unsure');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($this->item?->holdsOutput());
        self::assertSame(NameMark::fromStars('*Finished Output* is *Wait When Unsure*, and audio track 1 has a 0.5 s delay that only mkvmerge reads, so the fixed file waits in *Staged Files*.'), $outcome->reviewReason);
    }

    public function testWaitWhenUnsureInstallsADelayBothReadersSee(): void
    {
        $this->audioProcessor->method('extractFixDelayEmbed')->willReturn(Result::successWithString($this->tempFile));
        $this->audioProcessor->expects($this->once())->method('finalize')->willReturn(Result::success());
        $bothRead = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(trackId: 1, delay: 0.5, duration: 3000.0)]);

        $result = $this->process(0.5, outputMkvMergeData: $this->fixedMkvMergeData(3598.8), inputInfo: $bothRead, finishedOutput: 'wait-when-unsure');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertFalse($this->item?->holdsOutput());
        self::assertNull($outcome->reviewReason);
    }

    /** No delay over the threshold is a real no-op that never runs the audio processor. */
    public function testAFileWithoutDelayIsARealNoOp(): void
    {
        $this->audioProcessor->expects($this->never())->method('extractFixDelayEmbed');
        $this->audioProcessor->expects($this->never())->method('finalize');

        $result = $this->process(0.0);

        self::assertTrue(($result->isSuccess() && !$result->getValue()->hasEffect()));
        self::assertFalse($result->isDryRunNoOp(), 'no delay is a real no-op, not a dry-run prediction');
    }

    /**
 * When the fixed output drifts past the tolerance, the fix is rejected: a command failure
 * that never finalizes (never claims the change) and moves the output aside for inspection.
 */
    public function testAnOutputThatFailsVerificationIsRejectedWithoutFinalizing(): void
    {
        // The processor reports the path it wrote; the task verifies THAT file rather than
        // recomputing a name it can no longer predict.
        $this->audioProcessor->method('extractFixDelayEmbed')->willReturn(Result::successWithString($this->tempFile));
        $this->audioProcessor->expects($this->never())->method('finalize');

        // 5s of drift is well past 1s + 0.5s.
        $result = $this->process(0.5, outputMkvMergeData: $this->fixedMkvMergeData(3595.0));

        self::assertTrue($result->isFailure());
        self::assertSame("The fixed file's duration differs from the original\nOriginal: 3600 s, output: 3595 s", $result->getMessage());
        // The rejected output was moved to trash, leaving no temp behind.
        self::assertFileExists($this->trashFile);
        self::assertFileDoesNotExist($this->tempFile);
    }

    /**
     * Trash retention and Settings, Trash know only a copy a ledger names. A rejected output
     * never had a place in the library, so it carries no path to go back to.
     */
    public function testARejectedOutputIsRecordedInTheTrash(): void
    {
        $this->audioProcessor->method('extractFixDelayEmbed')->willReturn(Result::successWithString($this->tempFile));
        $this->audioProcessor->expects(self::never())->method('finalize');

        self::assertTrue($this->process(0.5, $this->fixedMkvMergeData(3595.0), '/library/Show/S01E01.webm', ['convert_to_mkv' => true])->isFailure());

        self::assertSame(
            [['role' => TrashCopyRole::FAILED_OUTPUT, 'filename' => $this->trashFile, 'track' => null, 'original_path' => null, 'track_info' => null]],
            $this->item?->getItemDataValue('__trash_files'),
        );
        self::assertSame('S01E01.mkv FAILED', $this->trashName);
        self::assertSame('Failed output', TrashCopyRoleVocabulary::of(TrashCopyRole::FAILED_OUTPUT)['label']);
    }
    /** @return iterable<string, array{string, non-empty-string, string}> */
    public static function unreadableTracks(): iterable
    {
        yield 'source' => ['source-tracks', 'Could not read the source tracks', 'The file is locked'];
        yield 'output' => ['output-tracks', 'Could not read the output tracks', 'The output is locked'];
    }

    /**
     * mkvmerge's reason is the file's, because the tracks of a locked file read as none.
     *
     * @param non-empty-string $summary
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unreadableTracks')]
    public function testTracksThatCannotBeReadFailTheFileWithTheReason(string $mode, string $summary, string $reason): void
    {
        $this->audioProcessor->method('extractFixDelayEmbed')->willReturn(Result::successWithString($this->tempFile));
        $this->audioProcessor->expects(self::never())->method('finalize');

        $result = $this->process(0.5, $this->fixedMkvMergeData(3600.5), mode: $mode);

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith($summary, $result->getMessage());
        self::assertSame($reason, $result->getCause()?->getMessage());
    }

    /** A locked file reads as no container, with no error and no tracks. */
    public function testASourceMkvmergeDoesNotRecognizeFailsWithTheReason(): void
    {
        $this->audioProcessor->expects(self::never())->method('extractFixDelayEmbed');

        $result = $this->process(0.5, inputMkv: ['container' => ['recognized' => false, 'supported' => false], 'errors' => []]);

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith("Could not read the source tracks\nmkvmerge does not recognize the file", $result->getMessage());
    }


    /** A rejected output that could not go to the trash is in no ledger, and the verdict is still the file's. */
    public function testARejectedOutputThatCannotBeKeptIsNotRecorded(): void
    {
        $this->audioProcessor->method('extractFixDelayEmbed')->willReturn(Result::successWithString($this->tempFile));
        $this->audioProcessor->expects(self::never())->method('finalize');
        mkdir($this->trashFile);
        touch($this->trashFile . '/kept');

        $result = $this->process(0.5, $this->fixedMkvMergeData(3595.0));

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith("The fixed file's duration differs", $result->getMessage());
        self::assertNull($this->item?->getItemDataValue('__trash_files'));
    }


    /** The task converts nanoseconds to seconds before passing the track to the processor. */
    public function testTheNanosecondOffsetReachesTheProcessorInSeconds(): void
    {
        $this->audioProcessor->expects($this->once())->method('extractFixDelayEmbed')
            ->with($this->anything(), $this->callback(static fn(array $tracks): bool => isset($tracks[0]) && $tracks[0] instanceof AudioTrack && $tracks[0]->getDelay() === 0.75), [0], '128k')
            ->willReturn(Result::commandFailure('Probe processor failure.'));

        self::assertSame('Could not fix the audio delay', $this->process(0.75)->getMessage());
    }
    /** Residual delay from either metadata source rejects the staged output. */
    #[\PHPUnit\Framework\Attributes\DataProvider('residualDelays')]
    public function testResidualDelayNeverInstallsOutput(bool $mkvDelay): void
    {
        $output = $this->fixedMkvMergeData(3600.0);
        $output['tracks'][0]['properties']['minimum_timestamp'] = $mkvDelay ? 500_000_000 : 0;
        $record = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(trackId: 1, delay: $mkvDelay ? 0.0 : 0.5)]);
        $this->audioProcessor->method('extractFixDelayEmbed')->willReturn(Result::successWithString($this->tempFile));
        $this->audioProcessor->expects(self::never())->method('finalize');
        self::assertTrue($this->process(0.5, $output, outputMediaInfo: $record)->isCommandFailure());
        self::assertFileExists($this->trashFile);
        self::assertFileDoesNotExist($this->tempFile);
    }

    /** @return iterable<string, array{bool}> */
    public static function residualDelays(): iterable
    {
        yield 'mkvmerge delay' => [true];
        yield 'MediaInfo delay' => [false];
    }

    /** A delay under the threshold is kept, and the track is not encoded again for it. */
    #[\PHPUnit\Framework\Attributes\TestWith([0.04, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([0.3, false])]
    public function testATrackWithASmallDelayKeepsIt(float $outputDelay, bool $accepted): void
    {
        $small = $this->audioTrack();
        $small->setId(2);
        $small->setDelay(0.04);
        $second = static fn(float $delay): array => ['type' => 'audio', 'id' => 1, 'properties' => ['number' => 2, 'minimum_timestamp' => $delay * 1_000_000_000]];
        $input = $this->mkvMergeData(0.5);
        $input['tracks'][] = $second(0.04);
        $output = $this->fixedMkvMergeData(3600.0);
        $output['tracks'][] = $second($outputDelay);
        $record = static fn(float $length, float $delay): MediaInfoRecord => new MediaInfoRecord(audioTracks: [
            new MediaInfoAudio(trackId: 1, delay: 0.0, duration: $length),
            new MediaInfoAudio(trackId: 2, delay: $delay, duration: 3000.0),
        ]);
        $this->audioProcessor->expects(self::once())->method('extractFixDelayEmbed')
            ->with(self::anything(), self::callback(static function (array $tracks): bool {
                [$delayed, $kept] = $tracks + [null, null];

                return $delayed instanceof AudioTrack && $delayed->getDelay() === 0.5 && $delayed->getKeptDelay() === 0.0
                    && $kept instanceof AudioTrack && $kept->getDelay() === 0.0 && $kept->getKeptDelay() === 0.04;
            }))
            ->willReturn(Result::successWithString($this->tempFile));
        $this->audioProcessor->expects($accepted ? self::once() : self::never())->method('finalize')->willReturn(Result::successWithString('/library/Show/S01E01.mkv'));

        $result = $this->process(
            0.5,
            $output,
            outputMediaInfo: $record(3000.5, $outputDelay),
            inputMkv: $input,
            inputInfo: $record(3000.0, 0.04),
            laterTracks: [$small],
        );

        self::assertSame($accepted, $result->isSuccess(), $result->getMessage());
    }

    public function testVideoTracksDoNotShiftTheInputAudioAlignment(): void
    {
        $input = $this->mkvMergeData(0.5);
        array_unshift($input['tracks'], ['type' => 'video', 'properties' => ['number' => 9]]);
        $this->audioProcessor->expects(self::once())->method('extractFixDelayEmbed')
            ->with(self::anything(), self::callback(static fn(array $tracks): bool => isset($tracks[0]) && $tracks[0] instanceof AudioTrack && $tracks[0]->getDelay() === 0.5), [0], self::anything())
            ->willReturn(Result::commandFailure('stopped'));
        self::assertTrue($this->process(0.5, inputMkv: $input)->isCommandFailure());
    }

    /**
     * A dry run never enters verification or installation, and a processor that embedded
     * nothing for a delayed track fails the file rather than leaving it unchanged.
     */
    public function testDryRunAndProcessorNoOpKeepTheirDisposition(): void
    {
        $this->audioProcessor->expects(self::once())->method('extractFixDelayEmbed')->willReturn(Result::noOp('no edit'));
        $this->audioProcessor->expects(self::never())->method('finalize');
        $prediction = $this->process(0.5, dryRun: true);
        self::assertTrue($prediction->isSuccess());
        self::assertTrue($prediction->getValue()->wouldChange);
        $result = $this->process(0.5);
        self::assertTrue($result->isCommandFailure());
        self::assertSame('Could not fix the audio delay', $result->getMessage());
    }

    /**
     * A delayed track embedded unpadded reads no delay, so the delay checks pass it. Its
     * length gives it away: it is no longer than the source track.
     */
    public function testAPaddedTrackThatDidNotGrowIsRejectedAsALostDelay(): void
    {
        $this->audioProcessor->method('extractFixDelayEmbed')->willReturn(Result::successWithString($this->tempFile));
        $this->audioProcessor->expects(self::never())->method('finalize');

        $result = $this->process(0.5, $this->fixedMkvMergeData(3600.0), outputMediaInfo: $this->mediainfoRecord(3000.0));

        self::assertTrue($result->isCommandFailure());
        self::assertSame("The output lost an audio track's delay\nAudio track 1: 0 s added, delay 0.5 s", $result->getMessage());
        self::assertFileExists($this->trashFile);
    }

    /** An undelayed track needs no encoder, so a codec FFmpeg cannot write does not fail the file. */
    public function testAnUndelayedTrackWithNoEncoderLeavesTheFileUnchanged(): void
    {
        $this->audioProcessor->expects(self::never())->method('extractFixDelayEmbed');

        $result = $this->process(0.0, mode: 'no-encoder');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('No audio track has a delay over 0.1 s', $result->getValue()->report?->summary);
    }

    /**
     * Each metadata source rejects its residual delays without relying on the other source's track order.
     * @param list<float> $mkvDelays
     * @param list<float> $mediaInfoDelays
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('independentResidualDelays')]
    public function testOutputDelaysAreCheckedIndependently(
        array $mkvDelays,
        array $mediaInfoDelays,
        string $expectedMessage,
    ): void {
        $output = [
            'container' => ['properties' => ['duration' => 3_600_000_000_000]],
            'tracks' => [['type' => 'video', 'properties' => []]],
        ];
        foreach ($mkvDelays as $delay) {
            $output['tracks'][] = ['type' => 'audio', 'properties' => ['minimum_timestamp' => $delay * 1_000_000_000]];
            $output['tracks'][] = ['type' => 'subtitles', 'properties' => []];
        }
        $audioTracks = [];
        foreach ($mediaInfoDelays as $index => $delay) {
            $audioTracks[] = new MediaInfoAudio(trackId: 10 + $index, delay: $delay);
        }
        $record = new MediaInfoRecord(audioTracks: $audioTracks);
        $messages = [];
        $handler = $this->createMock(ResultHandler::class);
        $handler->expects(self::atLeastOnce())->method('log')
            ->willReturnCallback(static function (Result $logged, ?string $origin = null) use (&$messages): void {
                $messages[] = $logged->getMessage();
            });
        $this->audioProcessor->method('extractFixDelayEmbed')->willReturn(Result::successWithString($this->tempFile));
        $this->audioProcessor->expects(self::never())->method('finalize');
        $original = $this->tempDir . '/original.mkv';
        file_put_contents($original, 'original video');

        $result = $this->process(0.5, $output, path: $original, outputMediaInfo: $record, resultHandler: $handler);

        self::assertTrue($result->isCommandFailure());
        self::assertContains($expectedMessage, $messages);
        self::assertSame('original video', file_get_contents($original));
        self::assertFileExists($this->trashFile);
        self::assertSame('fixed output', file_get_contents($this->trashFile));
        self::assertFileDoesNotExist($this->tempFile);
    }

    /** @return iterable<string, array{list<float>, list<float>, string}> */
    public static function independentResidualDelays(): iterable
    {
        yield 'mkvmerge first audio track' => [[0.5, 0.0], [0.0, 0.0], "The output still has an audio delay\nmkvmerge audio track 1 delay: 0.5 s"];
        yield 'mkvmerge later audio track' => [[0.0, 0.5], [0.0], "The output still has an audio delay\nmkvmerge audio track 3 delay: 0.5 s"];
        yield 'MediaInfo first audio track after video' => [[0.0], [0.5], "The output still has an audio delay\nMediaInfo audio track 0 delay: 0.5 s"];
        yield 'MediaInfo later audio track' => [[0.0, 0.0], [0.0, 0.0, 0.5], "The output still has an audio delay\nMediaInfo audio track 2 delay: 0.5 s"];
        yield 'MediaInfo audio without mkvmerge audio' => [[], [0.5], "The output still has an audio delay\nMediaInfo audio track 0 delay: 0.5 s"];
    }

    /** A video track before zero-delay audio does not prevent a verified output from being installed. */
    public function testVideoFirstOutputWithZeroDelaysFinalizes(): void
    {
        $output = $this->fixedMkvMergeData(3600.0);
        array_unshift($output['tracks'], ['type' => 'video', 'properties' => []]);
        $this->audioProcessor->method('extractFixDelayEmbed')->willReturn(Result::successWithString($this->tempFile));
        $this->audioProcessor->expects(self::once())->method('finalize')->willReturn(Result::success());

        $result = $this->process(0.5, $output);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate);
        self::assertFileDoesNotExist($this->trashFile);
    }


    /** Each early return and verified output states its resolution, effects and cause. */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $mode, string $summary): void
    {
        $failure = in_array($mode, ['probe', 'tracks', 'metadata', 'duration', 'align', 'limit', 'fix', 'noop', 'no-encoder', 'output-metadata', 'output-duration', 'mismatch', 'residual', 'install', 'trash', 'factory', 'output-probe'], true);
        $writes = in_array($mode, ['changed', 'converted', 'output-metadata', 'output-duration', 'mismatch', 'residual', 'install', 'trash', 'factory', 'output-probe'], true);
        $this->audioProcessor->method('extractFixDelayEmbed')->willReturn(match ($mode) {
            'noop' => Result::noOp('/tool/fix stopped'),
            'fix' => Result::commandFailure('/tool/fix failed'),
            default => Result::successWithString($this->tempFile),
        });
        $this->audioProcessor->expects(in_array($mode, ['changed', 'converted', 'install'], true) ? self::once() : self::never())->method('finalize')->willReturn($mode === 'install' ? Result::fileSystemFailure('/tool/install failed') : Result::success());
        $input = match ($mode) {
            'metadata' => [],
            'duration' => ['tracks' => []],
            'align' => ['container' => ['properties' => ['duration' => 3600_000_000_000]], 'tracks' => [['type' => 'audio', 'id' => 0, 'properties' => ['number' => 5]]]],
            default => null,
        };
        $output = match ($mode) {
            'output-metadata' => [], 'output-duration' => ['tracks' => []],
            'residual' => $this->mkvMergeData(0.5),
            'mismatch' => $this->fixedMkvMergeData(3000),
            default => $writes ? $this->fixedMkvMergeData(3600) : null,
        };
        $result = $this->process(
            $mode === 'limit' ? 90 : ($mode === 'no-delay' ? 0 : 1.2),
            $output,
            path: in_array($mode, ['skip', 'converted', 'dry-converted'], true) ? '/library/Movie.webm' : '/library/Movie.mkv',
            options: ['convert_to_mkv' => $mode !== 'skip'],
            inputMkv: $input,
            dryRun: in_array($mode, ['dry', 'dry-converted'], true),
            mode: $mode,
        );
        if ($failure) {
            self::assertTrue($result->isFailure());
            $report = \App\Tasks\Batch\Results\FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString('/tool', $report->summary);
            self::assertStringNotContainsString($this->tempDir, $report->summary);
            if (in_array($mode, ['probe', 'tracks', 'align', 'limit', 'fix', 'noop', 'no-encoder', 'output-metadata', 'output-duration', 'mismatch', 'residual', 'install', 'trash', 'factory', 'output-probe'], true)) {
                self::assertNotEmpty($report->details);
            }
            return;
        }
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(
            [$mode === 'skip', in_array($mode, ['changed', 'converted'], true), in_array($mode, ['dry', 'dry-converted'], true), false],
            [$outcome->isSkipped(), $outcome->changed, $outcome->wouldChange, $outcome->matched],
        );
        self::assertSame($summary, $outcome->report?->summary);
        self::assertSame([], array_filter($outcome->report->details, static fn($detail): bool => $detail->kind === 'tags'));
        if (in_array($mode, ['converted', 'dry-converted'], true)) {
            self::assertSame($mode === 'converted' ? 'Removed a 1.2 s audio delay' : 'Would remove a 1.2 s audio delay', $outcome->report->details[0]->text);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function reportCases(): iterable
    {
        foreach ([
            'empty' => 'No audio track', 'no-delay' => 'No audio track has a delay over 0.1 s',
            'encoder' => NameMark::fromStars('Track 1 is AAC, and *Audio Encoders to Skip* lists its encoder dca'), 'noop' => 'Could not fix the audio delay',
            'no-encoder' => 'FFmpeg has no encoder for a delayed track',
            'changed' => 'Removed a 1.2 s audio delay', 'dry' => 'Would remove a 1.2 s audio delay',
            'converted' => 'Fixed the audio delay and converted to MKV', 'dry-converted' => 'Would fix the audio delay and convert to MKV',
            'skip' => NameMark::fromStars('The fixed audio is embedded with mkvmerge, which writes MKV. Turn on *Convert Video to MKV* for this video'),
            'probe' => 'Could not read the MediaInfo', 'tracks' => 'Could not read the audio tracks',
            'metadata' => 'Could not read the source tracks', 'duration' => 'Could not read the original duration',
            'align' => 'Could not align the audio tracks', 'limit' => 'The audio delay is over the limit',
            'fix' => 'Could not fix the audio delay', 'output-metadata' => 'Could not read the output tracks',
            'output-duration' => 'Could not read the output duration', 'mismatch' => "The fixed file's duration differs from the original",
            'residual' => 'The output still has an audio delay', 'install' => 'Could not install the fixed file',
            'trash' => 'Could not prepare the trash folder', 'factory' => 'Could not read the output file', 'output-probe' => 'Could not read the output file',
        ] as $mode => $summary) {
            yield $mode => [$mode, $summary];
        }
    }

}
