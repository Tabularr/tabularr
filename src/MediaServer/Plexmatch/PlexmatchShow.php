<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

/** One series of a Plex server as it is now: its library, its own order, and the orders Plex lists for it. */
final readonly class PlexmatchShow
{
    /**
     * @param string $remoteId The server's id of it.
     * @param string $order The id of the order it sets for itself, '' when it follows its library.
     * @param list<array{id: string, name: string, tmdb: string}> $orders Every order the server lists for it. `tmdb` is
     *        `aired`, an episode group's id, or '' for another provider's order.
     */
    public function __construct(public string $remoteId, public string $libraryKey, public string $order, public array $orders) {}
}
