<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

/** One library of series of a Plex server, as far as a `.plexmatch` depends on it. */
final readonly class PlexmatchLibrary
{
    /**
     * @param bool $readsNfo Whether it reads NFO files, which a line turns off for its file.
     * @param string $defaultOrder The id of the order its series follow when they set none.
     */
    public function __construct(public string $key, public string $title, public bool $readsNfo, public string $defaultOrder) {}
}
