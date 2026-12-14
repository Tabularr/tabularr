<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Config\Config;
use App\Core\Background\BackgroundDuty;
use App\Core\Background\DutyWithBacklog;
use App\Core\Diagnostics\MemoryReclaimer;
use App\Core\Diagnostics\MemoryReclaimResult;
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
 * Gives the background runner's own cached memory back once the runner has been idle for the
 * idle window, and whenever a person presses Release Cached Memory.
 *
 * {@see IdleMemoryReleaser} reaches the web workers only, and the runner is a process of its
 * own, which keeps the SQLite pages its duties read until it recycles at its memory cap or after
 * a day. This gives back those pages and what the allocator trim reaches, about 10 MB on a large
 * library, and the runner's next passes read most of it back. The PHP heap its code holds stays
 * until a recycle, so this is not what made an idle runner hold about twice its usual memory.
 *
 * The runner is idle while no job runs or waits in the queue, which covers every library scan,
 * no job came and went since its last look, and no duty that works inside the runner has work in
 * hand, which each such duty answers through {@see DutyWithBacklog}. Once that has held for `memory.auto_release_idle_minutes`, the
 * release runs once, through {@see MemoryReclaimer}: `PRAGMA shrink_memory` on the runner's
 * connection, which covers `runtime.db` attached to it, PHP's cycle collection and block cache,
 * and the allocator trim. It runs again only after the runner was busy and then idle for another
 * window. `memory.auto_release_enabled` turns the idle release off, as it does the web tier's.
 *
 * The release runs between passes, never inside a duty, and costs only the next reads of the
 * pages it dropped, which the operating system's file cache still holds. A job runs in a task
 * worker of its own, so a release never touches the memory of a run.
 *
 * Release Cached Memory reaches the runner through {@see RunnerReleaseRequest}, because the web
 * worker that serves the button cannot reach into this process. A request releases at the next
 * look, whatever the runner is doing, because a person asked for it.
 */
final class RunnerMemoryReleaseDuty implements BackgroundDuty
{
    /** How often the duty looks, which is also how soon a person's request is answered. */
    private const int TICK_SECONDS = 10;

    private ?float $lastTick = null;

    /** When the runner was last seen busy, by the monotonic clock, which starts as its start. */
    private float $lastBusyAt;

    /** Whether the idle release already ran since the runner was last busy. */
    private bool $releasedSinceBusy = false;

    /** The newest job id the last look saw, so a job that came and went between looks counts. */
    private ?int $seenJobId = null;

    /** The request time already answered, so an old request does not release again. */
    private ?int $answeredRequestAt;

    /**
     * @param list<DutyWithBacklog> $dutiesWithBacklog The runner's duties that work in its own process.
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
    ) {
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

        $askedAt = $this->request->askedAt();
        if ($askedAt !== null && ($this->answeredRequestAt === null || $askedAt > $this->answeredRequestAt)) {
            $this->answeredRequestAt = $askedAt;
            $this->logRelease('The background runner released its cached memory when asked', $this->memoryReclaimer->reclaim());

            return Result::success();
        }

        if ($this->isBusy()) {
            $this->lastBusyAt = $now;
            $this->releasedSinceBusy = false;

            return Result::noOp();
        }

        if ($this->releasedSinceBusy || !$this->config->settingBool('memory.auto_release_enabled')) {
            return Result::noOp();
        }
        if ($now - $this->lastBusyAt < $this->config->settingInt('memory.auto_release_idle_minutes') * 60) {
            return Result::noOp();
        }

        $this->releasedSinceBusy = true;
        $this->logRelease('Idle release: the background runner released its cached memory', $this->memoryReclaimer->reclaim());

        return Result::success();
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}

    /**
     * Whether a job runs or waits, a job came and went since the last look, or a duty has work
     * in hand. A look comes every ten seconds and most scheduled system tasks end in under one,
     * so the active count alone misses them, and the newest job id catches them. A count the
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

    private function logRelease(string $what, MemoryReclaimResult $result): void
    {
        $this->logger->info(
            $result->wasMeasured()
                ? sprintf(
                    '%s: %s, from %s to %s.',
                    $what,
                    $this->byteFormatter->format($result->freedBytes()),
                    $this->byteFormatter->format((int) $result->beforeBytes),
                    $this->byteFormatter->format((int) $result->afterBytes),
                ) . ($result->allocatorTrimmed === null && $result->trimGap !== null ? ' ' . $result->trimGap->sentence() : '')
                : $what . '. ' . $result->note(),
            LogCategory::forClass(self::class),
        );
    }
}
