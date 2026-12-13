<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

/**
 * What the reads Set Episode Order makes soon after its change found, series by series, which the
 * run's closing line and toast say: the series the server showed in the new order by then, and the
 * series whose follow-up the read a minute after the change stopped, because the server still
 * showed the same files otherwise, each with the sentence the follow-up keeps for them.
 */
final readonly class OrderSoonReads
{
    /**
     * @param list<int> $shown The series whose wait ended with every file shown in the new order.
     * @param array<int, string> $stopped The sentence that names the files the server still shows
     *                                    otherwise, by the title of each series whose follow-up stopped.
     */
    public function __construct(
        public array $shown = [],
        public array $stopped = [],
    ) {}
}
