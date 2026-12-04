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
     * An agreeing name or id makes it right, and an id is no proof where the name and the date
     * contradict it. What the guard calls another episode is another one here.
     */
    public static function of(?HeldEpisode $held, ?ServerEpisode $shown): self
    {
        if ($shown === null || !$shown->matched()) {
            return self::Unmatched;
        }
        if ($held === null) {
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
        $episode = new ShownEpisode(0, $contradicts, false, $shown->title, $shown->date, $held->names, $held->dates, null);

        return match (true) {
            $episode->kind() === ShownEpisodeKind::Another => self::Another,
            $episode->nameAgrees()                         => self::Right,
            $agrees && !($episode->nameContradicts() && $episode->dateContradicts()) => self::Right,
            default                                        => self::Unknown,
        };
    }
}
