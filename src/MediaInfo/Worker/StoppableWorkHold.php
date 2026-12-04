<?php

declare(strict_types=1);

namespace App\MediaInfo\Worker;

use App\Core\Utils\MonotonicClock;

/**
 * A {@see WorkHold} that holds every file once its run is asked to stop, and otherwise the
 * files its inner hold holds, so a {@see MediaInfoReadPool} run ends the reads that run and
 * starts no more when a person cancels or a library scan starts.
 *
 * The pool asks the hold many times a second, and asking whether to stop can be a database
 * question, so the stop is asked at most once every {@see ASK_EVERY_SECONDS}, and once more
 * whenever {@see stopsNow()} is called. A stop, once asked, stays.
 */
final class StoppableWorkHold implements WorkHold
{
    /** How often the pool's questions ask whether to stop, at most, in seconds. */
    public const float ASK_EVERY_SECONDS = 1.0;

    private bool $stopped = false;

    private ?float $askedAt = null;

    /**
     * @param \Closure(string): bool $innerHolds Whether the inner hold holds a file.
     * @param \Closure(): int $innerVersion The inner hold's version.
     * @param \Closure(): bool $stopRequested Whether the run is to stop now.
     * @param \Closure(): float $now The monotonic time in seconds.
     */
    private function __construct(
        private readonly \Closure $innerHolds,
        private readonly \Closure $innerVersion,
        private readonly \Closure $stopRequested,
        private readonly \Closure $now,
    ) {}

    /**
     * A hold over `$inner` that holds every file once `$stopRequested` answers true.
     *
     * @param \Closure(): bool $stopRequested
     */
    public static function over(WorkHold $inner, \Closure $stopRequested, MonotonicClock $clock): self
    {
        return new self($inner->holds(...), $inner->version(...), $stopRequested, $clock->now(...));
    }

    /**
     * The inner hold's version, doubled, and one more once stopped, so it changes when either
     * hold grows.
     */
    #[\Override]
    public function version(): int
    {
        $this->askWhenDue();

        return ($this->innerVersion)() * 2 + ($this->stopped ? 1 : 0);
    }

    #[\Override]
    public function holds(string $filePath): bool
    {
        $this->askWhenDue();

        return $this->stopped || ($this->innerHolds)($filePath) === true;
    }

    /** Whether the run is to stop, asked now whatever the last question was. */
    public function stopsNow(): bool
    {
        if (!$this->stopped) {
            $this->ask();
        }

        return $this->stopped;
    }

    private function askWhenDue(): void
    {
        if (!$this->stopped && ($this->askedAt === null || ($this->now)() - $this->askedAt >= self::ASK_EVERY_SECONDS)) {
            $this->ask();
        }
    }

    private function ask(): void
    {
        $this->askedAt = ($this->now)();
        $this->stopped = ($this->stopRequested)() === true;
    }
}
