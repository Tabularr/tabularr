<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

/**
 * One update of an item's metadata that a media server lists as under way, such as the update Plex
 * makes of a series by itself after its order changes.
 */
final readonly class ServerActivity
{
    /**
     * @param string $id The server's id of the update, which stays the same until it is done.
     * @param string $title What the server calls the work, such as "Updating Metadata".
     * @param string $subtitle The item it works on, as the server names it, such as "7th Heaven S02".
     * @param bool $ofShow Whether it is an update of the show the caller asked about.
     */
    public function __construct(
        public string $id,
        public string $title,
        public string $subtitle,
        public bool $ofShow,
    ) {}
}
