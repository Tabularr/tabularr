<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner\Parallel;

use App\Config\SettingsRegistry;
use App\Core\Diagnostics\AllocatorTrimmer;
use App\Core\Diagnostics\MemoryReclaimer;
use App\Core\Diagnostics\ProcessMemoryReader;
use App\Core\Diagnostics\SqliteMemoryReleaser;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\Cast;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Identity\ChangedRows;
use App\Library\Merge\DeferredMerge;
use App\Library\Scanner\Parallel\JobCancelRequests;
use App\Library\Scanner\Parallel\LaneAbortWatch;
use App\Library\Scanner\Parallel\LaneInbox;
use App\Library\Scanner\Parallel\LaneProgressWriter;
use App\Library\Scanner\Parallel\LaneScope;
use App\Library\Scanner\Parallel\MetadataProviderLaneRunner;
use App\Library\Scanner\Parallel\ProviderLaneStateRepository;
use App\MetadataProvider\MetadataProviderScanPhases;
use App\MetadataProvider\MetadataProviderSyncContext;
use App\MetadataProvider\MetadataProviderSyncStats;
use App\MetadataProvider\MetadataProviderTitleSync;
use App\MetadataProvider\Models\MetadataProviderLocale;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Scanner\ScanPhases;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A provider lane's rounds: what is anchored first, then what the sources answer for as the scan
 * says they answered, the titles the scan adds, and the search once every source has answered.
 */
final class MetadataProviderLaneRunnerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testTheLaneWorksItsRoundsAsTheScanTellsItTheSourcesAnswered(): void
    {
        $dir = $this->createTemporaryDirectory('provider-lane');
        $inbox = new LaneInbox($dir . '/inbox.ndjson');
        file_put_contents($dir . '/inbox.ndjson', '');
        $digests = [1 => 'a', 2 => 'b'];
        /** @var list<array{list<int>, bool, bool}> $rounds */
        $rounds = [];
        $sync = $this->createMock(MetadataProviderTitleSync::class);
        $sync->method('openRounds')->willReturnCallback(static fn(\App\Connections\Registry\Connection $connection): MetadataProviderSyncContext => new MetadataProviderSyncContext($connection, 3, new MetadataProviderLocale('en-US', 'US'), [], '2026-11-26 00:00:00'));
        $sync->method('anchorDigests')->willReturnCallback(
            /** @param list<int> $titleIds */
            static function (MetadataProviderSyncContext $context, array $titleIds) use (&$digests): array {
                return array_intersect_key($digests, array_fill_keys(array_map(Cast::toInt(...), $titleIds), true));
            },
        );
        $sync->method('workRound')->willReturnCallback(static function (MetadataProviderSyncContext $context, array $force, bool $sourcesAnswered, bool $withOwed) use (&$rounds, &$digests, $inbox): array {
            $rounds[] = [array_keys($force), $sourcesAnswered, $withOwed];
            if (count($rounds) === 1) {
                // Sonarr answers for title 1 with another id, and title 2 waits on its sources.
                $digests[1] = 'moved';
                $inbox->post(LaneInbox::SOURCES)->getValue();

                return [2];
            }
            if (count($rounds) === 2) {
                $inbox->post(LaneInbox::TITLES, ['/tv/New'])->getValue();
                $inbox->post(LaneInbox::DONE)->getValue();
            }

            return [];
        });
        $sync->expects(self::once())->method('oweFound')->with(self::anything(), [3]);
        $stats = new MetadataProviderSyncStats();
        $stats->noteWritten([1, 3]);
        $stats->noteChanged([3]);
        $sync->method('closeRounds')->willReturn(Result::successWithObject($stats));
        $phases = self::createStub(MetadataProviderScanPhases::class);
        $phases->method('scopeOf')->willReturn(['scope' => [1, 2], 'found' => [1, 2], 'wholeLibrary' => false, 'inside' => null]);
        $phases->method('titleIdsAt')->willReturnCallback(static fn(array $paths): array => $paths === ['/tv/New'] ? [3] : []);
        $logger = self::createStub(LoggerInterface::class);
        $runner = new MetadataProviderLaneRunner(StubConnectionRegistry::withTypes('thetvdb')->providers(), $sync, $phases, new SystemMonotonicClock(), new ResultHandler($logger), $logger, $this->reclaimer(), self::createStub(ProviderLaneStateRepository::class));
        $scope = new LaneScope(ScanPhases::lane('thetvdb'), ['/tv/A', '/tv/B'], [], 0, 0, $dir . '/progress.ndjson', providerPass: 'changed', inboxFile: $dir . '/inbox.ndjson');
        $writer = new LaneProgressWriter($dir . '/progress.ndjson', ScanPhases::of('thetvdb'), new ResultHandler($logger));
        $abort = new LaneAbortWatch(new SystemMonotonicClock(), $writer, self::createStub(JobCancelRequests::class), $logger, 0, 0);
        $merge = new DeferredMerge();
        $changed = new ChangedRows();

        $counts = $runner->run($scope, $writer, $abort, $inbox, $merge, $changed);

        self::assertSame([
            [[1, 2], false, true],
            [[1, 2], false, false],
            [[3], true, true],
        ], $rounds, 'Anchored first, then the moved and the waiting titles, then the added title with the search.');
        self::assertSame([1, 3], $merge->titleIds());
        self::assertNotNull($counts, 'The lane worked to its end, so it hands back its counts.');
        self::assertSame(1, $counts['changed']);
        self::assertStringContainsString('"type":"end"', (string) file_get_contents($dir . '/progress.ndjson'));
    }

    /**
     * A lane that has worked a round and waits for the next one gives back the memory the round
     * used, once per wait and not on each poll of its inbox, because a round of real answers
     * left the TMDB lane holding 700 MB through hours of waiting on the live server. The last
     * round goes straight to the close, so it has no release of its own.
     */
    public function testALaneGivesBackItsRoundsMemoryOnceEachTimeItWaits(): void
    {
        $dir = $this->createTemporaryDirectory('provider-lane');
        $inbox = new LaneInbox($dir . '/inbox.ndjson');
        file_put_contents($dir . '/inbox.ndjson', '');
        /** @var list<string> $steps */
        $steps = [];
        $sync = self::createStub(MetadataProviderTitleSync::class);
        $sync->method('openRounds')->willReturnCallback(static fn(\App\Connections\Registry\Connection $connection): MetadataProviderSyncContext => new MetadataProviderSyncContext($connection, 3, new MetadataProviderLocale('en-US', 'US'), [], '2026-11-26 00:00:00'));
        $sync->method('anchorDigests')->willReturn([]);
        $sync->method('workRound')->willReturnCallback(static function () use (&$steps): array {
            $steps[] = 'round';

            // The first round holds title 2 for its sources, so the second has it to work.
            return count($steps) === 1 ? [2] : [];
        });
        $sync->method('closeRounds')->willReturn(Result::successWithObject(new MetadataProviderSyncStats()));
        $phases = self::createStub(MetadataProviderScanPhases::class);
        $phases->method('scopeOf')->willReturn(['scope' => [1, 2], 'found' => [1, 2], 'wholeLibrary' => false, 'inside' => null]);
        $logger = self::createStub(LoggerInterface::class);
        $releaser = new class (static function () use (&$steps): void {
            $steps[] = 'release';
        }) implements SqliteMemoryReleaser {
            public function __construct(private readonly \Closure $record) {}

            public function releaseCachedMemory(): bool
            {
                ($this->record)();

                return true;
            }
        };
        $trimmer = self::createStub(AllocatorTrimmer::class);
        $reclaimer = new MemoryReclaimer($releaser, new ProcessMemoryReader($dir . '/no-proc'), $trimmer);
        $runner = new MetadataProviderLaneRunner(StubConnectionRegistry::withTypes('thetvdb')->providers(), $sync, $phases, new SystemMonotonicClock(), new ResultHandler($logger), $logger, $reclaimer, self::createStub(ProviderLaneStateRepository::class));
        $scope = new LaneScope(ScanPhases::lane('thetvdb'), ['/tv/A', '/tv/B'], [], 0, 0, $dir . '/progress.ndjson', providerPass: 'changed', inboxFile: $dir . '/inbox.ndjson');
        $writer = new LaneProgressWriter($dir . '/progress.ndjson', ScanPhases::of('thetvdb'), new ResultHandler($logger));
        // The lane reads this clock on each poll of its inbox, so the sources answer after several
        // polls of the first wait, and every source has answered after several of the second.
        $polls = new class ($inbox) implements MonotonicClock {
            private int $calls = 0;

            public function __construct(private readonly LaneInbox $inbox) {}

            public function now(): float
            {
                $this->calls++;
                if ($this->calls === 8) {
                    $this->inbox->post(LaneInbox::SOURCES)->getValue();
                }
                if ($this->calls === 18) {
                    $this->inbox->post(LaneInbox::DONE)->getValue();
                }

                return 1_000.0 + $this->calls * SettingsRegistry::SCAN_LANE_ABORT_POLL_SECONDS;
            }
        };
        $abort = new LaneAbortWatch($polls, $writer, self::createStub(JobCancelRequests::class), $logger, 0, 0);

        $runner->run($scope, $writer, $abort, $inbox, new DeferredMerge(), new ChangedRows());

        self::assertSame(['round', 'release', 'round', 'release', 'round'], $steps);
    }

    /**
     * A lane whose scan stops still owes the titles the scan told it about, though it no longer
     * fetches them, so the next scan of any kind does.
     */
    public function testAStoppingLaneOwesTheTitlesTheScanToldItAbout(): void
    {
        $dir = $this->createTemporaryDirectory('provider-lane');
        $inbox = new LaneInbox($dir . '/inbox.ndjson');
        file_put_contents($dir . '/inbox.ndjson', '');
        $sync = $this->createMock(MetadataProviderTitleSync::class);
        $sync->method('openRounds')->willReturnCallback(static fn(\App\Connections\Registry\Connection $connection): MetadataProviderSyncContext => new MetadataProviderSyncContext($connection, 3, new MetadataProviderLocale('en-US', 'US'), [], '2026-11-26 00:00:00'));
        $sync->method('anchorDigests')->willReturn([]);
        $clock = new SettableMonotonicClock();
        $canceled = false;
        $sync->method('workRound')->willReturnCallback(static function () use ($inbox, $clock, &$canceled): array {
            // The scan finds a title and is then canceled, before the lane reads its inbox again.
            $inbox->post(LaneInbox::TITLES, ['/tv/New'])->getValue();
            $canceled = true;
            $clock->advance(SettingsRegistry::SCAN_LANE_ABORT_POLL_SECONDS + 1);

            return [];
        });
        $sync->expects(self::once())->method('oweFound')->with(self::anything(), [3]);
        $sync->method('closeRounds')->willReturn(Result::successWithObject(new MetadataProviderSyncStats()));
        $phases = self::createStub(MetadataProviderScanPhases::class);
        $phases->method('scopeOf')->willReturn(['scope' => [1], 'found' => [1], 'wholeLibrary' => false, 'inside' => null]);
        $phases->method('titleIdsAt')->willReturnCallback(static fn(array $paths): array => $paths === ['/tv/New'] ? [3] : []);
        $logger = self::createStub(LoggerInterface::class);
        $runner = new MetadataProviderLaneRunner(StubConnectionRegistry::withTypes('thetvdb')->providers(), $sync, $phases, new SystemMonotonicClock(), new ResultHandler($logger), $logger, $this->reclaimer(), self::createStub(ProviderLaneStateRepository::class));
        $scope = new LaneScope(ScanPhases::lane('thetvdb'), ['/tv/A'], [], 7, 0, $dir . '/progress.ndjson', providerPass: 'changed', inboxFile: $dir . '/inbox.ndjson');
        $writer = new LaneProgressWriter($dir . '/progress.ndjson', ScanPhases::of('thetvdb'), new ResultHandler($logger));
        $jobs = self::createStub(JobCancelRequests::class);
        $jobs->method('isCancelRequested')->willReturnCallback(static function () use (&$canceled): Result {
            return Result::successWithBool($canceled);
        });
        $abort = new LaneAbortWatch($clock, $writer, $jobs, $logger, 7, 0);

        $runner->run($scope, $writer, $abort, $inbox, new DeferredMerge(), new ChangedRows());
    }

    /**
     * An `Every` pass forces each title until a round fetches it. A title the first round held for
     * its sources is still forced in the round that works it, and one a round worked is not forced
     * again when a source moves its anchor.
     */
    public function testAnEveryPassForcesATitleARoundHeldUntilARoundWorksIt(): void
    {
        $dir = $this->createTemporaryDirectory('provider-lane');
        $inbox = new LaneInbox($dir . '/inbox.ndjson');
        file_put_contents($dir . '/inbox.ndjson', '');
        $digests = [1 => 'a', 2 => 'b'];
        /** @var list<array<int, bool>> $forced */
        $forced = [];
        $sync = self::createStub(MetadataProviderTitleSync::class);
        $sync->method('openRounds')->willReturnCallback(static fn(\App\Connections\Registry\Connection $connection): MetadataProviderSyncContext => new MetadataProviderSyncContext($connection, 3, new MetadataProviderLocale('en-US', 'US'), [], '2026-11-26 00:00:00'));
        $sync->method('anchorDigests')->willReturnCallback(
            /** @param list<int> $titleIds */
            static function (MetadataProviderSyncContext $context, array $titleIds) use (&$digests): array {
                return array_intersect_key($digests, array_fill_keys(array_map(Cast::toInt(...), $titleIds), true));
            },
        );
        $sync->method('workRound')->willReturnCallback(static function (MetadataProviderSyncContext $context, array $force) use (&$forced, &$digests, $inbox): array {
            $forced[] = $force;
            if (count($forced) === 1) {
                // Title 1 is fetched and a source then moves its anchor, and title 2 waits on its sources.
                $digests[1] = 'moved';
                $inbox->post(LaneInbox::DONE)->getValue();

                return [2];
            }

            return [];
        });
        $sync->method('closeRounds')->willReturn(Result::successWithObject(new MetadataProviderSyncStats()));
        $phases = self::createStub(MetadataProviderScanPhases::class);
        $phases->method('scopeOf')->willReturn(['scope' => [1, 2], 'found' => [], 'wholeLibrary' => true, 'inside' => null]);
        $logger = self::createStub(LoggerInterface::class);
        $runner = new MetadataProviderLaneRunner(StubConnectionRegistry::withTypes('thetvdb')->providers(), $sync, $phases, new SystemMonotonicClock(), new ResultHandler($logger), $logger, $this->reclaimer(), self::createStub(ProviderLaneStateRepository::class));
        $scope = new LaneScope(ScanPhases::lane('thetvdb'), [], [], 0, 0, $dir . '/progress.ndjson', providerPass: 'every', coversEveryLibrary: true, inboxFile: $dir . '/inbox.ndjson');
        $writer = new LaneProgressWriter($dir . '/progress.ndjson', ScanPhases::of('thetvdb'), new ResultHandler($logger));
        $abort = new LaneAbortWatch(new SystemMonotonicClock(), $writer, self::createStub(JobCancelRequests::class), $logger, 0, 0);

        $runner->run($scope, $writer, $abort, $inbox, new DeferredMerge(), new ChangedRows());

        self::assertSame([[1 => true, 2 => true], [1 => false, 2 => true]], $forced);
    }

    /**
     * A lane that has worked its round and has nothing in its inbox saves its state and ends its
     * process, and the pass the scan starts later carries on from that state exactly as one long
     * lane does: the same rounds, the same requests, conversions, and fetched titles carried, and
     * the same counts and titles for the final merge. The run is compared with a long lane given
     * the same events, because the long lane is the behavior a scan relies on.
     */
    public function testALaneThatEndsToWaitAndIsStartedAgainDoesWhatOneLongLaneDoes(): void
    {
        $long = $this->scenario(null);
        $twoPasses = $this->scenario($this->memoryStore());

        self::assertSame($long['rounds'], $twoPasses['rounds'], 'The rounds are those of one long lane.');
        self::assertSame($long['counts'], $twoPasses['counts']);
        self::assertSame($long['merge'], $twoPasses['merge']);
        self::assertSame($long['changed'], $twoPasses['changed']);
        self::assertSame($long['seen'], $twoPasses['seen'], 'The second pass found the conversion and the fetched title of the first.');
        self::assertSame(1, $twoPasses['ended'], 'The first pass ended once, and the second ran to the close.');
        self::assertSame(0, $long['ended']);
        self::assertSame([[1, 2], false, true], $twoPasses['rounds'][0]);
    }

    /**
     * A later pass whose saved state is missing works every title of its scope again and owes
     * each one to the final merge, so a lost row costs time and never a title, because the
     * process whose rows were lost wrote titles that this one cannot name.
     */
    public function testALaterPassWhoseStateIsMissingWorksEveryTitleAgainAndOwesThemToTheMerge(): void
    {
        $dir = $this->createTemporaryDirectory('provider-lane');
        file_put_contents($dir . '/inbox.ndjson', '');
        $inbox = new LaneInbox($dir . '/inbox.ndjson');
        $inbox->post(LaneInbox::DONE)->getValue();
        /** @var list<list<int>> $rounds */
        $rounds = [];
        $sync = self::createStub(MetadataProviderTitleSync::class);
        $sync->method('openRounds')->willReturnCallback(static fn(\App\Connections\Registry\Connection $connection): MetadataProviderSyncContext => new MetadataProviderSyncContext($connection, 3, new MetadataProviderLocale('en-US', 'US'), [], '2026-11-26 00:00:00'));
        $sync->method('anchorDigests')->willReturn([]);
        $sync->method('workRound')->willReturnCallback(static function (MetadataProviderSyncContext $context, array $force) use (&$rounds): array {
            $rounds[] = array_keys($force);

            return [];
        });
        $sync->method('closeRounds')->willReturn(Result::successWithObject(new MetadataProviderSyncStats()));
        $phases = self::createStub(MetadataProviderScanPhases::class);
        $phases->method('scopeOf')->willReturn(['scope' => [1, 2], 'found' => [1, 2], 'wholeLibrary' => false, 'inside' => null]);
        $logger = self::createStub(LoggerInterface::class);
        $runner = new MetadataProviderLaneRunner(StubConnectionRegistry::withTypes('thetvdb')->providers(), $sync, $phases, new SystemMonotonicClock(), new ResultHandler($logger), $logger, $this->reclaimer(), $this->memoryStore());
        $scope = new LaneScope(ScanPhases::lane('thetvdb'), ['/tv/A', '/tv/B'], [], 0, 0, $dir . '/progress.ndjson', providerPass: 'changed', inboxFile: $dir . '/inbox.ndjson', stateKey: 'run-1');
        $writer = new LaneProgressWriter($dir . '/progress.ndjson', ScanPhases::of('thetvdb'), new ResultHandler($logger));
        $abort = new LaneAbortWatch(new SystemMonotonicClock(), $writer, self::createStub(JobCancelRequests::class), $logger, 0, 0);
        $merge = new DeferredMerge();

        $counts = $runner->run($scope, $writer, $abort, new LaneInbox($dir . '/inbox.ndjson'), $merge, new ChangedRows(), 2);

        self::assertNotNull($counts);
        self::assertSame([1, 2], $rounds[0], 'Every title of the scope is due again.');
        self::assertSame([1, 2], $merge->titleIds(), 'The final merge covers every title of the scope.');
    }

    /**
     * A lane whose state cannot be saved waits in its process as a lane without a state key does,
     * so a full disk costs memory and never a title.
     */
    public function testALaneWhoseStateCannotBeSavedWaitsInItsProcess(): void
    {
        $dir = $this->createTemporaryDirectory('provider-lane');
        file_put_contents($dir . '/inbox.ndjson', '');
        $inbox = new LaneInbox($dir . '/inbox.ndjson');
        $rounds = 0;
        $sync = self::createStub(MetadataProviderTitleSync::class);
        $sync->method('openRounds')->willReturnCallback(static fn(\App\Connections\Registry\Connection $connection): MetadataProviderSyncContext => new MetadataProviderSyncContext($connection, 3, new MetadataProviderLocale('en-US', 'US'), [], '2026-11-26 00:00:00'));
        $sync->method('anchorDigests')->willReturn([]);
        $sync->method('workRound')->willReturnCallback(static function () use (&$rounds): array {
            $rounds++;

            return [];
        });
        $sync->method('closeRounds')->willReturn(Result::successWithObject(new MetadataProviderSyncStats()));
        $phases = self::createStub(MetadataProviderScanPhases::class);
        $phases->method('scopeOf')->willReturn(['scope' => [1], 'found' => [1], 'wholeLibrary' => false, 'inside' => null]);
        $logger = self::createStub(LoggerInterface::class);
        $store = self::createStub(ProviderLaneStateRepository::class);
        $store->method('save')->willReturn(Result::databaseFailure('The disk is full.'));
        $runner = new MetadataProviderLaneRunner(StubConnectionRegistry::withTypes('thetvdb')->providers(), $sync, $phases, new SystemMonotonicClock(), new ResultHandler($logger), $logger, $this->reclaimer(), $store);
        $scope = new LaneScope(ScanPhases::lane('thetvdb'), ['/tv/A'], [], 0, 0, $dir . '/progress.ndjson', providerPass: 'changed', inboxFile: $dir . '/inbox.ndjson', stateKey: 'run-1');
        $writer = new LaneProgressWriter($dir . '/progress.ndjson', ScanPhases::of('thetvdb'), new ResultHandler($logger));
        // Every source answers after a few polls of the wait.
        $polls = new class ($inbox) implements MonotonicClock {
            private int $calls = 0;

            public function __construct(private readonly LaneInbox $inbox) {}

            public function now(): float
            {
                if (++$this->calls === 6) {
                    $this->inbox->post(LaneInbox::DONE)->getValue();
                }

                return 1_000.0 + $this->calls * SettingsRegistry::SCAN_LANE_ABORT_POLL_SECONDS;
            }
        };
        $abort = new LaneAbortWatch($polls, $writer, self::createStub(JobCancelRequests::class), $logger, 0, 0);

        $counts = $runner->run($scope, $writer, $abort, $inbox, new DeferredMerge(), new ChangedRows());

        self::assertNotNull($counts, 'The lane ran to its close in one process.');
        self::assertSame(2, $rounds);
        self::assertStringNotContainsString('"type":"ended"', (string) file_get_contents($dir . '/progress.ndjson'));
    }

    /**
     * A lane that saved its state but could not tell the parent that it ends, as when the disk of
     * the scan's folder is full, waits in its process. The parent reads an exit without that line
     * as a lane that completed, so a lane that ended then would never be started again, and its
     * last round, which fetches the titles held for their sources, would never run.
     */
    public function testALaneThatCannotSayItEndsWaitsInItsProcess(): void
    {
        $dir = $this->createTemporaryDirectory('provider-lane');
        file_put_contents($dir . '/inbox.ndjson', '');
        $inbox = new LaneInbox($dir . '/inbox.ndjson');
        $rounds = 0;
        $sync = self::createStub(MetadataProviderTitleSync::class);
        $sync->method('openRounds')->willReturnCallback(static fn(\App\Connections\Registry\Connection $connection): MetadataProviderSyncContext => new MetadataProviderSyncContext($connection, 3, new MetadataProviderLocale('en-US', 'US'), [], '2026-11-26 00:00:00'));
        $sync->method('anchorDigests')->willReturn([]);
        $sync->method('workRound')->willReturnCallback(static function () use (&$rounds): array {
            $rounds++;

            return [];
        });
        $sync->method('closeRounds')->willReturn(Result::successWithObject(new MetadataProviderSyncStats()));
        $phases = self::createStub(MetadataProviderScanPhases::class);
        $phases->method('scopeOf')->willReturn(['scope' => [1], 'found' => [1], 'wholeLibrary' => false, 'inside' => null]);
        $logger = self::createStub(LoggerInterface::class);
        $store = self::createStub(ProviderLaneStateRepository::class);
        $store->method('save')->willReturn(Result::success());
        $runner = new MetadataProviderLaneRunner(StubConnectionRegistry::withTypes('thetvdb')->providers(), $sync, $phases, new SystemMonotonicClock(), new ResultHandler($logger), $logger, $this->reclaimer(), $store);
        // The progress file's folder is missing, so no line of the lane reaches the parent.
        $progress = $dir . '/missing/progress.ndjson';
        $scope = new LaneScope(ScanPhases::lane('thetvdb'), ['/tv/A'], [], 0, 0, $progress, providerPass: 'changed', inboxFile: $dir . '/inbox.ndjson', stateKey: 'run-1');
        $writer = new LaneProgressWriter($progress, ScanPhases::of('thetvdb'), new ResultHandler($logger));
        $polls = new class ($inbox) implements MonotonicClock {
            private int $calls = 0;

            public function __construct(private readonly LaneInbox $inbox) {}

            public function now(): float
            {
                if (++$this->calls === 6) {
                    $this->inbox->post(LaneInbox::DONE)->getValue();
                }

                return 1_000.0 + $this->calls * SettingsRegistry::SCAN_LANE_ABORT_POLL_SECONDS;
            }
        };
        $abort = new LaneAbortWatch($polls, $writer, self::createStub(JobCancelRequests::class), $logger, 0, 0);

        $counts = $runner->run($scope, $writer, $abort, $inbox, new DeferredMerge(), new ChangedRows());

        self::assertNotNull($counts, 'The lane ran to its close in one process.');
        self::assertSame(2, $rounds, 'The last round ran once every source answered.');
    }

    /**
     * One scan's provider lane over titles 1 and 2: the first round fetches title 1 and holds
     * title 2 for its sources, the scan finds title 3, and every source answers. With a store the
     * lane ends after its first round and a second process, a new runner on the same store, does
     * the rest. Each round records a request, a conversion, and a fetched title on its pass, and
     * a later round records what it found of the earlier ones.
     *
     * @return array{rounds: list<array{list<int>, bool, bool}>, counts: array<string, int>|null, merge: list<int>, changed: list<int>, seen: list<string>, ended: int}
     */
    private function scenario(?ProviderLaneStateRepository $store): array
    {
        $dir = $this->createTemporaryDirectory('provider-lane');
        file_put_contents($dir . '/inbox.ndjson', '');
        $digests = [1 => 'a', 2 => 'b', 3 => 'c'];
        /** @var list<array{list<int>, bool, bool}> $rounds */
        $rounds = [];
        /** @var list<string> $seen */
        $seen = [];
        $sync = self::createStub(MetadataProviderTitleSync::class);
        $sync->method('openRounds')->willReturnCallback(static fn(\App\Connections\Registry\Connection $connection): MetadataProviderSyncContext => new MetadataProviderSyncContext($connection, 3, new MetadataProviderLocale('en-US', 'US'), [], '2026-11-26 00:00:00'));
        $sync->method('resumeRounds')->willReturnCallback(static fn(\App\Connections\Registry\Connection $connection, array $saved): MetadataProviderSyncContext => MetadataProviderSyncContext::fromSaved($saved, $connection, 3, new MetadataProviderLocale('en-US', 'US'), [], null));
        $sync->method('anchorDigests')->willReturnCallback(
            /** @param list<int> $titleIds */
            static function (MetadataProviderSyncContext $context, array $titleIds) use (&$digests): array {
                return array_intersect_key($digests, array_fill_keys(array_map(Cast::toInt(...), $titleIds), true));
            },
        );
        $sync->method('workRound')->willReturnCallback(
            static function (MetadataProviderSyncContext $context, array $force, bool $sourcesAnswered, bool $withOwed) use (&$rounds, &$seen): array {
                $rounds[] = [array_keys($force), $sourcesAnswered, $withOwed];
                $seen[] = implode(',', array_keys($context->conversions)) . '|' . implode(',', array_keys($context->fetchedTitles)) . '|' . $context->pass->answers();
                $context->pass->recordAnswer();
                $context->stats->requests++;
                foreach (array_map(Cast::toInt(...), array_keys($force)) as $titleId) {
                    $context->conversions['movie:imdb:tt' . $titleId] = (string) (100 + $titleId);
                    $context->fetchedTitles[$titleId] = true;
                    $context->stats->noteTitle($titleId);
                    $context->stats->fetched++;
                    $context->stats->noteWritten([$titleId]);
                    $context->stats->noteChanged([$titleId]);
                }

                return count($rounds) === 1 ? [2] : [];
            },
        );
        $sync->method('closeRounds')->willReturnCallback(static fn(MetadataProviderSyncContext $context): Result => Result::successWithObject($context->stats));
        $phases = self::createStub(MetadataProviderScanPhases::class);
        $phases->method('scopeOf')->willReturn(['scope' => [1, 2], 'found' => [1, 2], 'wholeLibrary' => false, 'inside' => null]);
        $phases->method('titleIdsAt')->willReturnCallback(static fn(array $paths): array => $paths === ['/tv/New'] ? [3] : []);
        $logger = self::createStub(LoggerInterface::class);
        $runner = fn(): MetadataProviderLaneRunner => new MetadataProviderLaneRunner(StubConnectionRegistry::withTypes('thetvdb')->providers(), $sync, $phases, new SystemMonotonicClock(), new ResultHandler($logger), $logger, $this->reclaimer(), $store ?? self::createStub(ProviderLaneStateRepository::class));
        $scope = new LaneScope(ScanPhases::lane('thetvdb'), ['/tv/A', '/tv/B'], [], 0, 0, $dir . '/progress.ndjson', providerPass: 'changed', inboxFile: $dir . '/inbox.ndjson', stateKey: $store === null ? '' : 'run-1');
        $writer = new LaneProgressWriter($dir . '/progress.ndjson', ScanPhases::of('thetvdb'), new ResultHandler($logger));
        $abort = new LaneAbortWatch(new SystemMonotonicClock(), $writer, self::createStub(JobCancelRequests::class), $logger, 0, 0);
        $merge = new DeferredMerge();
        $changed = new ChangedRows();
        $post = static function () use ($dir): void {
            $parent = new LaneInbox($dir . '/inbox.ndjson');
            $parent->post(LaneInbox::TITLES, ['/tv/New'])->getValue();
            $parent->post(LaneInbox::DONE)->getValue();
        };

        if ($store === null) {
            // The long lane hears the scan while it waits in its process.
            $post();
            $counts = $runner()->run($scope, $writer, $abort, new LaneInbox($dir . '/inbox.ndjson'), $merge, $changed);
        } else {
            $first = $runner()->run($scope, $writer, $abort, new LaneInbox($dir . '/inbox.ndjson'), new DeferredMerge(), new ChangedRows());
            self::assertNull($first, 'The first pass ended to wait.');
            $post();
            $counts = $runner()->run($scope, new LaneProgressWriter($dir . '/progress.ndjson', ScanPhases::of('thetvdb'), new ResultHandler($logger)), $abort, new LaneInbox($dir . '/inbox.ndjson'), $merge, $changed, 2);
        }
        $merged = $merge->titleIds();
        sort($merged);

        return [
            'rounds' => $rounds,
            'counts' => $counts,
            'merge' => $merged,
            'changed' => $changed->toArray()['titles'] ?? [],
            'seen' => $seen,
            'ended' => substr_count((string) file_get_contents($dir . '/progress.ndjson'), '"type":"ended"'),
        ];
    }

    /** A store that keeps each saved state in memory, as runtime.db keeps it on disk. */
    private function memoryStore(): ProviderLaneStateRepository
    {
        return new class extends ProviderLaneStateRepository {
            /** @var array<string, string> */
            private array $rows = [];

            public function __construct() {}

            public function save(string $runKey, string $lane, ProcessIdentity $owner, array $state): Result
            {
                // Through JSON, as the table holds it, so nothing passes that the table would lose.
                $this->rows[$runKey . '|' . $lane] = (string) json_encode($state);

                return Result::success();
            }

            public function load(string $runKey, string $lane): Result
            {
                /** @var mixed $state */
                $state = json_decode($this->rows[$runKey . '|' . $lane] ?? 'null', true);

                return Result::successWithArray(is_array($state) ? $state : []);
            }
        };
    }

    /** A release that touches nothing, for the tests that are about the rounds. */
    private function reclaimer(): MemoryReclaimer
    {
        return new MemoryReclaimer(self::createStub(SqliteMemoryReleaser::class), new ProcessMemoryReader($this->createTemporaryDirectory('no-proc') . '/none'), self::createStub(AllocatorTrimmer::class));
    }
}
