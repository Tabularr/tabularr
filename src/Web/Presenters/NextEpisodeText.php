<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\DateFormatter;
use App\Core\Utils\ListWords;
use App\MetadataProvider\NextEpisode\NextEpisode;
use App\MetadataProvider\NextEpisode\NextEpisodeFit;

/**
 * The sentence that warns of a series' next episode, where a media server will not match it by
 * the number it airs as, which the Order tab and the series' card on Episode Matching both show.
 */
final class NextEpisodeText
{
    /**
     * @param DateFormatter $dates The request's, so the day follows the date format of Settings.
     * @param list<string> $servers The names of the media server types that show the series.
     */
    public static function sentence(NextEpisode $episode, DateFormatter $dates, array $servers): string
    {
        $airs = sprintf('The next episode airs %s as %s.', $dates->onDay($episode->date), $episode->number);
        $there = $episode->fit === NextEpisodeFit::Missing
            ? $episode->order . ' does not list it'
            : sprintf('%s has it at %s', $episode->order, $episode->place);

        return $airs . ' ' . $there . ($servers === [] ? '.' : sprintf(', so %s will not match it by that number.', ListWords::joined($servers)));
    }
}
