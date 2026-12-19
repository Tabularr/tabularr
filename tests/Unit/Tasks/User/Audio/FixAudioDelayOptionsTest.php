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
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Audio\FixAudioDelay;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Four judgment calls were literals in `processItem()`: the delay worth fixing, the
 * delay too large to believe, the encoders not worth re-encoding, and how far the
 * output's duration may drift. Editing the class was the only way to move any of them.
 *
 * Nothing here reaches a file. The task's own dry-run gate sits above the work, and
 * the one test that goes past it (the duration tolerance, which is checked on the
 * output) stubs the processor that would produce that output.
 */
final class FixAudioDelayOptionsTest extends TestCase
{
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    use CreatesTemporaryDirectories;

    /** @var AudioProcessor&Stub */
    private AudioProcessor $audioProcessor;

    /**
 * Rejecting an output moves it to trash for inspection, which is a real `rename()`.
 * These two paths are therefore real, and live in a temp directory of their own.
 */
    private string $tempDir;
    private string $tempFile;
    private string $trashFile;

    protected function setUp(): void
    {
        $this->audioProcessor = self::createStub(AudioProcessor::class);

        $this->tempDir = $this->createTemporaryDirectory('fix-audio-delay-options');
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
 * mkvmerge metadata for one audio track carrying $delaySeconds, in a container of
 * $durationSeconds. mkvmerge reports both in nanoseconds.
 *
 * @return array<string, mixed>
 */
    private function mkvMergeData(float $delaySeconds, float $durationSeconds = 3600.0): array
    {
        return [
            'container' => ['properties' => ['duration' => $durationSeconds * 1_000_000_000]],
            'tracks'    => [[
                'type'       => 'audio',
                'id'         => 0,
                'properties' => ['number' => 1, 'minimum_timestamp' => $delaySeconds * 1_000_000_000],
            ]],
        ];
    }

    /**
 * MediaInfo's view of the same track. Its delay stays 0 so the task reads the
 * delay from mkvmerge alone. The two disagreeing is its own failure case, and not
 * what these tests are about.
 */
    /** One audio track of $length seconds; the padded output is longer by the delay. */
    private function mediainfoRecord(float $length = 3000.0): MediaInfoRecord
    {
        return new MediaInfoRecord(audioTracks: [new MediaInfoAudio(trackId: 1, delay: 0.0, duration: $length)]);
    }

    /**
 * @param array<string, mixed> $options
 * @param array<string, mixed>|null $outputMkvMergeData Metadata for the fixed file; null stops the run at the dry-run gate.
 * @return Result<ProcessOutcome>
 */
    private function process(
        array $options,
        float $delaySeconds,
        string $encoder = 'aac',
        ?array $outputMkvMergeData = null,
    ): Result {
        $taskRunFile = new TaskRunFile('/library/Show/S01E01.mkv');

        $mkvMergeProvider = self::createStub(MkvMergeProvider::class);
        $mediainfoService = self::createStub(MediaInfoService::class);

        if ($outputMkvMergeData === null) {
            $mkvMergeProvider->method('getMetadataResult')->willReturn(Result::successWithArray($this->mkvMergeData($delaySeconds)));
            $mediainfoService->method('getMediaInfoWithInMemoryFallback')
                ->willReturn(Result::successWithObject($this->mediainfoRecord(), 'ok'));
        } else {
            // First call describes the input, the second the fixed output.
            $mkvMergeProvider->method('getMetadataResult')->willReturnOnConsecutiveCalls(
                Result::successWithArray($this->mkvMergeData($delaySeconds)),
                Result::successWithArray($outputMkvMergeData),
            );
            $mediainfoService->method('getMediaInfoWithInMemoryFallback')
                ->willReturn(Result::successWithObject($this->mediainfoRecord(), 'ok'));
            // The verification re-reads the output through the in-memory path.
            $mediainfoService->method('getMediaInfoForPathInMemory')
                ->willReturn(Result::successWithObject($this->mediainfoRecord(3000.0 + $delaySeconds), 'ok'));
            // Stand in for what the audio processor would have produced, so a rejection
            // has something real to move to trash.
            file_put_contents($this->tempFile, 'fixed output');
        }

        $audioTrackProvider = self::createStub(AudioTrackProvider::class);
        $audioTrackProvider->method('getTracks')
            ->willReturn(Result::successWithArray([$this->audioTrack($encoder)], 'ok'));

        $trashPathProvider = self::createStub(TrashPathProvider::class);
        $trashPathProvider->method('getTrashVariantFile')->willReturn(Result::successWithString($this->trashFile));

        $taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        $taskRunFileFactory->method('createTaskRunFile')->willReturn(new TaskRunFile($this->tempFile));

        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        // Dry run only when we are not exercising the output check, which sits below it.
        $masterOptions->method('isDryRun')->willReturn($outputMkvMergeData === null);

        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        $task = new FixAudioDelay(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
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

        return $task->processItem($taskRunFile);
    }

    /**
 * The dry-run gate, reached only once the task has decided the file needs fixing.
 *
 * @param Result<ProcessOutcome> $result
 */
    private function assertWouldFix(Result $result, string $message): void
    {
        self::assertTrue($result->isSuccess(), $message);
        self::assertTrue($result->getValue()->wouldChange, $message);
    }

    // delay_threshold_seconds

    /** The query keeps the audio delays from *Minimum Delay to Fix* less the half-millisecond margin. */
    public function testTheTaskFindsItsFilesWithAQueryFromTheDelayThreshold(): void
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with());
        $runOptions = new TaskRunOptions();
        $runOptions->initialize(['delay_threshold_seconds' => 0.5]);
        $task = new FixAudioDelay(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            self::createStub(MkvMergeProvider::class),
            self::createStub(MediaInfoService::class),
            self::createStub(AudioTrackProvider::class),
            $this->audioProcessor,
            self::createStub(TrashPathProvider::class),
            self::createStub(TaskRunFileFactory::class),
            $runOptions,
            $this->temporaryTransfer(FileTransferFactory::sameDevice()),
            LiveFileQueryFactory::create(),
            self::createStub(MkvMergeProcessor::class),
            self::createStub(FfprobeClient::class),
        );
        $query = $task->getSearchQuery();

        self::assertSame(SearchMode::QUERY, $task->getDefaultSearchMode());
        self::assertNotNull($query);
        self::assertStringContainsString('FROM mediainfo_audio_tracks', $query->sql);
        self::assertEqualsWithDelta(0.4995, array_values($query->bindings)[0][0], 1e-9);
    }

    public function testTheDefaultIgnoresADelayUnderATenthOfASecondAndFixesOneOverIt(): void
    {
        self::assertStringContainsString(
            'No audio track has a delay',
            $this->process([], 0.05)->getMessage(),
            '50ms is under the shipped 0.1s threshold',
        );
        $this->assertWouldFix($this->process([], 0.5), '500ms is over the shipped threshold');
    }

    public function testRaisingTheDelayThresholdLeavesADelayTheDefaultWouldFix(): void
    {
        self::assertStringContainsString(
            'No audio track has a delay',
            $this->process(['delay_threshold_seconds' => 1.0], 0.5)->getMessage(),
            'a 500ms delay must be ignored once the threshold is above it',
        );
    }

    public function testLoweringTheDelayThresholdCatchesADelayTheDefaultIgnores(): void
    {
        $this->assertWouldFix(
            $this->process(['delay_threshold_seconds' => 0.01], 0.05),
            'a 50ms delay must be fixed once the threshold is below it',
        );
    }

    // max_delay_seconds

    public function testTheDefaultRefusesADelayOverAMinute(): void
    {
        $result = $this->process([], 90.0);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('limit: 60 s', $result->getMessage());
    }

    public function testRaisingTheMaximumAcceptsADelayTheDefaultRefuses(): void
    {
        $this->assertWouldFix(
            $this->process(['max_delay_seconds' => 120], 90.0),
            'a 90s delay must be accepted once the ceiling is above it',
        );
    }

    public function testLoweringTheMaximumRefusesADelayTheDefaultAccepts(): void
    {
        $result = $this->process(['max_delay_seconds' => 2], 5.0);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('limit: 2 s', $result->getMessage());
    }

    // skip_encoders

    public function testTheDefaultSkipsDtsAndTrueHdButNotAac(): void
    {
        foreach (['dca', 'truehd'] as $encoder) {
            $result = $this->process([], 0.5, $encoder);
            self::assertTrue(($result->isSuccess() && !$result->getValue()->hasEffect()), $encoder . ' must be skipped');
            self::assertStringContainsString(NameMark::fromStars('*Audio Encoders to Skip* lists its encoder'), $result->getMessage(), $encoder . ' must be skipped');
        }

        $this->assertWouldFix($this->process([], 0.5, 'aac'), 'aac must not be skipped');
    }

    public function testTheSkipEncodersOptionReplacesTheShippedList(): void
    {
        // Naming a different codec un-skips DTS and skips AAC instead.
        $this->assertWouldFix(
            $this->process(['skip_encoders' => ['flac']], 0.5, 'dca'),
            'dca must be fixed once it is off the skip list',
        );

        $result = $this->process(['skip_encoders' => ['aac']], 0.5, 'aac');
        self::assertTrue(($result->isSuccess() && !$result->getValue()->hasEffect()));
        self::assertStringContainsString(NameMark::fromStars('*Audio Encoders to Skip* lists its encoder'), $result->getMessage());
    }

    /**
 * Encoder names are lowercase everywhere in the codec map, so a user typing "DCA"
 * would otherwise silently skip nothing and the run would look clean while
 * re-encoding exactly what they asked it not to.
 */
    public function testTheSkipEncodersOptionIsCaseInsensitive(): void
    {
        $result = $this->process(['skip_encoders' => ['DCA', 'TrueHD']], 0.5, 'truehd');

        self::assertTrue(($result->isSuccess() && !$result->getValue()->hasEffect()));
        self::assertStringContainsString(NameMark::fromStars('*Audio Encoders to Skip* lists its encoder'), $result->getMessage());
    }

    /** An empty list is not "skip nothing". Clearing the box falls back to the default. */
    public function testAnEmptySkipListFallsBackToTheShippedOne(): void
    {
        $result = $this->process(['skip_encoders' => []], 0.5, 'dca');

        self::assertTrue(($result->isSuccess() && !$result->getValue()->hasEffect()));
        self::assertStringContainsString(NameMark::fromStars('*Audio Encoders to Skip* lists its encoder'), $result->getMessage());
    }

    // duration_tolerance_seconds

    /**
 * @param array<string, mixed> $options
 * @return Result<ProcessOutcome>
 */
    private function verifyOutputOfDuration(array $options, float $outputDuration): Result
    {
        $this->audioProcessor->method('extractFixDelayEmbed')->willReturn(Result::success());
        $this->audioProcessor->method('finalize')->willReturn(Result::success());

        // A 0.5s delay is being removed, and the input container runs 3600s.
        return $this->process(
            $options,
            0.5,
            'aac',
            outputMkvMergeData: [
                'container' => ['properties' => ['duration' => $outputDuration * 1_000_000_000]],
                'tracks'    => [[
                    'type'       => 'audio',
                    'id'         => 0,
                    'properties' => ['number' => 1],
                ]],
            ],
        );
    }

    public function testTheDefaultToleranceAcceptsASecondOfDriftPlusTheDelayRemoved(): void
    {
        // 3600 - 3598.8 = 1.2s of drift, inside the shipped 1s + the 0.5s delay.
        $result = $this->verifyOutputOfDuration([], 3598.8);

        self::assertTrue($result->isSuccess(), 'drift within tolerance must be accepted');
    }

    public function testTheDefaultToleranceRejectsDriftBeyondIt(): void
    {
        // 5s of drift is well past 1s + 0.5s.
        $result = $this->verifyOutputOfDuration([], 3595.0);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString("The fixed file's duration differs from the original", $result->getMessage());
    }

    public function testRaisingTheToleranceAcceptsDriftTheDefaultRejects(): void
    {
        $result = $this->verifyOutputOfDuration(['duration_tolerance_seconds' => 10], 3595.0);

        self::assertTrue($result->isSuccess(), '5s of drift must be accepted once the tolerance is above it');
    }

    // fallback_audio_bitrate

    /**
     * @param array<string, mixed> $options
     * @return list<string> The fallback each fix was handed.
     */
    private function fallbacksUsed(array $options): array
    {
        $used = [];
        $this->audioProcessor->method('extractFixDelayEmbed')->willReturnCallback(
            function (TaskRunFile $item, array $tracks, array $trackIds, string $fallback = AudioProcessor::DEFAULT_FALLBACK_BITRATE) use (&$used): Result {
                $used[] = $fallback;
                return Result::success();
            },
        );
        $this->audioProcessor->method('finalize')->willReturn(Result::success());
        self::assertTrue($this->process($options, 0.5, 'aac', outputMkvMergeData: [
            'container' => ['properties' => ['duration' => 3599.5 * 1_000_000_000]],
            'tracks'    => [['type' => 'audio', 'id' => 0, 'properties' => ['number' => 1]]],
        ])->isSuccess());



        return $used;
    }

    public function testTheFallbackBitrateDefaultsTo128k(): void
    {
        self::assertSame(['128k'], $this->fallbacksUsed([]));
    }

    public function testTheFallbackBitrateOptionReachesTheAudioProcessor(): void
    {
        self::assertSame(['256k'], $this->fallbacksUsed(['fallback_audio_bitrate' => '256k']));
    }

    public function testABlankFallbackBitrateKeepsTheDefault(): void
    {
        self::assertSame(['128k'], $this->fallbacksUsed(['fallback_audio_bitrate' => '  ']));
    }
}
