<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

use App\Core\Utils\TitleYear;

/**
 * The sentence of the toast that one subtitle Bazarr downloaded raises, such as "Bazarr
 * downloaded English subtitles for Copper Valley (2019), Season 2, Episode 3.", which names the
 * language when the subtitle has one, and the season and the episode when it belongs to one.
 */
final class BazarrArrivalSentence
{
    /** @param string $languageName the subtitle's language as a person reads it, or '' when it has none */
    public static function of(NewSubtitleListing $listing, string $languageName): string
    {
        $what = $languageName === '' ? 'subtitles' : $languageName . ' subtitles';
        $where = TitleYear::name($listing->title, $listing->year);
        if ($listing->season !== null) {
            $where .= ', Season ' . $listing->season;
            if ($listing->episode !== null) {
                $where .= ', Episode ' . $listing->episode;
            }
        }

        return 'Bazarr downloaded ' . $what . ' for ' . $where . '.';
    }
}
