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
     * Whether Tabularr cannot tell which episode the server shows for the file afterward, because the
     * server numbers each episode by its file, as Jellyfin and Emby do, and the provider's order lists
     * no episode at the file's number. Such a server may still show the right episode, from another
     * source of its own, so the file is not known rather than unmatched.
     */
    public bool $unlisted;

    /**
     * @param HeldEpisode|null $held What the app knows the file holds.
     * @param ServerEpisode|null $then What the order has at the file's number.
     * @param list<string> $origins The server's ids of the items whose watch marks it has afterward,
     *                              its own alone where the marks stay.
     * @param bool $byFile Whether the server numbers each episode by its file, so `$then` comes from
     *                     the provider's order rather than from the server's own list.
     */
    public function __construct(
        public ServerEpisode $now,
        public ?HeldEpisode $held,
        public ?ServerEpisode $then,
        public array $origins,
        bool $byFile = false,
    ) {
        $this->unlisted = $byFile && $then === null;
        $this->shownNow = ShownAs::of($held, $now);
        $this->shownThen = $this->unlisted ? ShownAs::Unknown : ShownAs::of($held, $then);
        $this->result = OrderResult::of($this->shownNow, $this->shownThen);
    }

    /**
     * Whether the server shows another episode for it afterward, which is not known for a file
     * {@see $unlisted} names. It is the episode it shows now where {@see ServerEpisode::isSameAs()}
     * says so, as the follow-up read after the change judges it.
     */
    public function changes(): bool
    {
        return !$this->unlisted && !$this->now->isSameAs($this->then);
    }

    /** Whether its watch marks move or another file's join them. */
    public function mixes(): bool
    {
        return $this->origins !== [$this->now->remoteId];
    }
}
