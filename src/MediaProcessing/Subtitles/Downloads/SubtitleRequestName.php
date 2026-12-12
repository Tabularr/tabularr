<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Core\Utils\TitleYear;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;

/**
 * The name the toast of a failed request to the subtitle manager gives its subtitle, such as "the
 * English subtitle file ending in .en.hi.srt of Copper Valley (2019), Season 2, Episode 3", so
 * two failures at once are told apart. It names the language when the subtitle has one, the end
 * of the file name that the New Subtitles row shows after the video's name, or the whole file name
 * when the file is not named after its video, and the season and the episode when it belongs to one.
 */
final class SubtitleRequestName
{
    /**
     * @param string $languageName the subtitle's language as a person reads it, or '' when it has none
     * @param string $shownName    the file name after the video's name, or the whole file name
     */
    public static function of(NewSubtitleListing $listing, string $languageName, string $shownName): string
    {
        $file = ($languageName === '' ? 'the subtitle file ' : 'the ' . $languageName . ' subtitle file ')
            . ($shownName !== $listing->fileName ? 'ending in ' : '') . $shownName;
        $where = TitleYear::name($listing->title, $listing->year);
        if ($listing->season !== null) {
            $where .= ', Season ' . $listing->season;
            if ($listing->episode !== null) {
                $where .= ', Episode ' . $listing->episode;
            }
        }

        return $file . ' of ' . $where;
    }
}
