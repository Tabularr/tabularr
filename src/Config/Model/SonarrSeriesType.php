<?php

declare(strict_types=1);

namespace App\Config\Model;

/**
 * The type Sonarr gives a series, which decides the naming format of its episodes: Standard for
 * seasons and episodes, Daily for a show numbered by its air dates, and Anime for one that has
 * absolute numbers too. The value is the spelling of the API's `seriesType`, and
 * `mediamanager_titles.series_type` stores it.
 */
enum SonarrSeriesType: string
{
    case Standard = 'standard';
    case Daily = 'daily';
    case Anime = 'anime';

    /** The type of an API answer or a stored value, or null for anything else. */
    public static function of(mixed $value): ?self
    {
        return is_string($value) ? self::tryFrom(strtolower(trim($value))) : null;
    }

    /**
     * The format Sonarr names a file of this series with, by its own rule. A special of a daily
     * series takes the Standard format, because a special has no place in a season of air dates,
     * and so does an anime file while any of its episodes has no absolute number.
     *
     * @param int|null $season The season of the file's first episode, null when it is not known.
     */
    public function episodeFormat(?int $season, bool $everyEpisodeHasAnAbsoluteNumber): NamingFormat
    {
        return match (true) {
            $this === self::Daily && $season !== 0                  => NamingFormat::DailyEpisode,
            $this === self::Anime && $everyEpisodeHasAnAbsoluteNumber => NamingFormat::AnimeEpisode,
            default                                                 => NamingFormat::StandardEpisode,
        };
    }
}
