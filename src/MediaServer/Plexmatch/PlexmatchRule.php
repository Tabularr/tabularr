<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

/**
 * Why a series gets no `.plexmatch`, in the order {@see PlexmatchDecider} asks: no Plex library
 * holds it, a library reads NFO files, the libraries show it in different orders, the order Plex
 * shows it in has every file at its own number, Plex lists another order that does, the order is
 * not TMDB's, or an order is not counted. The decider and an Episode Matching card both ask it,
 * so the card never offers a file the decider would refuse.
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
            $facts->currentFits === true => PlexmatchDecision::refused(PlexmatchRefusal::OrderFits, $facts->currentName),
            $facts->fittingListed !== '' => PlexmatchDecision::refused(PlexmatchRefusal::AnotherOrderFits, $facts->fittingListed),
            !$facts->currentIsTmdb       => PlexmatchDecision::refused(PlexmatchRefusal::NotTmdbOrder, $facts->currentName),
            $facts->unread               => PlexmatchDecision::refused(PlexmatchRefusal::OrdersUnread),
            default                      => null,
        };
    }
}
