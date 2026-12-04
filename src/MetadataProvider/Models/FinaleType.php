<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * Whether an episode ends a part of its series, stored as a small number in
 * `metadataprovider_entries.finale_kind` and named in the builders by {@see label()}.
 *
 * Both providers answer it in their own words. TMDB's `episode_type` is `standard`, `mid_season`,
 * or `finale`, where a finale is the last episode of a season, the series' last season included.
 * TheTVDB's `finaleType` is `midseason`, `season`, or `series`, and null for an episode that ends
 * nothing, which `TvdbEpisodeMapper` reads. An episode that ends nothing is {@see None}, so a filter can tell it from an episode
 * fetched before Tabularr kept this, which holds no value.
 */
enum FinaleType: int
{
    case None = 0;
    case MidSeason = 1;
    case Season = 2;
    case Series = 3;

    public function label(): string
    {
        return match ($this) {
            self::None      => 'Not a Finale',
            self::MidSeason => 'Mid-Season Finale',
            self::Season    => 'Season Finale',
            self::Series    => 'Series Finale',
        };
    }

    /** The place TMDB's `episode_type` names, or null for a word that is none of them. */
    public static function fromTmdb(string $word): ?self
    {
        return match (strtolower(trim($word))) {
            'standard'   => self::None,
            'mid_season' => self::MidSeason,
            'finale'     => self::Season,
            default      => null,
        };
    }

    /**
     * The name of each place, keyed by its stored number, which the builders and the cells read
     * as the code a row stores.
     *
     * @return array<int, string>
     */
    public static function labels(): array
    {
        $labels = [];
        foreach (self::cases() as $case) {
            $labels[$case->value] = $case->label();
        }

        return $labels;
    }
}
