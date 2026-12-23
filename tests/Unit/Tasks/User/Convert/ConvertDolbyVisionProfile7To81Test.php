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
use App\MediaProcessing\DolbyVision\DoviToolSummary;
use App\MediaProcessing\DolbyVision\RewrittenVideo;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Convert\ConvertDolbyVisionProfile7To81;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Tests\Support\Tasks\LiveFileQueryFactory;

#[AllowMockObjectsWithoutExpectations]
final class ConvertDolbyVisionProfile7To81Test extends DolbyVisionTaskHarness
{
    private const string OUTPUT = '/library/Film (2019)/.tmp/Film (2019).1a2b3c4d.mkv';

    public function testAFileWithoutProfile7IsLeftAsItIs(): void
    {
        $outcome = $this->outcome(self::profile81(), null);

        self::assertSame(['No video track has Dolby Vision profile 7', []], [$outcome->report?->summary, $this->installed]);
    }

    public function testATransportStreamIsLeftAsItIsWithItsReason(): void
    {
        $outcome = $this->outcome(self::profile7(), null, path: '/library/Film (2019)/Film (2019).m2ts');

        self::assertSame('Tabularr converts Dolby Vision only in MKV, MP4, M4V, and MOV files', $outcome->report?->summary);
    }

    public function testSkipThemLeavesAFileWithAFullEnhancementLayer(): void
    {
        $outcome = $this->outcome(self::profile7(), null, options: ['full_enhancement_layer' => 'skip'], fullLayer: true);

        self::assertSame(
            [NameMark::fromStars('It has a full enhancement layer, and *Files with a Full Enhancement Layer* is *Skip Them*'), []],
            [$outcome->report?->summary, $this->installed],
        );
    }

    public function testADryRunSaysWhichLayerItWouldDrop(): void
    {
        $outcome = $this->outcome(self::profile7(), null, dryRun: true);

        self::assertSame(
            ['Would convert Dolby Vision profile 7 with a minimal enhancement layer to profile 8.1', []],
            [$outcome->report?->summary, $this->installed],
        );
    }

    /** Wait When Unsure is the task's own Finished Output, and a full enhancement layer is what it is unsure of. */
    public function testAFullEnhancementLayerWaitsWithItsReason(): void
    {
        $outcome = $this->outcome(self::profile7(), self::converted(), converted: self::rewritten(fullLayer: true));

        self::assertSame(
            [NameMark::fromStars('*Finished Output* is *Wait When Unsure*, and the file had a full enhancement layer, whose picture detail profile 8.1 cannot hold, so the converted file waits in *Staged Files*.'), [self::OUTPUT]],
            [$outcome->reviewReason, $this->installed],
        );
    }

    public function testAMinimalEnhancementLayerIsInstalledAtOnce(): void
    {
        $outcome = $this->outcome(self::profile7(), self::converted(), converted: self::rewritten(fullLayer: false));

        self::assertSame(
            [null, 'Converted Dolby Vision profile 7 with a minimal enhancement layer to profile 8.1', [self::OUTPUT]],
            [$outcome->reviewReason, $outcome->report?->summary, $this->installed],
        );
    }

    /** A copy MediaInfo does not read as profile 8.1 on its own HDR10 picture is never installed. */
    public function testACopyThatIsNotProfile81IsRefused(): void
    {
        $result = $this->runTask(self::profile7(), self::profile7(), converted: self::rewritten(fullLayer: false));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('MediaInfo reads Dolby Vision profile 7', $result->getMessage());
        self::assertSame([], $this->installed);
    }

    public function testACopyWithFewerFramesIsRefused(): void
    {
        $short = self::video('HEVC', 'Dolby Vision / SMPTE ST 2086', 'dvhe.08 / ', 'BL+RPU / ', 'HDR10 / HDR10', frames: 71);

        $result = $this->runTask(self::profile7(), $short, converted: self::rewritten(fullLayer: false));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('MediaInfo reads 71 frames where the original has 72', $result->getMessage());
    }

    private static function converted(): MediaInfoVideo
    {
        return self::profile81();
    }

    /** The check of the output reads the file with MediaInfo, and a time limit that ends the read says nothing of the output. */
    public function testATimeLimitThatEndedTheCheckOfTheOutputIsTheFilesStop(): void
    {
        $this->unread = Result::commandFailure('Not started')->withFailureReason(RunStop::TimeLimit);
        $stopped = $this->runTask(self::profile7(), null, converted: self::rewritten(fullLayer: false));
        $this->unread = null;
        $unread = $this->runTask(self::profile7(), null, converted: self::rewritten(fullLayer: false));

        self::assertSame(RunStop::TimeLimit, WorkStops::in($stopped));
        self::assertTrue($unread->isFailure());
        self::assertNull(WorkStops::in($unread));
        self::assertStringEndsWith('MediaInfo could not read it', $unread->getMessage());
        self::assertSame([], $this->installed);
    }

    /** @return Result<RewrittenVideo> */
    private static function rewritten(bool $fullLayer): Result
    {
        return Result::successWithObject(new RewrittenVideo(self::OUTPUT, new DoviToolSummary(72, 8, false), new DoviToolSummary(72, 7, $fullLayer)));
    }

    /**
     * @param array<string, mixed> $options
     * @param Result<RewrittenVideo>|null $converted
     */
    private function outcome(MediaInfoVideo $before, ?MediaInfoVideo $after, array $options = [], bool $dryRun = false, bool $fullLayer = false, ?Result $converted = null, string $path = '/library/Film (2019)/Film (2019).mkv'): ProcessOutcome
    {
        $result = $this->runTask($before, $after, $options, $dryRun, $fullLayer, $converted, $path);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /**
     * @param array<string, mixed> $options
     * @param Result<RewrittenVideo>|null $converted
     * @return Result<ProcessOutcome>
     */
    private function runTask(MediaInfoVideo $before, ?MediaInfoVideo $after, array $options = [], bool $dryRun = false, bool $fullLayer = false, ?Result $converted = null, string $path = '/library/Film (2019)/Film (2019).mkv'): Result
    {
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $task = new ConvertDolbyVisionProfile7To81(
            $this->config($dryRun),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->mediaInfo($before, $after),
            $this->rewriter(convert: $converted, fullLayer: $fullLayer),
            $this->installer(),
            $taskOptions,
            LiveFileQueryFactory::create(),
        );

        return $task->processItem(new TaskRunFile($path));
    }
}
