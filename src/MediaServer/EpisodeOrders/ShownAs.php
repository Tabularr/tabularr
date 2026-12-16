<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Library\EpisodeGuard\HeldEpisode;
use App\Library\EpisodeGuard\ShownEpisode;
use App\Library\EpisodeGuard\ShownEpisodeKind;

/** How a media server shows a file, beside what the app knows the file holds. */
enum ShownAs: string
{
    case Right = 'right';
    case Another = 'another';
    case Unmatched = 'unmatched';

    /** Nothing says whether it is right. */
    case Unknown = 'unknown';

    /**
     * An agreeing name makes it right, and so does an agreeing id where the name a server shows is no
     * other episode's of the series and the name and the date do not both contradict it. A name of
     * another episode beside an agreeing id leaves it not known, because one of them is wrong. What
     * the wrong episode guard calls another episode is another one here, judged from what
     * {@see \App\Library\EpisodeGuard\HeldEpisodeRepository} reads by the guard's rules, so the
     * files a change shows wrong afterward are the files the guard counts once it is set. An episode
     * the server holds under no GUID of a provider is judged the same way where the server still tells
     * which episode it shows, by an ID such as IMDb's or by a title, and its title is right where it
     * holds a known name, as a file name Emby shows does, so the dialog judges it as a follow-up read does.
     * A file the server shows as the episode at the server's own number, by an ID a match proves for that
     * one, is another episode where Tabularr has the file elsewhere, {@see HeldEpisode::isShownAsNumbered()}.
     * An episode the server says nothing of, {@see ServerEpisode::tellsNothing()}, is not known.
     */
    public static function of(?HeldEpisode $held, ?ServerEpisode $shown): self
    {
        if ($shown === null || !$shown->identified()) {
            return $shown?->tellsNothing() === true ? self::Unknown : self::Unmatched;
        }
        // A file named for another episode than the one Sonarr has it under is not known until a person decides.
        if ($held === null || $held->disputed !== []) {
            return self::Unknown;
        }
        $agrees = false;
        $contradicts = false;
        foreach ($held->ids as $scheme => $known) {
            $ids = $shown->ids[$scheme] ?? [];
            $same = array_intersect($ids, $known) !== [];
            $agrees = $agrees || $same;
            $contradicts = $contradicts || ($ids !== [] && $known !== [] && !$same);
        }
        $episode = new ShownEpisode(0, $contradicts, false, $shown->title, $shown->date, $held->names, $held->dates, null, titleNamed: $held->titleNamed);

        return match (true) {
            $episode->kind() === ShownEpisodeKind::Another => self::Another,
            $episode->nameAgrees() || (!$shown->matched() && $shown->holdsName($held->names)) => self::Right,
            $held->isShownAsNumbered($shown->season, $shown->number, $shown->ids) => self::Another,
            $held->isSeriesName($shown->title)             => self::Unknown,
            $agrees && !($episode->nameContradicts() && $episode->dateContradicts()) => self::Right,
            default                                        => self::Unknown,
        };
    }
}
