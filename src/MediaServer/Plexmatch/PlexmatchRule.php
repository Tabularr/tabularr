<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

/**
 * Why a series gets no `.plexmatch`, in the order {@see PlexmatchDecider} asks: no Plex library
 * holds it or, for a series no Plex server lists yet, has a folder that holds its folder, a library
 * reads NFO files, the libraries show it in different orders, the order Plex
 * shows it in has every file at its own number and Plex shows every file right, the order is not
 * TMDB's, or an order is not counted. Another order Plex lists that has every file at its own
 * number is no reason, because the hints are written for the order Plex shows the series in. The
 * decider and an Episode Matching card both ask it, so the card never offers a file the decider
 * would refuse.
 *
 * Where the order Plex shows the series in has every file at its own number and Plex still shows
 * some files as the wrong episode, Plex lists those episodes at other numbers than the provider
 * does, so no order Plex lists places them right, and the decider plans lines for exactly those
 * files from Plex's own listing.
 */
final class PlexmatchRule
{
    /** The refusal the facts give, or null where the decider plans the file's lines. */
    public static function refusal(PlexmatchFacts $facts): ?PlexmatchDecision
    {
        return match (true) {
            $facts->places === 0         => PlexmatchDecision::refused(PlexmatchRefusal::NotInPlex),
            $facts->readsNfo             => PlexmatchDecision::refused(PlexmatchRefusal::ReadsNfo),
            $facts->ordersDiffer         => PlexmatchDecision::refused(PlexmatchRefusal::OrdersDiffer),
            $facts->currentFits === true && $facts->shownWrong === 0 && $facts->notKnown > 0 => PlexmatchDecision::refused(PlexmatchRefusal::NotKnown, $facts->currentName),
            $facts->currentFits === true && $facts->shownWrong === 0 => PlexmatchDecision::refused(PlexmatchRefusal::OrderFits, $facts->currentName),
            $facts->currentFits === true => null,
            !$facts->currentIsTmdb       => PlexmatchDecision::refused(PlexmatchRefusal::NotTmdbOrder, $facts->currentName),
            $facts->unread               => PlexmatchDecision::refused(PlexmatchRefusal::OrdersUnread),
            default                      => null,
        };
    }
}
