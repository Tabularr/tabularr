<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Config\Config;
use App\Core\Background\BackgroundDuty;
use App\Core\Background\DutyThatRecyclesTheRunner;
use App\Core\Background\DutyWithBacklog;
use App\Core\Diagnostics\MemoryReclaimer;
use App\Core\Diagnostics\MemoryReclaimResult;
use App\Core\Diagnostics\ProcessMemoryReader;
use App\Core\Diagnostics\RunnerReleaseRequest;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Tasks\Jobs\TaskJobRepository;
use Override;

/**
 * Gives the background runner's memory back once the runner has been idle for the idle window,
 * and whenever a person presses Release Cached Memory: it lets go of the runner's cache, and
 * when the runner still holds noticeably more than it did when it started, it restarts it.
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
 * The runner is idle while no job runs or waits in the queue, which covers every library scan,
 * no job came and went since its last look, and no duty that works inside the runner has work in
 * hand, which each such duty answers through {@see DutyWithBacklog}. Once that has held for
 * `memory.auto_release_idle_minutes`, the release runs once: `PRAGMA shrink_memory` on the
 * runner's connection, which covers `runtime.db` attached to it, PHP's cycle collection and
 * block cache, and the allocator trim. It runs again only after the runner was busy and then idle
 * for another window, so the runner restarts at most once for each idle stretch.
 * `memory.auto_release_enabled` turns the idle release and the restart off, as it does the web
 * tier's.
 *
 * A runner restarts only after it has been busy at least once, so its successor, which starts
 * idle, never restarts again before it has worked, and only when it holds the margin more than at
 * its first look, which a runner that has done little since its start does not.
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
     * release restarts it. On a Debian 13 guest with a copy of a large library the runner held
     * 98.9 MB of anonymous memory idle, 104.4 MB after a Library Scan of every library, 94.4 MB
     * right after its release and 104.4 MB again ten seconds later, so a scan leaves it within the
     * release's own swing of about 10 MB, while a production runner was seen at 161.7 MB. The
     * margin is twice that swing and more, so a runner restarts only when it holds what a restart
     * gives back.
     */
    public const int RESTART_MARGIN_BYTES = 24 * 1048576;

    private ?float $lastTick = null;

    /** When the runner was last seen busy, by the monotonic clock, which starts as its start. */
    private float $lastBusyAt;

    /** Whether the idle release already ran since the runner was last busy. */
    private bool $releasedSinceBusy = false;

    /** The newest job ID the last look saw, so a job that came and went between looks counts. */
    private ?int $seenJobId = null;

    /** The request time already answered, so an old request does not release again. */
    private ?int $answeredRequestAt;

    /** The runner's own memory at its first look, once every duty had run once, read after a release. */
    private ?int $memoryAtStart = null;

    /** Whether the runner was busy at any look since it started. */
    private bool $workedSinceStart = false;

    /** Why the runner restarts after this pass, once the duty decided it does. */
    private ?string $recycleReason = null;

    /** @var \Closure(): int */
    private readonly \Closure $heapBytes;

    /** Whether the runner's own memory is read from its anonymous mappings, or else its PHP heap. */
    private ?bool $readsMappings = null;

    /**
     * @param list<DutyWithBacklog> $dutiesWithBacklog The runner's duties that work in its own process.
     * @param ProcessMemoryReader $processMemory Reads the runner's anonymous memory where
     *        `/proc/self/smaps` can be read.
     * @param ?\Closure(): int $heapBytes The PHP heap the process holds, `memory_get_usage(true)`
     *        by default, read where the mappings cannot be. A test passes its own, because a test
     *        process's heap says nothing.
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
        ?\Closure                             $heapBytes = null,
    ) {
        $this->heapBytes = $heapBytes ?? static fn(): int => memory_get_usage(true);
        $this->lastBusyAt = $this->clock->now();
        // A request made before this runner started was answered by the runner before it, or
        // asked of a process that no longer holds anything.
        $this->answeredRequestAt = $this->request->askedAt();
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

        $askedAt = $this->request->askedAt();
        $asked = $askedAt !== null && ($this->answeredRequestAt === null || $askedAt > $this->answeredRequestAt);
        $busy = $this->isBusy();
        if ($busy) {
            $this->lastBusyAt = $now;
            $this->releasedSinceBusy = false;
            $this->workedSinceStart = true;
        }

        if ($asked) {
            $this->answeredRequestAt = $askedAt;
            $this->release('Release Cached Memory', $busy);

            return Result::success();
        }
        if ($busy || $this->releasedSinceBusy || !$this->config->settingBool('memory.auto_release_enabled')) {
            return Result::noOp();
        }
        if ($now - $this->lastBusyAt < $this->config->settingInt('memory.auto_release_idle_minutes') * 60) {
            return Result::noOp();
        }

        $this->releasedSinceBusy = true;
        $this->release('Idle release', false);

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
     */
    private function release(string $cause, bool $busy): void
    {
        $result = $this->memoryReclaimer->reclaim();
        $memory = $this->ownMemory();
        $grown = $memory - (int) $this->memoryAtStart;
        $held = sprintf(
            'It holds %s of %s, %s more than when it started',
            $this->byteFormatter->format($memory),
            $this->readsMappings === true ? 'memory of its own' : 'PHP memory',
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

        $this->logger->info(sprintf(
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
     * The memory of the runner's own that a restart gives back: its anonymous memory, everything
     * it allocated, from PHP's heap to SQLite's pages and the allocator's free space, read from
     * `/proc/self/smaps` without the program text it shares with the server, whose share moves a
     * few MB each time a task worker starts or ends. Where that cannot be read, on Windows and
     * macOS, it is the PHP heap, `memory_get_usage(true)`. A runner reads the same measure at
     * its first look and after, because the first answer fixes which one.
     */
    private function ownMemory(): int
    {
        if ($this->readsMappings !== false) {
            $mappings = $this->processMemory->selfMappingTotals();
            if ($mappings !== null) {
                $this->readsMappings = true;

                return $mappings['anonymous'];
            }
            if ($this->readsMappings === true) {
                // A runner that read its mappings once compares against that figure only.
                return (int) $this->memoryAtStart;
            }
            $this->readsMappings = false;
        }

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
