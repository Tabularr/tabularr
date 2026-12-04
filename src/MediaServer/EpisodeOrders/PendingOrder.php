<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

/** One series a run is to set, as the server answered when the run began. */
final readonly class PendingOrder
{
    /**
     * @param non-empty-list<ServerShow> $shows The series in every library of the server.
     * @param string $orderId The order it is to follow, '' for the library's.
     */
    public function __construct(
        public OrderTarget $target,
        public array $shows,
        public string $orderId,
    ) {}
}
