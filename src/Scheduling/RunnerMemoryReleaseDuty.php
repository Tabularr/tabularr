<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Config\Config;
use App\Core\Background\BackgroundDuty;
use App\Core\Background\DutyThatRecyclesTheRunner;
use App\Core\Background\DutyWithBacklog;
use App\Core\Diagnostics\Kernel32ProcessTable;
use App\Core\Diagnostics\MemoryMetric;
use App\Core\Diagnostics\MemoryReclaimer;
use App\Core\Diagnostics\MemoryReclaimResult;
use App\Core\Diagnostics\ProcessMemoryReader;
use App\Core\Diagnostics\RunnerReleaseRequest;
use App\Core\Diagnostics\WebTierActivityStamp;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Tasks\Jobs\TaskJobRepository;
use Override;

/**
 * Gives the background runner's memory back once nobody has used the app for the idle window and
 * the runner has nothing to do, and whenever a person presses Release Cached Memory: it lets go of
 * the runner's cache, and when the runner still holds noticeably more than it did when it started,
 * it restarts it.
 *
 * {@see IdleMemoryReleaser} reaches the web workers only, and the runner is a process of its
 * own, which keeps the SQLite pages its duties read and the PHP heap they grew until it recycles
 * at its memory cap or after a day. The release, through {@see MemoryReclaimer}, gives back the
 * pages and what the allocator trim reaches, about 10 MB on a large library, which the runner's
 * next passes read back. What its code grew stays until the process ends, so the duty then reads
 * the runner's own memory, see {@see ownMemory()}, and when that is at least RESTART_MARGIN_BYTES
 * more than at this runner's first look, read after a release in the same way, it asks {@see \App\Core\Background\BackgroundRunner} to
 * recycle through {@see DutyThatRecyclesTheRunner}, as the web workers restart after their idle
 * release.
 *
 * The idle window, `memory.auto_release_idle_minutes`, counts from the app's last page or action,
 * which {@see WebTierActivityStamp} holds for the web workers' own idle release, and from the
 * runner's start while no page or action has been served. The runner's own tasks do not count,
 * because Get Recent Changes from Managers and Servers runs every 15 minutes on every server with
 * a connection and would hold a window of 30 minutes forever. Once the window has passed, the
 * release runs at the first look at which the runner is idle itself: no job runs or waits in the
 * queue, which covers every library scan, no job came and went since its last look, and no duty
 * that works inside the runner has work in hand, which each such duty answers through
 * {@see DutyWithBacklog}. The release is `PRAGMA shrink_memory` on the runner's connection, which
 * covers `runtime.db` attached to it, PHP's cycle collection and block cache, and the allocator
 * trim. It runs once for each stretch in which nobody uses the app, whatever tasks run in it, and
 * again only after a page or an action and another window, or after the runner worked and then had
 * nothing to do for a whole window, so the runner restarts at most once for each idle stretch.
 * `memory.auto_release_enabled` turns the idle release and the restart off, as it does the web
 * tier's.
 *
 * A runner releases and restarts only after it has been busy at least once, because it read its
 * starting figure after a release and has grown nothing since, so its successor, which starts
 * idle, never restarts again before it has worked, and restarts only when it holds the margin
 * more than at its first look, which a runner that has done little since its start does not.
 *
 * The release runs between passes, never inside a duty, and costs only the next reads of the
 * pages it dropped, which the operating system's file cache still holds. A job runs in a task
 * worker of its own, so neither a release nor a restart touches a run.
 *
 * Release Cached Memory reaches the runner through {@see RunnerReleaseRequest}, because the web
 * worker that serves the button cannot reach into this process. A request releases at the next
 * look, whatever the runner is doing, because a person asked for it, and restarts the runner by
 * the same rules when it is idle at that look.
 */
final class RunnerMemoryReleaseDuty implements BackgroundDuty, DutyThatRecyclesTheRunner
{
    /** How often the duty looks, which is also how soon a person's request is answered. */
    private const int TICK_SECONDS = 10;

    /**
     * How much more of its own memory than at its first look the runner holds before an idle
     * release restarts it. On a Debian 13 guest with a copy of a large library, 55 minutes of work
     * the runner dispatched, a Library Scan of every library every four minutes with a burst of
     * new files under a watched folder, grew its anonymous memory by 5.8 MB, and on Windows 30
     * minutes of tasks grew its private memory by nothing. The services that duties make once they
     * first have work add about 10 MB when every one is made. The margin is more than the
     * runner's own work leaves, so a runner restarts only when something grew it well beyond
     * that, such as a leak, and the restart gives a noticeable amount back.
     */
    public const int RESTART_MARGIN_BYTES = 24 * 1048576;

    private ?float $lastTick = null;

    /** When the runner started, by the monotonic clock. */
    private readonly float $startedAt;

    /** When the runner was last seen busy, by the monotonic clock, which starts as its start. */
    private float $lastBusyAt;

    /** When the idle release last ran, by the monotonic clock, or null while this stretch has had none. */
    private ?float $releasedAt = null;

    /** The app's last page or action as the last idle release read it, null when there had been none. */
    private ?int $activityAtRelease = null;

    /** The newest job ID the last look saw, so a job that came and went between looks counts. */
    private ?int $seenJobId = null;

    /** The count of the request already answered, so an old request does not release again. */
    private ?int $answeredRequest;

    /** The runner's own memory at its first look, once every duty had run once, read after a release. */
    private ?int $memoryAtStart = null;

    /** Whether the runner was busy at any look since it started. */
    private bool $workedSinceStart = false;

    /** Why the runner restarts after this pass, once the duty decided it does. */
    private ?string $recycleReason = null;

    /** @var \Closure(): int */
    private readonly \Closure $heapBytes;

    /** @var \Closure(): ?int */
    private readonly \Closure $privateBytes;

    /**
     * Which measure of its own memory the runner reads, fixed by its first look: its anonymous
     * mappings, its private memory, its physical footprint, or its PHP heap, the MEASURE_ constants.
     */
    private ?string $measure = null;

    private const string MEASURE_MAPPINGS = 'mappings';
    private const string MEASURE_PRIVATE = 'private';
    private const string MEASURE_FOOTPRINT = 'footprint';
    private const string MEASURE_HEAP = 'heap';

    /**
     * @param list<DutyWithBacklog> $dutiesWithBacklog The runner's duties that work in its own process.
     * @param ProcessMemoryReader $processMemory Reads the runner's anonymous memory where
     *        `/proc/self/smaps` can be read, and its physical footprint on macOS.
     * @param ?\Closure(): int $heapBytes The PHP heap the process holds, `memory_get_usage(true)`
     *        by default, read where none of the other measures can be. A test
     *        passes its own, because a test process's heap says nothing.
     * @param ?\Closure(): ?int $privateBytes The private memory the process has committed,
     *        {@see Kernel32ProcessTable::ownPrivateBytes()} by default, which answers on Windows
     *        only, read where the mappings cannot be.
     */
    public function __construct(
        private readonly MonotonicClock       $clock,
        private readonly Config               $config,
        private readonly TaskJobRepository    $jobs,
        private readonly MemoryReclaimer      $memoryReclaimer,
        private readonly RunnerReleaseRequest $request,
        private readonly array                $dutiesWithBacklog,
        private readonly ByteFormatter        $byteFormatter,
        private readonly ResultHandler        $resultHandler,
        private readonly LoggerInterface      $logger,
        private readonly ProcessMemoryReader  $processMemory,
        private readonly WebTierActivityStamp $activityStamp,
        ?\Closure                             $heapBytes = null,
        ?\Closure                             $privateBytes = null,
    ) {
        $this->heapBytes = $heapBytes ?? static fn(): int => memory_get_usage(true);
        $this->privateBytes = $privateBytes ?? static fn(): ?int => (new Kernel32ProcessTable())->ownPrivateBytes();
        $this->startedAt = $this->clock->now();
        $this->lastBusyAt = $this->startedAt;
        // A request made before this runner started was answered by the runner before it, or
        // asked of a process that no longer holds anything.
        $this->answeredRequest = $this->request->latest();
    }

    #[Override]
    public function name(): string
    {
        return 'runner-memory-release';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastTick === null ? 0
            : max(0, (int) ceil(self::TICK_SECONDS - ($this->clock->now() - $this->lastTick)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $now = $this->clock->now();
        $this->lastTick = $now;
        if ($this->memoryAtStart === null) {
            // The starting figure is read after a release, as every later one is, so the cache
            // the first passes read is not taken for memory a restart would give back.
            $this->memoryReclaimer->reclaim();
            $this->memoryAtStart = $this->ownMemory();
        }

        $latest = $this->request->latest();
        $asked = $latest !== null && ($this->answeredRequest === null || $latest > $this->answeredRequest);
        $busy = $this->isBusy();
        if ($busy) {
            $this->lastBusyAt = $now;
            $this->workedSinceStart = true;
        }

        if ($asked) {
            $this->answeredRequest = $latest;
            $this->release('Release Cached Memory', $busy, true);

            return Result::success();
        }
        if ($busy || !$this->workedSinceStart || !$this->config->settingBool('memory.auto_release_enabled')) {
            return Result::noOp();
        }
        $window = $this->config->settingInt('memory.auto_release_idle_minutes') * 60;
        $activityAt = $this->activityStamp->lastActivityAt();
        if ($this->releasedInThisStretch($activityAt, $now, $window) || !$this->appIsIdle($activityAt, $now, $window)) {
            return Result::noOp();
        }

        $this->releasedAt = $now;
        $this->activityAtRelease = $activityAt;
        $this->release('Idle release', false, false);

        return Result::success();
    }

    #[Override]
    public function recycleReason(): ?string
    {
        return $this->recycleReason;
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}

    /**
     * Whether the idle release already ran in this stretch. A page or an action newer than the one
     * the release read starts a new stretch, and so does work the runner did after the release
     * followed by a whole window with nothing to do, as on a server whose tasks leave long gaps.
     */
    private function releasedInThisStretch(?int $activityAt, float $now, int $window): bool
    {
        if ($this->releasedAt === null) {
            return false;
        }
        $usedSince = $activityAt !== null && ($this->activityAtRelease === null || $activityAt > $this->activityAtRelease);
        $workedThenRested = $this->lastBusyAt > $this->releasedAt && $now - $this->lastBusyAt >= $window;
        if (!$usedSince && !$workedThenRested) {
            return true;
        }
        $this->releasedAt = null;

        return false;
    }

    /**
     * Whether nobody has used the app for the idle window: the last page or action is at least
     * that old by the wall clock, which the stamp's file time is, or, with none served yet, the
     * runner started at least that long ago.
     */
    private function appIsIdle(?int $activityAt, float $now, int $window): bool
    {
        return $activityAt === null ? $now - $this->startedAt >= $window : time() - $activityAt >= $window;
    }

    /**
     * Whether a job runs or waits, a job came and went since the last look, or a duty has work
     * in hand. A look comes every ten seconds and most scheduled system tasks end in under one,
     * so the active count alone misses them, and the newest job ID catches them. A count the
     * database did not answer counts as busy, because a release at the wrong moment costs more
     * than one late.
     */
    private function isBusy(): bool
    {
        $newest = $this->jobs->newestJobId()->log($this->resultHandler, __METHOD__);
        if ($newest->isFailure()) {
            return true;
        }
        $seen = $this->seenJobId;
        $this->seenJobId = $newest->getValue();
        if ($seen !== null && $this->seenJobId > $seen) {
            return true;
        }

        foreach ($this->dutiesWithBacklog as $duty) {
            if ($duty->hasBacklog()) {
                return true;
            }
        }

        $active = $this->jobs->countActiveJobs()->log($this->resultHandler, __METHOD__);

        return $active->isFailure() || $active->getValue() > 0;
    }

    /**
     * Lets go of the runner's cache, and asks for the restart when the runner is idle, has worked
     * since it started, and still holds the margin more of its own memory than at its first look,
     * which is read after the release so the pages and blocks it let go of are not counted.
     *
     * The line is at info when the runner restarts, gave back memory, or answers a person's
     * Release Cached Memory, because those are what a person looks for in the log, and at debug
     * when an idle release found nothing to give back, as the web tier's idle release line is.
     */
    private function release(string $cause, bool $busy, bool $asked): void
    {
        $result = $this->memoryReclaimer->reclaim();
        $memory = $this->ownMemory();
        $grown = $memory - (int) $this->memoryAtStart;
        $held = sprintf(
            'It holds %s of %s, %s more than when it started',
            $this->byteFormatter->format($memory),
            $this->measure === self::MEASURE_HEAP ? 'PHP memory' : 'memory of its own',
            $this->byteFormatter->format(max(0, $grown)),
        );

        if (!$busy && $this->workedSinceStart && $grown >= self::RESTART_MARGIN_BYTES) {
            $this->recycleReason = $cause . ': the background runner restarts to give its memory back';
            $this->logger->info(sprintf(
                '%s: the background runner restarts to give its memory back to the system. %s, which only a restart gives back.',
                $cause,
                $held,
            ), LogCategory::forClass(self::class));

            return;
        }

        $gaveBack = $result->allocatorTrimmed === true || ($result->wasMeasured() && $result->freedBytes() > 0);
        $this->logger->log($asked || $gaveBack ? LogLevel::Info : LogLevel::Debug, sprintf(
            '%s: the background runner let go of its cache%s. %s, so it does not restart%s.',
            $cause,
            $this->freed($result),
            $held,
            match (true) {
                $busy                    => ' while it has work',
                !$this->workedSinceStart => ' before it has done any work',
                default                  => '',
            },
        ), LogCategory::forClass(self::class));
    }

    /**
     * The memory of the runner's own that a restart gives back. On Linux it is its anonymous
     * memory, everything it allocated, from PHP's heap to SQLite's pages and the allocator's free
     * space, read from `/proc/self/smaps` without the program text it shares with the server,
     * whose share moves a few MB each time a task worker starts or ends. On Windows it is the
     * private memory the process has committed, which holds the same allocations, read through
     * kernel32. On macOS it is the physical footprint, which leaves the program text out too. Where
     * none of these can be read, as on a system that refuses FFI, it is the PHP heap,
     * `memory_get_usage(true)`, which misses what SQLite and the other libraries allocate. A runner reads the same measure
     * at its first look and after, because the first answer fixes which one, and a later look
     * that cannot read it compares the starting figure with itself, so it never restarts on a
     * figure it did not read.
     */
    private function ownMemory(): int
    {
        if ($this->measure === null || $this->measure === self::MEASURE_MAPPINGS) {
            $mappings = $this->processMemory->selfMappingTotals();
            if ($mappings !== null) {
                $this->measure = self::MEASURE_MAPPINGS;

                return $mappings['anonymous'];
            }
        }
        if ($this->measure === null || $this->measure === self::MEASURE_PRIVATE) {
            $private = ($this->privateBytes)();
            if ($private !== null) {
                $this->measure = self::MEASURE_PRIVATE;

                return $private;
            }
        }
        if ($this->measure === null || $this->measure === self::MEASURE_FOOTPRINT) {
            $reading = $this->processMemory->readSelf();
            if ($reading !== null && $reading['metric'] === MemoryMetric::Footprint) {
                $this->measure = self::MEASURE_FOOTPRINT;

                return $reading['bytes'];
            }
        }
        if ($this->measure !== null && $this->measure !== self::MEASURE_HEAP) {
            return (int) $this->memoryAtStart;
        }
        $this->measure = self::MEASURE_HEAP;

        return ($this->heapBytes)();
    }

    /** What the release gave back, or why it could not say, as the end of a clause. */
    private function freed(MemoryReclaimResult $result): string
    {
        if (!$result->wasMeasured()) {
            return ' (' . rtrim($result->note(), '.') . ')';
        }

        return sprintf(
            ', %s, from %s to %s',
            $this->byteFormatter->format($result->freedBytes()),
            $this->byteFormatter->format((int) $result->beforeBytes),
            $this->byteFormatter->format((int) $result->afterBytes),
        ) . ($result->allocatorTrimmed === null && $result->trimGap !== null ? ' (' . rtrim($result->trimGap->sentence(), '.') . ')' : '');
    }
}
