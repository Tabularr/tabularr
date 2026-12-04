<?php

declare(strict_types=1);

namespace App\ImageCache;

/**
 * One request's claim on finding out whether a catalog host answers.
 *
 * {@see IconCacheStore::claimHostProbe()} hands out three kinds. A held claim keeps an
 * exclusive lock until {@see release()}, so no other request connects to that host
 * meanwhile. A free claim holds nothing, because there is no lock to take, and its holder
 * fetches as it would without one. A refused claim says another request holds the lock and
 * when it took it.
 *
 * It exists because a host that drops packets holds every request that connects to it for
 * the whole connect timeout. A worker pool of two then waits on two icons, and every page
 * waits behind them.
 */
final class IconHostProbe
{
    /** @param resource|null $handle */
    private function __construct(
        private mixed         $handle,
        private readonly ?int $heldElsewhereSince,
    ) {}

    /** @param resource $handle An open file this request holds an exclusive lock on. */
    public static function held(mixed $handle): self
    {
        return new self($handle, null);
    }

    /** Nothing to hold, so nothing stops the fetch. */
    public static function free(): self
    {
        return new self(null, null);
    }

    /** @param int $since When the other request took the lock, as an `hrtime(true)` reading. */
    public static function heldElsewhere(int $since): self
    {
        return new self(null, $since);
    }

    /**
     * Whether another request holds the lock, which leaves this claim nothing to fetch with.
     *
     * @phpstan-assert-if-true !null $this->heldElsewhereSince()
     */
    public function isHeldElsewhere(): bool
    {
        return $this->heldElsewhereSince !== null;
    }

    /** When the other request took the lock, or null when this claim may fetch. */
    public function heldElsewhereSince(): ?int
    {
        return $this->heldElsewhereSince;
    }

    /** Lets the next request connect. Safe to call on any claim, and more than once. */
    public function release(): void
    {
        if (!is_resource($this->handle)) {
            return;
        }

        @flock($this->handle, LOCK_UN);
        @fclose($this->handle);
        $this->handle = null;
    }
}
