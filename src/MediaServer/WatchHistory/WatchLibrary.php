<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

/** One movie or series library of a media server, as one account sees it. */
final readonly class WatchLibrary
{
    /** @param int $itemType What the server calls the kind of item that carries a state, 0 where it needs none. */
    public function __construct(public string $id, public string $name, public int $itemType = 0) {}
}
