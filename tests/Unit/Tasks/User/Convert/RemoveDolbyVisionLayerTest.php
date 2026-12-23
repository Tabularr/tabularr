<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Convert;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStops;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaProcessing\DolbyVision\DolbyVisionRewriter;
use App\MediaProcessing\DolbyVision\RewrittenVideo;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\User\Convert\RemoveDolbyVisionLayer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Tasks\LiveFileQueryFactory;

#[AllowMockObjectsWithoutExpectations]
final class RemoveDolbyVisionLayerTest extends DolbyVisionTaskHarness
{
    private const string OUTPUT = '/library/Film (2021)/.tmp/Film (2021).1a2b3c4d.mkv';

    /** @return iterable<string, array{MediaInfoVideo, string}> */
    public static function refusals(): iterable
    {
        yield 'profile 5, with no picture of its own' => [
            self::video('HEVC', 'Dolby Vision', 'dvhe.05', 'BL+RPU', null),
            'Dolby Vision profile 5 has no HDR10, HLG, or SDR picture under it, so its colors are wrong without the Dolby Vision data',
        ];
        yield 'AV1 profile 10.0, with no picture of its own' => [
            self::video('AV1', 'Dolby Vision', 'dav1.10', 'BL+RPU', null),
            'Dolby Vision profile 10.0 has no HDR10, HLG, or SDR picture under it, so its colors are wrong without the Dolby Vision data',
        ];
        yield 'H.264 profile 9' => [
            self::video('AVC', 'Dolby Vision', 'dvav.09', 'BL+RPU', 'SDR'),
            'Tabularr removes Dolby Vision only from HEVC and AV1 video, and this video is AVC',
        ];
        yield 'no Dolby Vision' => [self::video('HEVC', 'SMPTE ST 2086', null, null, 'HDR10'), 'No video track has Dolby Vision'];
    }

    #[DataProvider('refusals')]
    public function testAFileItCannotHelpIsLeftAsItIsWithItsReason(MediaInfoVideo $video, string $reason): void
    {
        $outcome = $this->outcome($video, null);

        self::assertSame([$reason, []], [$outcome->report?->summary, $this->installed]);
    }

    public function testADryRunNamesTheProfileAndThePictureItKeeps(): void
    {
        $outcome = $this->outcome(self::video('HEVC', 'Dolby Vision', 'dvhe.08', 'BL+RPU', 'HLG', transfer: 'HLG'), null, dryRun: true);

        self::assertSame('Would remove Dolby Vision profile 8.4 and keep the HLG picture', $outcome->report?->summary);
    }

    public function testProfile81IsInstalledAtOnce(): void
    {
        $outcome = $this->outcome(self::profile81(), self::video('HEVC', 'SMPTE ST 2086', null, null, 'HDR10'), removed: self::removed());

        self::assertSame(
            [null, 'Removed Dolby Vision profile 8.1 and kept the HDR10 picture', [self::OUTPUT]],
            [$outcome->reviewReason, $outcome->report?->summary, $this->installed],
        );
    }

    /** Wait When Unsure is the task's own Finished Output, and a profile 7 enhancement layer is what it is unsure of. */
    public function testProfile7WaitsBecauseItsEnhancementLayerIsDropped(): void
    {
        $outcome = $this->outcome(self::profile7(), self::video('HEVC', 'SMPTE ST 2086', null, null, 'HDR10'), removed: self::removed());

        self::assertSame(
            NameMark::fromStars('*Finished Output* is *Wait When Unsure*, and the file had a profile 7 enhancement layer, which the removal dropped with any picture detail it held, so the new file waits in *Staged Files*.'),
            $outcome->reviewReason,
        );
    }

    public function testAnFfmpegWithoutTheAv1FilterLeavesAnAv1FileWithTheReason(): void
    {
        $av1 = self::video('AV1', 'Dolby Vision / SMPTE ST 2086', 'dav1.10 / ', 'BL+RPU / ', 'HDR10 / HDR10');

        $outcome = $this->outcome($av1, null, removed: Result::dependencyFailure(DolbyVisionRewriter::NO_DOVI_RPU_FILTER));

        self::assertSame(['This FFmpeg cannot remove Dolby Vision from AV1 video. FFmpeg 7.1 and later can', []], [$outcome->report?->summary, $this->installed]);
    }

    /** Ubuntu 24.04's FFmpeg 6.1.1 has no `dovi_rpu` filter, so a dry run there says it would leave an AV1 file. */
    public function testADryRunWithoutTheAv1FilterSaysItWouldLeaveTheFile(): void
    {
        $av1 = self::video('AV1', 'Dolby Vision / SMPTE ST 2086', 'dav1.10 / ', 'BL+RPU / ', 'HDR10 / HDR10');

        $outcome = $this->outcome($av1, null, dryRun: true, av1Filter: false);

        self::assertSame('This FFmpeg cannot remove Dolby Vision from AV1 video. FFmpeg 7.1 and later can', $outcome->report?->summary);
    }

    public function testACopyStillReadAsDolbyVisionIsRefused(): void
    {
        $result = $this->runTask(self::profile81(), self::profile81(), removed: self::removed());

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('MediaInfo still reads Dolby Vision in it', $result->getMessage());
        self::assertSame([], $this->installed);
    }

    public function testACopyWhosePictureChangedItsTransferIsRefused(): void
    {
        $result = $this->runTask(self::profile81(), self::video('HEVC', null, transfer: 'BT.709'), removed: self::removed());

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('its video is HEVC with BT.709 transfer, where the original is HEVC with PQ transfer', $result->getMessage());
    }

    /** The check of the output reads the file with MediaInfo, and a time limit that ends the read says nothing of the output. */
    public function testATimeLimitThatEndedTheCheckOfTheOutputIsTheFilesStop(): void
    {
        $this->unread = Result::commandFailure('Not started')->withFailureReason(RunStop::TimeLimit);
        $stopped = $this->runTask(self::profile81(), null, removed: self::removed());
        $this->unread = null;
        $unread = $this->runTask(self::profile81(), null, removed: self::removed());

        self::assertSame(RunStop::TimeLimit, WorkStops::in($stopped));
        self::assertTrue($unread->isFailure());
        self::assertNull(WorkStops::in($unread));
        self::assertStringEndsWith('MediaInfo could not read it', $unread->getMessage());
        self::assertSame([], $this->installed);
    }

    /** @return Result<RewrittenVideo> */
    private static function removed(): Result
    {
        return Result::successWithObject(new RewrittenVideo(self::OUTPUT, null));
    }

    /** @param Result<RewrittenVideo>|null $removed */
    private function outcome(MediaInfoVideo $before, ?MediaInfoVideo $after, bool $dryRun = false, ?Result $removed = null, bool $av1Filter = true): ProcessOutcome
    {
        $result = $this->runTask($before, $after, $dryRun, $removed, $av1Filter);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /**
     * @param Result<RewrittenVideo>|null $removed
     * @return Result<ProcessOutcome>
     */
    private function runTask(MediaInfoVideo $before, ?MediaInfoVideo $after, bool $dryRun = false, ?Result $removed = null, bool $av1Filter = true): Result
    {
        $task = new RemoveDolbyVisionLayer(
            $this->config($dryRun),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->mediaInfo($before, $after),
            $this->rewriter(remove: $removed, av1Filter: $av1Filter),
            $this->installer(),
            LiveFileQueryFactory::create(),
        );

        return $task->processItem(new TaskRunFile('/library/Film (2021)/Film (2021).mkv'));
    }
}
