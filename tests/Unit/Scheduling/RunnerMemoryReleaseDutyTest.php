<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use App\Config\Config;
use App\Core\Background\DutyWithBacklog;
use App\Core\Diagnostics\AllocatorTrimmer;
use App\Core\Diagnostics\MemoryReclaimer;
use App\Core\Diagnostics\ProcessMemoryReader;
use App\Core\Diagnostics\RunnerReleaseRequest;
use App\Core\Diagnostics\SqliteMemoryReleaser;
use App\Core\Diagnostics\WebTierActivityStamp;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\ResultHandler;
use App\Scheduling\RunnerMemoryReleaseDuty;
use App\Tasks\Jobs\TaskJobRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The background runner gives its own cached memory back once nobody has used the app for the
 * idle window and the runner has nothing to do, once for each idle stretch, and whenever a person
 * presses Release Cached Memory, and restarts when it is idle, has worked, and holds noticeably
 * more memory than when it started.
 */
final class RunnerMemoryReleaseDutyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int IDLE_MINUTES = 30;

    private SettableMonotonicClock $clock;
    /** The releases after the first look, whose own release, which sets the starting figure, counts as none. */
    private int $releases = -1;
    private int $activeJobs = 0;
    private int $newestJobId = 0;
    private bool $backlog = false;
    private bool $enabled = true;
    private string $requestPath;

    /** The web tier's activity stamp, which no page or action has written until a test says. */
    private string $stampPath;

    /** The PHP heap the duty reads, which starts at a fresh runner's and grows when a test says. */
    private int $heap = 60 * 1048576;

    /** A stand-in `/proc` whose `self/smaps` the duty reads, or null for a host without one. */
    private ?string $procRoot = null;

    /** The anonymous memory the stand-in smaps holds, and how much of it a release lets go of. */
    private int $anonymousBytes = 0;
    private int $cachedBytes = 0;

    /** The private memory the process reports where Windows gives it, or null for a host that does not. */
    private ?int $privateBytes = null;

    /** The runner's physical footprint, as a Mac gives it, or null on every other system. */
    private ?int $footprint = null;

    /** What the duty wrote to the log. */
    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new SpyLogger();
        $this->clock = new SettableMonotonicClock();
        $directory = $this->createTemporaryDirectory('runner-release');
        $this->requestPath = $directory . '/' . RunnerReleaseRequest::FILE_NAME;
        $this->stampPath = $directory . '/' . WebTierActivityStamp::FILE_NAME;
    }

    /**
     * With no page or action since the runner started, the idle window counts from its start, and
     * the runner releases once it has worked and the window has passed, once for that stretch.
     */
    public function testTheRunnerReleasesOnceItHasBeenIdleForTheIdleWindowAndOnlyOnceForThatStretch(): void
    {
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->newestJobId++;
        $this->passAfter($duty, 10);
        $this->passAfter($duty, self::IDLE_MINUTES * 60 - 30);
        self::assertSame(0, $this->releases);

        $this->passAfter($duty, 30);
        self::assertSame(1, $this->releases);

        $this->passAfter($duty, 3600);
        self::assertSame(1, $this->releases, 'A long idle night releases once.');
    }

    /**
     * A job that runs or waits, which a library scan is, and a duty with work in hand each keep
     * the runner from counting as idle, however long nobody has used the app, and the release
     * comes at the first look after they end. A runner that worked again and then had nothing to
     * do for a whole window releases again.
     */
    public function testAJobOrADutyWithABacklogHoldsTheReleaseUntilItEnds(): void
    {
        $duty = $this->duty();
        $this->activeJobs = 1;
        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 60);
        self::assertSame(0, $this->releases);

        $this->activeJobs = 0;
        $this->backlog = true;
        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 60);
        self::assertSame(0, $this->releases);

        $this->backlog = false;
        $this->passAfter($duty, 10);
        self::assertSame(1, $this->releases);

        $this->activeJobs = 1;
        $this->passAfter($duty, 10);
        $this->activeJobs = 0;
        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 10);
        self::assertSame(2, $this->releases, 'A new idle stretch after work releases again.');
    }

    /**
     * A task that starts and ends between two looks, as most scheduled system tasks and small
     * scans do in under a second, is work too, so the runner is busy at that look. The runner
     * sees it by the newest job id, because the active count never caught it.
     */
    public function testAJobThatRanBetweenTwoLooksIsWorkAtThatLook(): void
    {
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 10);
        self::assertSame(0, $this->releases, 'A runner that has done nothing since it started has nothing to give back.');

        $this->newestJobId++;
        $this->passAfter($duty, 10);
        self::assertSame(0, $this->releases, 'The task holds the release at the look that sees it.');

        $this->passAfter($duty, 10);
        self::assertSame(1, $this->releases);
    }

    /**
     * Scheduled tasks every 15 minutes, as Get Recent Changes from Managers and Servers runs, do
     * not hold the release once nobody has used the app for the idle window: the runner releases,
     * and restarts when it grew by the margin, at its first look with nothing to do.
     */
    public function testAnOldPageOrActionLetsTheRestartGoAheadBetweenScheduledTasks(): void
    {
        $this->pageOrActionAgo(self::IDLE_MINUTES * 60 + 60);
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->newestJobId++;
        $this->passAfter($duty, 10);
        $this->heap += RunnerMemoryReleaseDuty::RESTART_MARGIN_BYTES;

        $this->passAfter($duty, 10);
        self::assertSame(1, $this->releases);
        self::assertNotNull($duty->recycleReason());
    }

    /**
     * A page or an action inside the idle window holds the release and the restart, however long
     * the runner has had nothing to do, and once the window has passed since it, they go ahead.
     */
    public function testARecentPageOrActionHoldsTheRestart(): void
    {
        $this->pageOrActionAgo(60);
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->newestJobId++;
        $this->passAfter($duty, 10);
        $this->heap += RunnerMemoryReleaseDuty::RESTART_MARGIN_BYTES;

        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 60);
        self::assertSame(0, $this->releases);
        self::assertNull($duty->recycleReason(), 'Someone used the app inside the idle window.');

        $this->pageOrActionAgo(self::IDLE_MINUTES * 60 + 10);
        $this->passAfter($duty, 10);
        self::assertSame(1, $this->releases);
        self::assertNotNull($duty->recycleReason());
    }

    /**
     * The runner releases once for each stretch in which nobody uses the app, whatever tasks run
     * in it, and a page or an action after the release starts a new stretch.
     */
    public function testAPageOrActionAfterTheReleaseStartsANewIdleStretch(): void
    {
        $this->pageOrActionAgo(self::IDLE_MINUTES * 60 + 60);
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->newestJobId++;
        $this->passAfter($duty, 10);
        $this->passAfter($duty, 10);
        self::assertSame(1, $this->releases);

        for ($task = 0; $task < 4; $task++) {
            $this->newestJobId++;
            $this->passAfter($duty, 900);
            $this->passAfter($duty, 10);
        }
        self::assertSame(1, $this->releases, 'Tasks between pages do not release again.');

        $this->pageOrActionAgo(5);
        $this->passAfter($duty, 10);
        self::assertSame(1, $this->releases);

        $this->pageOrActionAgo(self::IDLE_MINUTES * 60 + 10);
        $this->passAfter($duty, 10);
        self::assertSame(2, $this->releases);
    }

    public function testTheIdleReleaseFollowsTheAutoReleaseSetting(): void
    {
        $this->enabled = false;
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 60);

        self::assertSame(0, $this->releases);
    }

    /**
     * Release Cached Memory reaches the runner through its request file, and the runner releases
     * at its next look whatever it is doing, once for each request. A request older than the
     * runner was answered by the runner before it.
     */
    public function testAPersonsRequestReleasesAtTheNextLookOnceEvenWhileTheRunnerIsBusy(): void
    {
        $request = new RunnerReleaseRequest($this->requestPath);
        $request->ask();
        $this->enabled = false;
        $this->activeJobs = 1;
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        self::assertSame(0, $this->releases, 'A request from before the runner started is not answered again.');

        $request->ask();
        $this->passAfter($duty, 10);
        self::assertSame(1, $this->releases);

        $this->passAfter($duty, 10);
        self::assertSame(1, $this->releases);
    }

    /** A request made in the same second as the runner's answer to the one before is answered too. */
    public function testTwoRequestsInOneSecondAreEachAnswered(): void
    {
        $request = new RunnerReleaseRequest($this->requestPath);
        $this->activeJobs = 1;
        $duty = $this->duty();
        $this->passAfter($duty, 0);

        $request->ask();
        $this->passAfter($duty, 10);
        $request->ask();
        $this->passAfter($duty, 10);

        self::assertSame(2, $this->releases);
    }

    public function testADatabaseThatDoesNotAnswerCountsAsBusy(): void
    {
        $this->activeJobs = -1;
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 60);

        self::assertSame(0, $this->releases);
    }

    /**
     * An idle release restarts the runner when it holds the margin more heap than at its first
     * look, once it has worked, and asks for it once: the runner recycles at the end of the pass.
     */
    public function testAnIdleRunnerThatGrewByTheMarginRestartsAtTheIdleRelease(): void
    {
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->newestJobId++;
        $this->passAfter($duty, 10);
        $this->heap += RunnerMemoryReleaseDuty::RESTART_MARGIN_BYTES;

        $this->passAfter($duty, self::IDLE_MINUTES * 60 - 20);
        self::assertNull($duty->recycleReason(), 'Inside the idle window the runner does not restart.');

        $this->passAfter($duty, 30);
        self::assertSame(1, $this->releases);
        self::assertNotNull($duty->recycleReason());
        self::assertStringContainsString('restarts to give its memory back', (string) $duty->recycleReason());
    }

    /**
     * The line a person looks for in the log is at info: a restart, and a person's Release Cached
     * Memory. An idle release that gave nothing back repeats nothing a person needs, so it is at debug.
     */
    public function testTheReleaseLineIsAtInfoWhenTheRunnerRestartsAndAtDebugWhenItGaveNothingBack(): void
    {
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->newestJobId++;
        $this->passAfter($duty, 10);
        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 10);
        self::assertSame(['Idle release' => LogLevel::Debug], $this->releaseLines());

        $this->logger->entries = [];
        $this->heap += RunnerMemoryReleaseDuty::RESTART_MARGIN_BYTES;
        $this->newestJobId++;
        $this->passAfter($duty, 10);
        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 10);
        self::assertSame(['Idle release' => LogLevel::Info], $this->releaseLines());

        $this->logger->entries = [];
        $this->activeJobs = 1;
        (new RunnerReleaseRequest($this->requestPath))->ask();
        $this->passAfter($duty, 10);
        self::assertSame(['Release Cached Memory' => LogLevel::Info], $this->releaseLines());
    }

    /**
     * The level of each release line the duty wrote, by its cause.
     *
     * @return array<string, LogLevel>
     */
    private function releaseLines(): array
    {
        $lines = [];
        foreach ($this->logger->entries as $entry) {
            $message = is_string($entry['message']) ? $entry['message'] : '';
            if (preg_match('/^(Idle release|Release Cached Memory): the background runner/', $message, $match) === 1) {
                $lines[$match[1]] = $entry['level'];
            }
        }

        return $lines;
    }

    /** A runner that holds less than the margin more than when it started only lets go of its cache. */
    public function testARunnerThatGrewLessThanTheMarginDoesNotRestart(): void
    {
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->newestJobId++;
        $this->passAfter($duty, 10);
        $this->heap += RunnerMemoryReleaseDuty::RESTART_MARGIN_BYTES - 2 * 1048576;

        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 10);
        self::assertSame(1, $this->releases);
        self::assertNull($duty->recycleReason());
    }

    /**
     * A runner that has not been busy since it started, as a successor that starts while the app
     * is idle, neither releases nor restarts, however its heap reads, because it read its start
     * after a release, so it does not restart again before it has worked.
     */
    public function testARunnerThatHasNotWorkedSinceItStartedDoesNotRestart(): void
    {
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->heap += 2 * RunnerMemoryReleaseDuty::RESTART_MARGIN_BYTES;

        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 10);
        self::assertSame(0, $this->releases);
        self::assertNull($duty->recycleReason());
    }

    public function testTheRestartFollowsTheAutoReleaseSetting(): void
    {
        $this->enabled = false;
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->newestJobId++;
        $this->passAfter($duty, 10);
        $this->heap += 2 * RunnerMemoryReleaseDuty::RESTART_MARGIN_BYTES;

        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 60);
        self::assertNull($duty->recycleReason());
    }

    /**
     * Release Cached Memory restarts a runner that is idle at that look by the same rules, with
     * no wait for the idle window though the person just used the app, and only lets go of the
     * cache of a runner that has work.
     */
    public function testAPersonsRequestRestartsAnIdleRunnerButNotABusyOne(): void
    {
        $this->pageOrActionAgo(5);
        $request = new RunnerReleaseRequest($this->requestPath);
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->activeJobs = 1;
        $this->passAfter($duty, 10);
        $this->heap += RunnerMemoryReleaseDuty::RESTART_MARGIN_BYTES;

        $request->ask();
        $this->passAfter($duty, 10);
        self::assertSame(1, $this->releases);
        self::assertNull($duty->recycleReason(), 'A runner with a job running only lets go of its cache.');

        $this->activeJobs = 0;
        $request->ask();
        $this->passAfter($duty, 10);
        self::assertSame(2, $this->releases);
        self::assertNotNull($duty->recycleReason(), 'An idle runner restarts at once when a person asks.');
    }

    /**
     * Where the runner can read its own mappings, it measures its anonymous memory, which holds
     * SQLite's pages and the allocator's free space beside PHP's heap, and not the heap. Here the
     * heap stays flat while the anonymous memory grows by the margin, and the runner restarts.
     */
    public function testTheRunnerMeasuresItsAnonymousMemoryWhereItCanReadItsMappings(): void
    {
        $this->procRoot = $this->createTemporaryDirectory('runner-proc');
        mkdir($this->procRoot . '/self');
        $this->writeAnonymousMemory(80 * 1048576);
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->newestJobId++;
        $this->passAfter($duty, 10);

        $this->writeAnonymousMemory(80 * 1048576 + RunnerMemoryReleaseDuty::RESTART_MARGIN_BYTES);
        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 10);
        self::assertNotNull($duty->recycleReason(), 'The anonymous memory grew by the margin, though the heap did not.');
    }

    /** A runner whose anonymous memory grew by less than the margin does not restart, however its heap grew. */
    public function testAnonymousMemoryBelowTheMarginKeepsTheRunnerThoughItsHeapGrew(): void
    {
        $this->procRoot = $this->createTemporaryDirectory('runner-proc');
        mkdir($this->procRoot . '/self');
        $this->writeAnonymousMemory(80 * 1048576);
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->newestJobId++;
        $this->passAfter($duty, 10);

        $this->heap += 2 * RunnerMemoryReleaseDuty::RESTART_MARGIN_BYTES;
        $this->writeAnonymousMemory(80 * 1048576 + RunnerMemoryReleaseDuty::RESTART_MARGIN_BYTES - 4 * 1048576);
        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 10);
        self::assertNull($duty->recycleReason());
    }

    /**
     * Where the mappings cannot be read but the process can read its own private memory, as on
     * Windows, the runner measures that, which holds SQLite's pages and every library's
     * allocations beside PHP's heap. Here the heap stays flat while the private memory grows by
     * the margin, and the runner restarts.
     */
    public function testTheRunnerMeasuresItsPrivateMemoryWhereItCannotReadItsMappings(): void
    {
        $this->privateBytes = 80 * 1048576;
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->newestJobId++;
        $this->passAfter($duty, 10);

        $this->privateBytes += RunnerMemoryReleaseDuty::RESTART_MARGIN_BYTES;
        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 10);
        self::assertNotNull($duty->recycleReason(), 'The private memory grew by the margin, though the heap did not.');
    }

    /** A runner whose private memory grew by less than the margin does not restart, however its heap grew. */
    public function testPrivateMemoryBelowTheMarginKeepsTheRunnerThoughItsHeapGrew(): void
    {
        $this->privateBytes = 80 * 1048576;
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->newestJobId++;
        $this->passAfter($duty, 10);

        $this->heap += 2 * RunnerMemoryReleaseDuty::RESTART_MARGIN_BYTES;
        $this->privateBytes += RunnerMemoryReleaseDuty::RESTART_MARGIN_BYTES - 4 * 1048576;
        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 10);
        self::assertNull($duty->recycleReason());
    }

    /**
     * On a Mac the runner measures its physical footprint, which holds what SQLite and the other
     * libraries allocate beside PHP's heap. Here the heap stays flat while the footprint grows by
     * the margin, and the runner restarts.
     */
    public function testTheRunnerMeasuresItsFootprintOnAMac(): void
    {
        $this->footprint = 98 * 1048576;
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->newestJobId++;
        $this->passAfter($duty, 10);

        $this->footprint += RunnerMemoryReleaseDuty::RESTART_MARGIN_BYTES;
        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 10);
        self::assertNotNull($duty->recycleReason(), 'The footprint grew by the margin, though the heap did not.');
    }

    /**
     * A runner whose footprint grew by less than the margin does not restart, however its heap
     * grew, and neither does one whose footprint can no longer be read.
     */
    public function testAFootprintBelowTheMarginOrNotReadKeepsTheRunner(): void
    {
        foreach ([98 * 1048576 + RunnerMemoryReleaseDuty::RESTART_MARGIN_BYTES - 4 * 1048576, null] as $later) {
            $this->footprint = 98 * 1048576;
            $duty = $this->duty();
            $this->passAfter($duty, 0);
            $this->newestJobId++;
            $this->passAfter($duty, 10);

            $this->heap += 2 * RunnerMemoryReleaseDuty::RESTART_MARGIN_BYTES;
            $this->footprint = $later;
            $this->passAfter($duty, self::IDLE_MINUTES * 60 + 10);
            self::assertNull($duty->recycleReason());
        }
    }

    /**
     * The starting figure is read after a release, as the later ones are. A runner whose first
     * passes filled its cache, which every release lets go of, restarts when it grew by the margin
     * beside that cache, and would not if its start were read with the cache in it.
     */
    public function testTheStartingFigureIsReadAfterAReleaseAsTheLaterOnesAre(): void
    {
        $this->procRoot = $this->createTemporaryDirectory('runner-proc');
        mkdir($this->procRoot . '/self');
        $this->writeAnonymousMemory(100 * 1048576);
        $this->cachedBytes = 10 * 1048576;
        $duty = $this->duty();
        $this->passAfter($duty, 0);
        $this->newestJobId++;
        $this->passAfter($duty, 10);

        $this->writeAnonymousMemory(100 * 1048576 + RunnerMemoryReleaseDuty::RESTART_MARGIN_BYTES);
        $this->cachedBytes = 10 * 1048576;
        $this->passAfter($duty, self::IDLE_MINUTES * 60 + 10);
        self::assertNotNull($duty->recycleReason());
    }

    /** Writes a stand-in smaps with one anonymous mapping of the given size and one program mapping. */
    private function writeAnonymousMemory(int $bytes): void
    {
        $this->anonymousBytes = $bytes;
        $kb = intdiv($bytes, 1024);
        file_put_contents((string) $this->procRoot . '/self/smaps', implode("\n", [
            '55d0c0000000-55d0c8000000 r-xp 00000000 08:01 1234                       /opt/tabularr/runtime/frankenphp/frankenphp',
            'Size:             131072 kB',
            'Pss:               36000 kB',
            '7f0000000000-7f0010000000 rw-p 00000000 00:00 0 ',
            'Size:             ' . $kb . ' kB',
            'Pss:              ' . $kb . ' kB',
            '',
        ]));
    }

    /** Writes the web tier's activity stamp as a page or an action served the given seconds ago. */
    private function pageOrActionAgo(int $seconds): void
    {
        touch($this->stampPath, time() - $seconds);
        clearstatcache(true, $this->stampPath);
    }

    private function passAfter(RunnerMemoryReleaseDuty $duty, int $seconds): void
    {
        $this->clock->advance($seconds);
        $duty->tick()->log(new ResultHandler(FileTransferFactory::silentLogger()), __METHOD__);
    }

    private function duty(): RunnerMemoryReleaseDuty
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(fn(string $key): bool => $key === 'memory.auto_release_enabled' && $this->enabled);
        $config->method('settingInt')->willReturnCallback(static fn(string $key): int => $key === 'memory.auto_release_idle_minutes' ? self::IDLE_MINUTES : 0);

        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveJobs')->willReturnCallback(
            fn(): Result => $this->activeJobs < 0 ? Result::databaseFailure('locked') : Result::successWithInt($this->activeJobs),
        );
        $jobs->method('newestJobId')->willReturnCallback(
            fn(): Result => $this->activeJobs < 0 ? Result::databaseFailure('locked') : Result::successWithInt($this->newestJobId),
        );

        $releaser = self::createStub(SqliteMemoryReleaser::class);
        $releaser->method('releaseCachedMemory')->willReturnCallback(function (): bool {
            $this->releases++;
            if ($this->cachedBytes > 0) {
                $this->writeAnonymousMemory($this->anonymousBytes - $this->cachedBytes);
                $this->cachedBytes = 0;
            }

            return true;
        });

        $backlog = new class ($this) implements DutyWithBacklog {
            public function __construct(private readonly RunnerMemoryReleaseDutyTest $test) {}

            public function hasBacklog(): bool
            {
                return $this->test->hasBacklog();
            }
        };

        return new RunnerMemoryReleaseDuty(
            $this->clock,
            $config,
            $jobs,
            new MemoryReclaimer($releaser, new ProcessMemoryReader(''), self::createStub(AllocatorTrimmer::class)),
            new RunnerReleaseRequest($this->requestPath),
            [$backlog],
            new ByteFormatter(),
            new ResultHandler(FileTransferFactory::silentLogger()),
            $this->logger,
            new ProcessMemoryReader($this->procRoot ?? '', fn(int $pid): ?int => $this->footprint),
            new WebTierActivityStamp($this->stampPath, $this->clock),
            fn(): int => $this->heap,
            fn(): ?int => $this->privateBytes,
        );
    }

    /** The backlog the stand-in duty answers with, read by the anonymous duty above. */
    public function hasBacklog(): bool
    {
        return $this->backlog;
    }
}
