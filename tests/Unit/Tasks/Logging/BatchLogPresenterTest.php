<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Logging;

use App\Config\Config;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LogThreshold;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Logging\BatchLogPresenter;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\CollectingLogSink;
use Tests\Support\RunOptionsFactory;

/**
 * Characterization of the batch log-line sequence. The visual format the old Logger
 * produced by hand, now assertable end-to-end through a real Logger + CollectingLogSink.
 */
final class BatchLogPresenterTest extends TestCase
{
    private const string SEP = '--------------------------------------------------------------------------';

    /** The run's current item number, advanced by the test loop like the pipeline. */
    private int $currentItemNumber = 0;

    public function testTitleBatchEmitsHeaderOnceThenPerItemBanners(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger($sink);
        $presenter = new BatchLogPresenter($logger, $this->processState(3));

        $presenter->beginTitleSection('The Show');

        // Item 1 gets the section header (standing in for its banner); items 2 and 3
        // get their own banners naming the file actually being processed.
        foreach (['/lib/s01e01.mkv', '/lib/s01e02.mkv', '/lib/s01e03.mkv'] as $i => $path) {
            $this->currentItemNumber = $i + 1;
            $presenter->beginItem($this->item($path));
            $logger->info('processed ' . ($i + 1));
        }

        $this->assertSame([
            self::SEP, 'The Show', self::SEP, 'processed 1',
            self::SEP, 'File (2/3): /lib/s01e02.mkv', self::SEP, 'processed 2',
            self::SEP, 'File (3/3): /lib/s01e03.mkv', self::SEP, 'processed 3',
        ], $sink->messages());
    }

    public function testSingleItemBatchWithoutSectionEmitsBanner(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger($sink);
        $presenter = new BatchLogPresenter($logger, $this->processState(1));

        $this->currentItemNumber = 1;
        $presenter->beginItem($this->item('/lib/movie.mkv'));
        $logger->info('done');

        $this->assertSame([
            self::SEP, 'File (1/1): /lib/movie.mkv', self::SEP, 'done',
        ], $sink->messages());
    }

    public function testShowItemPathFalseSuppressesBanner(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger($sink);
        $presenter = new BatchLogPresenter($logger, $this->processState(1));

        $presenter->setShowItemPath(false);
        $presenter->beginItem($this->item('/lib/movie.mkv'));
        $logger->info('found something');

        // No banner. The task prints its own line.
        $this->assertSame(['found something'], $sink->messages());
    }

    /**
 * The presenter is a process singleton and one process runs many task runs, so the
 * banner switch is zeroed per run. Without this, a task that turned the banner off
 * left every later run on that process nameless.
 */
    public function testBeginRunRestoresTheBannerForTheNextRun(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger($sink);
        $presenter = new BatchLogPresenter($logger, $this->processState(1));

        $presenter->setShowItemPath(false);
        $presenter->beginRun();

        $this->currentItemNumber = 1;
        $presenter->beginItem($this->item('/lib/movie.mkv'));
        $logger->info('done');

        $this->assertSame([
            self::SEP, 'File (1/1): /lib/movie.mkv', self::SEP, 'done',
        ], $sink->messages());
    }

    /** The section state is per-run too: a header queued by the last run is dropped. */
    public function testBeginRunDropsThePreviousRunsSectionState(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger($sink);
        $presenter = new BatchLogPresenter($logger, $this->processState(1));

        $presenter->beginTitleSection('The Previous Show');
        $presenter->beginItem($this->item('/lib/a.mkv')); // queues that title's header
        $presenter->beginRun();

        $this->currentItemNumber = 1;
        $presenter->beginItem($this->item('/lib/b.mkv'));
        $logger->info('done');

        $this->assertSame([
            self::SEP, 'File (1/1): /lib/b.mkv', self::SEP, 'done',
        ], $sink->messages());
    }

    public function testSilentFirstItemDoesNotOrphanTheSectionHeader(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger($sink);
        $presenter = new BatchLogPresenter($logger, $this->processState(2));

        $presenter->beginTitleSection('The Show');
        // Item 1 logs nothing. Its pending header is overwritten by item 2's banner
        // (a silent section's header is simply never emitted).
        $presenter->beginItem($this->item('/lib/a.mkv'));
        $this->currentItemNumber = 2;
        $presenter->beginItem($this->item('/lib/b.mkv'));
        $logger->info('processed 2');

        $this->assertSame([
            self::SEP, 'File (2/2): /lib/b.mkv', self::SEP, 'processed 2',
        ], $sink->messages());
    }

    public function testClearSectionContextDropsPendingPreamble(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger($sink);
        $presenter = new BatchLogPresenter($logger, $this->processState(1));

        $presenter->beginTitleSection('The Show');
        $presenter->beginItem($this->item('/lib/a.mkv')); // queues the header
        $presenter->clearSectionContext();                // drops it
        $logger->info('after clear');

        $this->assertSame(['after clear'], $sink->messages());
    }

    /**
 * beginSeasonSection() had no test at all, so the whole season arm of
 * consumeSectionHeader() was ungraded: its `$this->seasonHeader !== null`
 * could be inverted, or every sub-expression of the `&&` negated, and the
 * suite stayed green. The header simply degraded to the plain title.
 */
    public function testSeasonBatchFoldsTheSeasonIntoTheTitleHeader(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger($sink);
        $presenter = new BatchLogPresenter($logger, $this->processState(2));

        $presenter->beginSeasonSection('The Show', 'Season 2');

        $this->currentItemNumber = 1;
        $presenter->beginItem($this->item('/lib/s02e01.mkv'));
        $logger->info('processed 1');
        $this->currentItemNumber = 2;
        $presenter->beginItem($this->item('/lib/s02e02.mkv'));
        $logger->info('processed 2');

        $this->assertSame([
            self::SEP, 'The Show - Season 2', self::SEP, 'processed 1',
            self::SEP, 'File (2/2): /lib/s02e02.mkv', self::SEP, 'processed 2',
        ], $sink->messages());
    }

    /**
 * No season label is not an empty season label: the section still gets a
 * header, the title's.
 */
    public function testSeasonSectionWithoutASeasonFallsBackToTheTitleHeader(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger($sink);
        $presenter = new BatchLogPresenter($logger, $this->processState(1));

        $presenter->beginSeasonSection('The Show', null);
        $this->currentItemNumber = 1;
        $presenter->beginItem($this->item('/lib/a.mkv'));
        $logger->info('processed 1');

        $this->assertSame([self::SEP, 'The Show', self::SEP, 'processed 1'], $sink->messages());
    }

    public function testSeasonSectionWithAnEmptySeasonFallsBackToTheTitleHeader(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger($sink);
        $presenter = new BatchLogPresenter($logger, $this->processState(1));

        $presenter->beginSeasonSection('The Show', '');
        $this->currentItemNumber = 1;
        $presenter->beginItem($this->item('/lib/a.mkv'));
        $logger->info('processed 1');

        $this->assertSame([self::SEP, 'The Show', self::SEP, 'processed 1'], $sink->messages());
    }

    /**
 * An unnamed title leaves the season standing alone rather than emitting a
 * dangling ' - ' separator.
 */
    public function testSeasonSectionWithoutATitleUsesTheSeasonAlone(): void
    {
        $sink = new CollectingLogSink();
        $logger = $this->makeLogger($sink);
        $presenter = new BatchLogPresenter($logger, $this->processState(1));

        $presenter->beginSeasonSection('', 'Season 2');
        $this->currentItemNumber = 1;
        $presenter->beginItem($this->item('/lib/a.mkv'));
        $logger->info('processed 1');

        $this->assertSame([self::SEP, 'Season 2', self::SEP, 'processed 1'], $sink->messages());
    }

    private function makeLogger(CollectingLogSink $sink): Logger
    {
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturnArgument(1);

        return new Logger(
            LogThreshold::Debug,
            LogThreshold::Debug,
            new LogClock($config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [$sink],
            new \App\Core\Logging\TaskLogCapture(),
        );
    }

    private function processState(int $total): ProcessState
    {
        $state = self::createStub(ProcessState::class);
        $state->method('getCurrentItemNumber')->willReturnCallback(fn(): int => $this->currentItemNumber);
        $state->method('getTotalItems')->willReturn($total);
        return $state;
    }

    private function item(string $path): TaskRunFile
    {
        $item = self::createStub(TaskRunFile::class);
        $item->method('getRealPath')->willReturn($path);
        return $item;
    }
}
