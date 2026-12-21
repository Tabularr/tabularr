<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

/**
 * What {@see PlexmatchRule} decides a series' `.plexmatch` by: the Plex libraries that hold the
 * series, the order they show it in, whether it fits the files, and whether every order Plex lists
 * is counted. The decider
 * gathers it from what each Plex server says of the series now, and an Episode Matching card from
 * what Tabularr stored of the same servers, so the card offers Write .plexmatch Files only where
 * the decider would write the file.
 */
final readonly class PlexmatchFacts
{
    /**
     * @param int $places The Plex libraries that hold the series, or, for a series no Plex server lists yet, those whose folder holds its folder.
     * @param bool $readsNfo Whether one of those libraries reads NFO files.
     * @param bool $ordersDiffer Whether two of them show the series in different orders.
     * @param bool|null $currentFits Whether every file is at its own number in the order Plex shows the series in, or null when that is not counted.
     * @param string $currentName What Plex calls the order it shows the series in.
     * @param bool $currentIsTmdb Whether the order Plex shows the series in is one of TMDB's, whose numbers a line holds.
     * @param bool $unread Whether an order Plex lists, or the stored members of the order it shows the series in, are not counted.
     * @param int $shownWrong How many files the Plex libraries that hold the series show as the wrong episode or as no episode.
     * @param int $notKnown How many of the other files those libraries hold Tabularr cannot tell, as the In Plex cell of an
     *                      Episode Matching card counts them, because no match proves which episode the file holds.
     */
    public function __construct(
        public int $places,
        public bool $readsNfo,
        public bool $ordersDiffer,
        public ?bool $currentFits,
        public string $currentName,
        public bool $currentIsTmdb,
        public bool $unread,
        public int $shownWrong = 0,
        public int $notKnown = 0,
    ) {}
}
