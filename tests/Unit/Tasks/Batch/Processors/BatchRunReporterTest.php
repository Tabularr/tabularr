<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Utils\ArrayUtils;
use App\Library\FileUse\FileUseCause;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\BatchRunReporter;
use App\Tasks\Logging\BatchLogPresenter;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\CollectingLogSink;
use Tests\Support\RunOptionsFactory;

/**
 * BatchRunReporter::displayScriptEnd() assembles the end-of-run summary line from a
 * ProcessState tally: total files, checked (evaluated), and one labeled segment per
 * non-zero disposition (skipped / matched / changed / would-change / error), plus a
 * dry-run marker. The counts a run reports are what a human trusts to decide whether it
 * did the right thing, so the assembly is pinned segment-by-segment. Including that
 * zero buckets are omitted, not printed as "0".
 *
 * The summary is emitted through the injected Logger; a real Logger with a silent
 * console and a real TaskLogCapture sink lets the assembled text be read back verbatim.
 */
final class BatchRunReporterTest extends TestCase
{
    private TaskLogCapture $capture;
    private CollectingLogSink $events;

    #[\Override]
    protected function setUp(): void
    {
        $this->capture = new TaskLogCapture();
        $this->events = new CollectingLogSink();
    }

    private function silentPresenter(): BatchLogPresenter
    {
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturnArgument(1);

        $logger = new Logger(
            LogThreshold::Silent,
            LogThreshold::Silent,
            new LogClock($config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            new TaskLogCapture(),
        );

        return new BatchLogPresenter($logger, self::createStub(ProcessState::class));
    }

    private function reporter(
        RunOptions $runOptions,
        ProcessState $state,
        LogThreshold $captureThreshold = LogThreshold::Info,
    ): BatchRunReporter {
        $loggerConfig = self::createStub(Config::class);

        // Info threshold so info() lines reach the sinks; a disabled ConsoleSink keeps
        // the console silent while the TaskLogCapture sink collects the assembled text.
        $logger = new Logger(
            LogThreshold::Info,
            LogThreshold::Info,
            new LogClock($loggerConfig),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            $this->capture,
            $captureThreshold,
            $this->events,
        );

        return new BatchRunReporter(
            new \App\Core\Utils\SystemMonotonicClock(),
            $runOptions,
            $logger,
            self::createStub(ArrayUtils::class),
            $state,
            $this->silentPresenter(),
        );
    }

    /** Run options with progress on and dry-run off unless overridden. */
    private function progressConfig(bool $dryRun = false): RunOptions
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isShowProgress')->willReturn(true);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        return $runOptions;
    }

    private function summaryOf(BatchRunReporter $reporter): string
    {
        $reporter->displayScriptEnd(hrtime(true) / 1_000_000_000);
        return $this->capture->flushJobLogBuffer() ?? '';
    }

    public function testTheSummaryReportsTotalFilesAndCheckedCounts(): void
    {
        $state = new ProcessState();
        $state->setTotalItems(10);
        $state->incrementTotalEvaluated();
        $state->incrementTotalEvaluated();
        $state->incrementTotalEvaluated(); // 3 checked

        $summary = $this->summaryOf($this->reporter($this->progressConfig(), $state));

        self::assertStringContainsString('Finished.', $summary);
        self::assertStringNotContainsString('Finished!', $summary);
        self::assertSame([], $this->events->records);
        self::assertStringContainsString('(10 Total Files)', $summary);
        self::assertStringContainsString('(3 Checked)', $summary);
    }

    public function testDeferredChecksAreLoggedAtNoticeWithoutCreatingEvents(): void
    {
        $state = new ProcessState();
        $state->setTotalItems(3);
        $state->incrementTotalSkipped();
        $state->incrementTotalSkipped();
        $state->incrementTotalSkipped();
        $state->incrementTotalDeferred(FileUseCause::ProcessingQueue, connectionType: 'tdarr');
        $state->incrementTotalDeferred(FileUseCause::ProcessingQueue, connectionType: 'tdarr');
        $state->incrementTotalDeferred(FileUseCause::IncompleteTail);

        $log = $this->summaryOf($this->reporter($this->progressConfig(), $state));

        self::assertStringContainsString('Deferred: 2 in progress or queued in Tdarr, 1 with an incomplete media tail.', $log);
        self::assertStringContainsString('[NOTICE]', $log);
        self::assertStringNotContainsString('[WARNING]', $log);
        self::assertSame([], $this->events->records);
    }

    /** A task that queued its deferred files again by itself leaves a person nothing to do, so the line is information. */
    public function testDeferredChecksThatTheTaskQueuedAgainAreLoggedAtInfo(): void
    {
        $state = new ProcessState();
        $state->setTotalItems(1);
        $state->incrementTotalSkipped();
        $state->incrementTotalDeferred(FileUseCause::ProcessingQueue);
        $state->markDeferredRetried();

        $log = $this->summaryOf($this->reporter($this->progressConfig(), $state));

        self::assertStringContainsString('Deferred: 1 reported in use.', $log);
        self::assertStringNotContainsString('[NOTICE]', $log);
    }

    public function testBrokenHardLinksAreCountedWithTheSpaceTheirCopiesTake(): void
    {
        $state = new ProcessState();
        $state->setTotalItems(3);
        $state->incrementTotalSkipped();
        $state->incrementTotalDeferred(FileUseCause::HardLink);
        $state->recordBrokenHardLink(1024 ** 3);
        $state->recordBrokenHardLink(1024 ** 3 / 2);

        $log = $this->summaryOf($this->reporter($this->progressConfig(), $state));

        self::assertStringContainsString('Deferred: 1 hard-linked.', $log);
        self::assertStringContainsString('Hard links broken: 2. The new copies take 1.50 GB.', $log);

        $state->reset();
        $state->setTotalItems(1);
        $state->recordBrokenHardLink(512);
        self::assertStringContainsString('Hard links broken: 1. The new copy takes 512 B.', $this->summaryOf($this->reporter($this->progressConfig(), $state)));

        $state->reset();
        self::assertStringNotContainsString('Hard links broken', $this->summaryOf($this->reporter($this->progressConfig(), $state)));
    }

    public function testEveryNonZeroDispositionGetsItsOwnLabeledSegment(): void
    {
        $state = new ProcessState();
        $state->setTotalItems(20);
        $state->incrementTotalSkipped();     // 1
        $state->incrementTotalMatched();     // 1
        $state->incrementTotalMatched();     // 2
        $state->incrementTotalChanged();     // 1
        $state->incrementTotalWouldChange(); // 1
        $state->incrementTotalFailed();      // 1

        $summary = $this->summaryOf($this->reporter($this->progressConfig(), $state));

        self::assertStringContainsString('(1 Skipped)', $summary);
        self::assertStringContainsString('(2 Matches)', $summary);
        self::assertStringContainsString('(1 Changed)', $summary);
        self::assertStringContainsString('(1 Would Change)', $summary);
        self::assertStringContainsString('(1 Error)', $summary);
    }

    public function testZeroBucketsAreOmittedEntirely(): void
    {
        // Only evaluated is non-zero; none of the optional dispositions must appear.
        $state = new ProcessState();
        $state->setTotalItems(5);
        $state->incrementTotalEvaluated();

        $summary = $this->summaryOf($this->reporter($this->progressConfig(), $state));

        self::assertStringNotContainsString('Skipped', $summary, 'a zero bucket is omitted, not printed as 0');
        self::assertStringNotContainsString('Matches', $summary);
        self::assertStringNotContainsString('Changed', $summary);
        self::assertStringNotContainsString('Would Change', $summary);
        self::assertStringNotContainsString('Error', $summary);
    }

    public function testALargeCountIsThousandsFormatted(): void
    {
        $state = new ProcessState();
        $state->setTotalItems(1234567);

        $summary = $this->summaryOf($this->reporter($this->progressConfig(), $state));

        self::assertStringContainsString('(1,234,567 Total Files)', $summary);
    }

    public function testTheDryRunMarkerAppearsOnlyInADryRun(): void
    {
        $wetState = new ProcessState();
        $wetState->setTotalItems(1);
        $wet = $this->summaryOf($this->reporter($this->progressConfig(dryRun: false), $wetState));
        self::assertStringNotContainsString('DRY RUN', $wet);

        $dryState = new ProcessState();
        $dryState->setTotalItems(1);
        $dry = $this->summaryOf($this->reporter($this->progressConfig(dryRun: true), $dryState));
        self::assertStringContainsString('(DRY RUN)', $dry);
    }

    public function testNothingIsEmittedWhenProgressIsOff(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isShowProgress')->willReturn(false);

        $summary = $this->summaryOf($this->reporter($runOptions, new ProcessState()));

        self::assertSame('', $summary, 'the summary is suppressed entirely when progress is off');
    }

    public function testTheStartBannerNamesTheSourceForEachSearchMode(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isShowProgress')->willReturn(true);
        $runOptions->method('isStartedByPersonOrSchedule')->willReturn(true);

        $reporter = $this->reporter($runOptions, new ProcessState());
        $reporter->displayScriptStart(SearchMode::QUERY);

        self::assertStringContainsString("File List Source: Library Database, through the task's query", $this->capture->flushJobLogBuffer() ?? '');
    }
}
