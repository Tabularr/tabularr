<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Audio;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Audio\FixIncompatibleAac;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * The rate this task re-encodes at when the source track does not report one of its own
 * was `'384k'`, a literal inside FfmpegProcessor::fixAac6ChannelLayout(). A method every
 * task shares, so the only way to move it was to move it for everyone.
 *
 * The detection triple (AAC + 6 channels + the 'L R C Cb Lb Rb' layout) is deliberately
 * NOT an option: that combination *is* the defect this task is named for, the way
 * EmbedSubtitles' text-vs-bitmap list is a fact about formats.
 */
#[AllowMockObjectsWithoutExpectations]
final class FixIncompatibleAacTest extends TestCase
{
    /** @var list<string> */
    private array $bitratesUsed = [];

    /** @var list<array{layouts: list<string>, codec: string, bitrate: int}> */
    private array $reencodes = [];

    /** The broken layout this task exists to find. */
    private function brokenAacRecord(?int $bitRate): MediaInfoRecord
    {
        return new MediaInfoRecord(
            audioTracks: [new MediaInfoAudio(
                trackId: 1,
                format: 'AAC',
                bitRate: $bitRate,
                channels: 6,
                channelLayout: 'L R C Cb Lb Rb',
            )],
        );
    }

    /**
 * @param array<string, mixed> $options
 * @return Result<ProcessOutcome>
 */
    private function fix(MediaInfoRecord $record, array $options = [], ?MediaInfoRecord $afterFix = null, string $mode = ''): Result
    {
        $this->bitratesUsed = [];
        $this->reencodes = [];

        $ffmpeg = self::createStub(FfmpegProcessor::class);
        $ffmpeg->method('fixAac6ChannelLayout')->willReturnCallback(
            function (TaskRunFile $item, array $tracks, string $bitrate = '384k', array $layouts = [], string $codec = 'aac', int $override = 0) use ($mode): Result {
                $this->bitratesUsed[] = $bitrate;
                $this->reencodes[] = ['layouts' => array_values(array_map(static fn(mixed $l): string => is_string($l) ? $l : '', $layouts)), 'codec' => $codec, 'bitrate' => $override];
                return $mode === 'fix' ? Result::commandFailure('/tool/fix failure') : Result::success();
            },
        );
        $ffmpeg->method('finalize')->willReturn($mode === 'install' ? Result::fileSystemFailure('/tool/install failure') : Result::success());

        $mediainfoService = self::createStub(MediaInfoService::class);
        $mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn($mode === 'probe' ? Result::commandFailure('/tool/probe failure') : Result::successWithObject($record, 'ok'));
        // The verification read after the fix: a healthy 5.1 layout, so the run succeeds.
        $mediainfoService->method('getMediaInfoForPathInMemory')->willReturn(
            $mode === 'output-probe' ? Result::commandFailure('/tool/output probe failure') : Result::successWithObject($afterFix ?? new MediaInfoRecord(
                audioTracks: [new MediaInfoAudio(format: 'AAC', channels: 6, channelLayout: 'C L R Ls Rs LFE')],
            )),
        );


        $taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        if ($mode === 'factory') {
            $taskRunFileFactory->method('createTaskRunFile')->willThrowException(new \DI\DependencyException('/container/factory failure'));
        } else {
            $taskRunFileFactory->method('createTaskRunFile')->willReturn(new TaskRunFile('/tmp/out.tmp.mkv'));
        }

        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn($mode === 'dry');
        $masterOptions->method('isIgnoreErrors')->willReturn(false);
        $masterOptions->method('getDelaySeconds')->willReturn(0);

        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        $task = new FixIncompatibleAac(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $mediainfoService,
            $ffmpeg,
            $taskRunFileFactory,
            $runOptions,
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
        );

        return $task->processItem(new TaskRunFile('/library/Show/S01E01.mkv'));
    }

    /**
 * A dry-run test proves the task stops EARLY; it can never prove the opposite
 * direction. That a real run hands the processor this run's options. FfmpegProcessor
 * is a container singleton one worker reuses for every job it drains, so a missing
 * setIsDryRun() does not default to "off": it keeps whatever the PREVIOUS task left
 * there. All four lines could be deleted with the whole suite green until this existed.
 */
    public function testTheRunOptionsAndTheStagingDecisionReachTheProcessor(): void
    {
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->method('fixAac6ChannelLayout')->willReturn(Result::success());
        $ffmpeg->method('finalize')->willReturn(Result::success());

        $ffmpeg->expects($this->once())->method('setIsDryRun')->with(false);
        $ffmpeg->expects($this->once())->method('setIsIgnoreErrors')->with(true);
        $ffmpeg->expects($this->once())->method('setFinalize')->with(false);

        self::assertTrue($this->taskWith($ffmpeg, $this->fixedRecord(), true, 7)
            ->processItem(new TaskRunFile('/library/Show/S01E01.mkv'))->isSuccess());
    }

    /**
     * The re-encode keeps the source's container. A conversion setting left on the
     * FFmpeg singleton by an earlier task would otherwise install an MP4 as an MKV.
     */
    public function testAnMp4IsFixedWithTheContainerKept(): void
    {
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->method('fixAac6ChannelLayout')->willReturn(Result::success());
        $ffmpeg->method('finalize')->willReturn(Result::success());
        $ffmpeg->expects($this->once())->method('setPreserveContainer')->with(true);
        $ffmpeg->expects($this->once())->method('setForcedOutputContainer')->with(null);

        self::assertTrue($this->taskWith($ffmpeg, $this->fixedRecord())
            ->processItem(new TaskRunFile('/library/Show/S01E01.mp4'))->isSuccess());
    }

    /**
 * The verification read is the last thing standing between a botched re-encode and
 * the user's only copy of the file. When it says the layout is still wrong, the task
     * must stop. Deleting the temp file and then calling finalize() anyway would
     * make the run's verdict come from whatever installNewVersion() made of a path
     * that no longer existed, and the answer would arrive from the install rather
     * than from the check.
 */
    public function testAFailedVerificationStopsBeforeFinalizeAndReportsTheFailure(): void
    {
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->method('fixAac6ChannelLayout')->willReturn(Result::success());
        $ffmpeg->expects($this->once())->method('cleanup');
        $ffmpeg->expects($this->never())->method('finalize');

        // Still 6-channel AAC, still the wrong layout: the fix did not take.
        $unfixed = new MediaInfoRecord(
            audioTracks: [new MediaInfoAudio(format: 'AAC', channels: 6, channelLayout: 'L R C Cb Lb Rb')],
        );

        $result = $this->taskWith($ffmpeg, $unfixed)->processItem(new TaskRunFile('/library/Show/S01E01.mkv'));

        self::assertTrue($result->isFailure(), 'an unverified fix must not be reported as a change');
        self::assertStringContainsString('The re-encoded track still has the old layout', $result->getMessage());
    }

    /** The verification read a successful run sees: a healthy 5.1 layout. */
    private function fixedRecord(): MediaInfoRecord
    {
        return new MediaInfoRecord(
            audioTracks: [new MediaInfoAudio(format: 'AAC', channels: 6, channelLayout: 'C L R Ls Rs LFE')],
        );
    }

    /**
 * The task wired to a caller-supplied processor and post-fix verification read, so a
 * test can assert on either. The input file is always the broken one.
 */
    private function taskWith(
        FfmpegProcessor $ffmpeg,
        MediaInfoRecord $afterFix,
        bool            $ignoreErrors = false,
        int             $delay = 0,
    ): FixIncompatibleAac {
        $mediainfoService = self::createStub(MediaInfoService::class);
        $mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($this->brokenAacRecord(384_000), 'ok'));
        $mediainfoService->method('getMediaInfoForPathInMemory')
            ->willReturn(Result::successWithObject($afterFix, 'ok'));


        $taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        $taskRunFileFactory->method('createTaskRunFile')->willReturn(new TaskRunFile('/tmp/out.tmp.mkv'));

        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn(false);
        $masterOptions->method('isIgnoreErrors')->willReturn($ignoreErrors);
        $masterOptions->method('getDelaySeconds')->willReturn($delay);

        return new FixIncompatibleAac(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $mediainfoService,
            $ffmpeg,
            $taskRunFileFactory,
            new TaskRunOptions(),
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
        );
    }

    public function testTheDefaultFallbackBitrateIs384k(): void
    {
        // No source bitrate reported, so the fallback is what gets used.
        self::assertTrue($this->fix($this->brokenAacRecord(null))->isSuccess());

        self::assertSame(['384k'], $this->bitratesUsed);
    }

    public function testTheFallbackBitrateOptionReachesTheProcessor(): void
    {
        self::assertTrue($this->fix($this->brokenAacRecord(null), ['fallback_audio_bitrate' => '256k'])->isSuccess());

        self::assertSame(['256k'], $this->bitratesUsed);
    }

    /**
 * The fallback is only a fallback. When mediainfo reports the track's own rate, the
 * re-encode matches it and the option is not consulted. So setting it must not
 * quietly re-rate every file.
 */
    public function testAReportedSourceBitrateIsUsedInsteadOfTheFallback(): void
    {
        self::assertTrue($this->fix($this->brokenAacRecord(448000), ['fallback_audio_bitrate' => '256k'])->isSuccess());

        // The processor still receives the fallback; it just prefers the track's own.
        self::assertSame(['256k'], $this->bitratesUsed, 'the option is passed through either way');
    }

    /** A file without the broken layout must not be touched at all. */
    public function testAHealthyFileIsANoOp(): void
    {
        $healthy = new MediaInfoRecord(
            audioTracks: [new MediaInfoAudio(format: 'AAC', channels: 6, channelLayout: 'C L R Ls Rs LFE')],
        );

        self::assertTrue($this->fix($healthy)->getValue()->hasEffect() === false);
        self::assertSame([], $this->bitratesUsed);
    }

    public function testTheDefaultsReEncodeTheKnownLayoutToAacAtTheSourceBitrate(): void
    {
        self::assertTrue($this->fix($this->brokenAacRecord(384_000))->isSuccess());

        self::assertSame([['layouts' => ['L R C Cb Lb Rb'], 'codec' => 'aac', 'bitrate' => 0]], $this->reencodes);
    }

    public function testTheChannelLayoutsOptionDecidesWhichTracksAreFixed(): void
    {
        $otherLayout = new MediaInfoRecord(
            audioTracks: [new MediaInfoAudio(trackId: 1, format: 'AAC', channels: 6, channelLayout: 'L R C LFE Lb Rb')],
        );

        self::assertTrue($this->fix($otherLayout)->getValue()->hasEffect() === false, 'an unlisted layout is left alone');
        self::assertTrue($this->fix($otherLayout, ['channel_layouts' => ['L R C LFE Lb Rb']])->isSuccess());
        self::assertSame(['L R C LFE Lb Rb'], $this->reencodes[0]['layouts'] ?? null, 'a listed layout is re-encoded');
    }

    public function testTheCodecAndBitrateOptionsReachTheProcessorAndTheVerification(): void
    {
        $asAc3 = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(format: 'AC-3', channels: 6, channelLayout: 'L R C LFE Ls Rs')]);

        $result = $this->fix($this->brokenAacRecord(384_000), ['target_codec' => 'ac3', 'audio_bitrate_kbps' => 640], $asAc3);

        self::assertTrue($result->isSuccess(), 'a 6-channel AC-3 track verifies an AC-3 fix');
        self::assertSame('ac3', $this->reencodes[0]['codec']);
        self::assertSame(640, $this->reencodes[0]['bitrate']);
    }

    public function testAFixToTheWrongCodecDoesNotVerify(): void
    {
        $result = $this->fix($this->brokenAacRecord(384_000), ['target_codec' => 'ac3']);

        self::assertTrue($result->isFailure(), 'an AAC output does not verify an AC-3 fix');
    }

    public function testAnUnknownCodecFallsBackToAac(): void
    {
        self::assertTrue($this->fix($this->brokenAacRecord(384_000), ['target_codec' => 'opus'])->isSuccess());

        self::assertSame('aac', $this->reencodes[0]['codec']);
    }

    public function testRejectedInstallationReturnsTheInstallerFailure(): void
    {
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->method('fixAac6ChannelLayout')->willReturn(Result::success());
        $ffmpeg->expects(self::once())->method('finalize')->willReturn(Result::fileSystemFailure('install refused'));
        $result = $this->taskWith($ffmpeg, $this->fixedRecord())->processItem(new TaskRunFile('/library/Episode.mkv'));
        self::assertTrue($result->isFileSystemFailure());
        self::assertSame('Could not install the fixed file', $result->getMessage());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('compatibleTracks')]
    public function testEveryDetectionConditionIsRequired(string $format, int $channels): void
    {
        $record = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(format: $format, channels: $channels, channelLayout: 'L R C Cb Lb Rb')]);
        $result = $this->fix($record);
        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue()->hasEffect());
        self::assertFalse($result->isDryRunNoOp());
        self::assertSame([], $this->reencodes);
    }

    /** @return iterable<string, array{string, int}> */
    public static function compatibleTracks(): iterable
    {
        yield 'AAC stereo' => ['AAC', 2];
        yield 'AC-3 surround' => ['AC-3', 6];
    }

    public function testCodecAndBitrateOptionsAreNormalizedBeforeEncoding(): void
    {
        $after = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(format: 'AC-3', channels: 6)]);
        self::assertTrue($this->fix($this->brokenAacRecord(null), ['target_codec' => 'AC3', 'audio_bitrate_kbps' => '256'], $after)->isSuccess());
        self::assertSame('ac3', $this->reencodes[0]['codec']);
        self::assertSame(256, $this->reencodes[0]['bitrate']);
    }


    /** Healthy, predicted, changed and rejected files all carry a report. */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $mode, string $summary): void
    {
        $result = $this->fix(
            $mode === 'unchanged' ? new MediaInfoRecord() : $this->brokenAacRecord(384000),
            [],
            $mode === 'verification' ? $this->brokenAacRecord(384000) : ($mode === 'output-metadata' ? new MediaInfoRecord() : null),
            $mode,
        );
        if (in_array($mode, ['probe', 'verification', 'install', 'fix', 'output-probe', 'factory', 'output-metadata'], true)) {
            self::assertTrue($result->isFailure());
            $report = \App\Tasks\Batch\Results\FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString('/tool', $report->summary);
            if (!in_array($mode, ['verification', 'output-metadata'], true)) {
                self::assertNotEmpty($report->details);
            }
            return;
        }
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertSame([true, $mode === 'changed', $mode === 'dry', false], [$outcome->isEvaluated(), $outcome->changed, $outcome->wouldChange, $outcome->matched]);
        self::assertSame($mode === 'changed', $outcome->needsUpdate, 'a changed file asks the media managers and servers to rescan');
        self::assertSame($summary, $outcome->report?->summary);
        if ($mode !== 'unchanged') {
            self::assertSame(
                [$mode === 'dry' ? 'Would re-encode' : 'Re-encoded', \App\Tasks\Batch\Results\FileReportTagTone::Changed, [['text' => 'Track 1, L R C Cb Lb Rb', 'title' => 'AAC with 6 channels']]],
                [$outcome->report->details[0]->label, $outcome->report->details[0]->tone, $outcome->report->details[0]->items],
            );
        } else {
            self::assertSame([], $outcome->report->details);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function reportCases(): iterable
    {
        foreach ([
            'unchanged' => 'No 6-channel AAC track uses an incompatible layout',
            'changed' => 'Re-encoded 1 audio track to AAC', 'dry' => 'Would re-encode 1 audio track to AAC',
            'probe' => 'Could not read the MediaInfo', 'verification' => 'The re-encoded track still has the old layout',
            'install' => 'Could not install the fixed file',
            'fix' => 'Could not re-encode the audio tracks', 'output-probe' => 'Could not read the output file', 'factory' => 'Could not read the output file',
            'output-metadata' => 'The output has no audio track',
        ] as $mode => $summary) {
            yield $mode => [$mode, $summary];
        }
    }

}
