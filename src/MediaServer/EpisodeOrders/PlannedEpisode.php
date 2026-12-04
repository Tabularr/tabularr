<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Library\EpisodeGuard\HeldEpisode;

/** One file's episode before and after an order change. */
final readonly class PlannedEpisode
{
    public ShownAs $shownNow;

    public ShownAs $shownThen;

    public OrderResult $result;

    /**
     * @param HeldEpisode|null $held What the app knows the file holds.
     * @param ServerEpisode|null $then What the order has at the file's number.
     * @param list<string> $origins The server's ids of the items whose watch marks it has afterward,
     *                              its own alone where the marks stay.
     */
    public function __construct(
        public ServerEpisode $now,
        public ?HeldEpisode $held,
        public ?ServerEpisode $then,
        public array $origins,
    ) {
        $this->shownNow = ShownAs::of($held, $now);
        $this->shownThen = ShownAs::of($held, $then);
        $this->result = OrderResult::of($this->shownNow, $this->shownThen);
    }

    /** Whether Plex shows another episode for it afterward. */
    public function changes(): bool
    {
        return ($this->then !== null && $this->then->matched() ? $this->then->guid : '') !== ($this->now->matched() ? $this->now->guid : '');
    }

    /** Whether its watch marks move or another file's join them. */
    public function mixes(): bool
    {
        return $this->origins !== [$this->now->remoteId];
    }
}
