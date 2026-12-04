<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\SettingsRegistry;
use Closure;

/**
 * Spaces one provider's requests at least one {@see REQUESTS_PER_SECOND} slot apart, and a batch sent
 * at once as many slots as it holds requests, across every process of this Tabularr that asks it.
 * A batch also waits until the second before it goes out holds room for all of its requests, because
 * a batch goes out at once at the start of its slots, so a batch of 12 followed 0.6 s later by a batch
 * of 20 put 32 requests into one second. The times the latest {@see REQUESTS_PER_SECOND} requests go
 * out are kept beside the next free slot for that.
 *
 * A scan's provider lane, a web worker that searches for Review Matches, and the connection monitor
 * each ask the same provider, so a limit kept in one process let two of them reach TMDB's 40 a
 * second together. With a turn file the processes take their slots from one shared schedule: each
 * turn locks the file, reads when the next slot is free, writes the slot after its own, and lets go
 * before it sleeps, so a process that waits holds no other process up. A turn tries the lock without
 * blocking, every {@see SettingsRegistry::METADATA_PROVIDER_TURN_LOCK_RETRY_MICROSECONDS}, because
 * a blocking lock on an NFS share is retried with NFS's own back-off, which held one turn of a lab
 * guest for 30.6 s. After {@see SettingsRegistry::METADATA_PROVIDER_TURN_LOCK_WAIT_MICROSECONDS} it
 * takes its turn from this process's own schedule, as it does when the file cannot be opened. The
 * times are the system's monotonic clock, which every process on one machine shares. A time in the
 * file further ahead than any turn can reserve, as after a restart of the machine that started the
 * clock over, is read as none. Without a turn file, or when the file cannot be opened, the limiter keeps the schedule in
 * this process alone, as tests and a read-only runtime folder do.
 */
final class MetadataProviderRateLimiter
{
    /**
     * Half of TMDB's documented ceiling near 40 a second, which leaves room for TMDB's own rounding.
     * TheTVDB documents no limit, and 2,748 requests at this rate drew no 429 on 2026-11-14.
     */
    public const int REQUESTS_PER_SECOND = 20;

    /** The longest a pause for a 429 or a batch can reserve ahead, in microseconds, past which a stored time is stale. */
    private const int LONGEST_AHEAD = 120_000_000;

    /** When the next request may go, in monotonic microseconds, or null before the first. */
    private ?int $nextFreeAt = null;

    /** @var list<int> When the latest requests went or go out, oldest first, at most {@see REQUESTS_PER_SECOND}. */
    private array $sent = [];

    /**
     * @param Closure(): int $now Monotonic microseconds.
     * @param Closure(int): void $sleep Sleeps for the given number of microseconds.
     * @param string|null $turnFile The file the processes share the schedule in, or null for this process alone.
     */
    public function __construct(
        private readonly Closure $now,
        private readonly Closure $sleep,
        private readonly ?string $turnFile = null,
    ) {}

    /** Waits out whatever remains of the gap since the previous turn, then takes this one. */
    public function waitTurn(): void
    {
        $this->waitTurns(1);
    }

    /**
     * Waits until the slots taken so far have passed, and until the second before holds room for
     * `$count` more requests, then takes `$count` slots for a batch that goes out at once. The next
     * turn waits for all of them, so a batch keeps the rate, and no second holds more than
     * {@see REQUESTS_PER_SECOND} requests. A batch larger than that waits for an empty second.
     */
    public function waitTurns(int $count): void
    {
        $count = max(1, $count);
        $gap = $count * intdiv(1_000_000, self::REQUESTS_PER_SECOND);
        $start = 0;
        $this->reserve(static function (?int $nextFreeAt, array $sent, int $now) use ($gap, $count, &$start): array {
            $start = $nextFreeAt === null ? $now : max($now, $nextFreeAt);
            $room = max(0, self::REQUESTS_PER_SECOND - $count);
            if (count($sent) > $room) {
                // The request that must have left the second before this batch goes out.
                $start = max($start, $sent[count($sent) - $room - 1] + 1_000_000);
            }
            $sent = [...$sent, ...array_fill(0, $count, $start)];

            return [$start + $gap, array_slice($sent, -self::REQUESTS_PER_SECOND)];
        });
        // The clock is read again once the file is closed, so the time a slow share took is not slept again.
        $left = $start - ($this->now)();
        if ($left > 0) {
            ($this->sleep)($left);
        }
    }

    /**
     * Waits the seconds a 429 asked for before the retry takes its turn, and holds every other
     * process's turns back as long, because the provider counts the requests of them all.
     */
    public function pause(int $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }
        $this->reserve(static fn(?int $nextFreeAt, array $sent, int $now): array => [max($now + $seconds * 1_000_000, $nextFreeAt ?? 0), $sent]);
        ($this->sleep)($seconds * 1_000_000);
    }

    /**
     * Moves the time the next slot is free, in the turn file under its lock when there is one, and in
     * this process otherwise. The clock is read once the
     * lock is held, because a turn can wait for another process's turn to let go of the file, and a
     * time read before that wait would place this turn's slot too early by the whole wait.
     *
     * The file holds the next free time, then the times of the latest requests, each separated by
     * a space.
     *
     * @param Closure(?int, list<int>, int): array{int, list<int>} $next the new time and the new
     *        request times from the current ones, null when no time is known, and the clock
     */
    private function reserve(Closure $next): void
    {
        $handle = $this->turnFile === null ? false : @fopen($this->turnFile, 'c+b');
        if ($handle === false || !self::lock($handle)) {
            if ($handle !== false) {
                fclose($handle);
            }
            $now = ($this->now)();
            [$this->nextFreeAt, $this->sent] = $next(self::fresh($this->nextFreeAt, $now), self::freshSent($this->sent, $now), $now);

            return;
        }
        $now = ($this->now)();
        $stored = preg_split('/\s+/', trim((string) stream_get_contents($handle))) ?: [];
        $times = [];
        foreach ($stored as $token) {
            $times[] = preg_match('/^\d{1,19}$/', $token) === 1 ? (int) $token : null;
        }
        $known = $times[0] ?? null;
        [$this->nextFreeAt, $this->sent] = $next(
            self::fresh($known, $now),
            self::freshSent(array_values(array_filter(array_slice($times, 1), is_int(...))), $now),
            $now,
        );
        $text = implode(' ', [$this->nextFreeAt, ...$this->sent]);
        // A failed write leaves the file as it was, so the next turn reads an earlier time and waits less, never longer.
        if (ftruncate($handle, 0) && rewind($handle)) {
            @fwrite($handle, $text);
            @fflush($handle);
        }
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /**
     * Takes the turn file's lock, trying it without blocking until
     * {@see SettingsRegistry::METADATA_PROVIDER_TURN_LOCK_WAIT_MICROSECONDS} has passed.
     *
     * @param resource $handle
     */
    private static function lock($handle): bool
    {
        $until = hrtime(true) + SettingsRegistry::METADATA_PROVIDER_TURN_LOCK_WAIT_MICROSECONDS * 1_000;
        while (!flock($handle, LOCK_EX | LOCK_NB)) {
            if (hrtime(true) >= $until) {
                return false;
            }
            usleep(SettingsRegistry::METADATA_PROVIDER_TURN_LOCK_RETRY_MICROSECONDS);
        }

        return true;
    }

    /**
     * The stored request times that are not further ahead than any turn reserves, oldest first, so a
     * time left from before a restart of the machine holds no turn back.
     *
     * @param list<int> $sent
     * @return list<int>
     */
    private static function freshSent(array $sent, int $now): array
    {
        $fresh = array_values(array_filter($sent, static fn(int $at): bool => $at - $now <= self::LONGEST_AHEAD));
        sort($fresh);

        return $fresh;
    }

    /** A stored time, or null when it is none or lies further ahead than any turn reserves. */
    private static function fresh(?int $nextFreeAt, int $now): ?int
    {
        return $nextFreeAt !== null && $nextFreeAt - $now > self::LONGEST_AHEAD ? null : $nextFreeAt;
    }
}
