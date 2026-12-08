<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Connections\Registry\Connection;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use Override;

/**
 * The orders of a server read through another {@see MediaServerShowOrders}, with the time each
 * kind of read took, so the Set Episode Order in Media Servers dialog writes the steps of a series' read to
 * the debug log. It asks nothing the orders it wraps would not ask.
 */
final class TimedShowOrders implements MediaServerShowOrders
{
    /** @var array<string, float> milliseconds by the method that took them */
    private array $spent = [];

    /** How many seasons the reads of an order listed, which is how many requests they asked the metadata service for each season. */
    private int $seasons = 0;

    public function __construct(
        private readonly MediaServerShowOrders $orders,
        private readonly MonotonicClock $clock,
    ) {}

    #[Override]
    public function types(): array
    {
        return $this->orders->types();
    }

    #[Override]
    public function numbersEpisodesByFile(): bool
    {
        return $this->orders->numbersEpisodesByFile();
    }

    #[Override]
    public function serverId(Connection $connection, string $baseUrl): Result
    {
        return $this->timed(__FUNCTION__, fn(): Result => $this->orders->serverId($connection, $baseUrl));
    }

    #[Override]
    public function shows(Connection $connection, string $baseUrl, array $remoteIds): Result
    {
        return $this->timed(__FUNCTION__, fn(): Result => $this->orders->shows($connection, $baseUrl, $remoteIds));
    }

    #[Override]
    public function fingerprints(Connection $connection, string $baseUrl, array $remoteIds): Result
    {
        return $this->timed(__FUNCTION__, fn(): Result => $this->orders->fingerprints($connection, $baseUrl, $remoteIds));
    }

    #[Override]
    public function episodes(Connection $connection, string $baseUrl, ServerShow $show): Result
    {
        return $this->timed(__FUNCTION__, fn(): Result => $this->orders->episodes($connection, $baseUrl, $show));
    }

    #[Override]
    public function inOrder(Connection $connection, string $baseUrl, ServerShow $show, string $orderId): Result
    {
        $listed = $this->timed(__FUNCTION__, fn(): Result => $this->orders->inOrder($connection, $baseUrl, $show, $orderId));
        if ($listed->isSuccess()) {
            $this->seasons += count(array_unique(array_map(static fn(ServerEpisode $episode): int => $episode->season, $listed->getValue())));
        }

        return $listed;
    }

    #[Override]
    public function setOrder(Connection $connection, string $baseUrl, ServerShow $show, string $orderId): Result
    {
        return $this->timed(__FUNCTION__, fn(): Result => $this->orders->setOrder($connection, $baseUrl, $show, $orderId));
    }

    #[Override]
    public function updating(Connection $connection, string $baseUrl, ServerShow $show): Result
    {
        return $this->timed(__FUNCTION__, fn(): Result => $this->orders->updating($connection, $baseUrl, $show));
    }

    #[Override]
    public function refresh(Connection $connection, string $baseUrl, ServerShow $show): Result
    {
        return $this->timed(__FUNCTION__, fn(): Result => $this->orders->refresh($connection, $baseUrl, $show));
    }

    /** The milliseconds the reads of one method took together, 0 for a method never called. */
    public function spent(string $method): float
    {
        return $this->spent[$method] ?? 0.0;
    }

    /** The milliseconds every read took together. */
    public function total(): float
    {
        return array_sum($this->spent);
    }

    /** How many seasons the reads of an order listed. */
    public function seasons(): int
    {
        return $this->seasons;
    }

    /**
     * @template T
     * @param \Closure(): Result<T> $read
     * @return Result<T>
     */
    private function timed(string $method, \Closure $read): Result
    {
        $started = $this->clock->now();
        try {
            return $read();
        } finally {
            $this->spent[$method] = ($this->spent[$method] ?? 0.0) + ($this->clock->now() - $started) * 1000;
        }
    }
}
