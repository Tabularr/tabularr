<?php

declare(strict_types=1);

namespace App\MetadataProvider\Matching;

use App\Config\SettingsRegistry;

/**
 * One signal the metadata provider matcher scores a candidate on, each a value from 0 to 1 or
 * no value when either side is unknown.
 *
 * | Signal | Compares |
 * |---|---|
 * | Title | The searched name against the candidate's title, original title and alternate titles |
 * | Year | The folder's year against the candidate's, exact or one off |
 * | Seasons | The episodes on disk per season against the provider's count per season |
 * | Runtime | The files' duration against the provider's runtime |
 * | Language | The audio tracks' languages against the candidate's original language |
 * | Rank | The candidate's place in the provider's own answer |
 */
enum MatchSignal: string
{
    case Title = 'title';
    case Year = 'year';
    case Seasons = 'seasons';
    case Runtime = 'runtime';
    case Language = 'language';
    case Rank = 'rank';

    /** The signal's weight in a score, from {@see SettingsRegistry::METADATA_PROVIDER_MATCH_WEIGHTS}. */
    public function weight(): float
    {
        return (float) (SettingsRegistry::METADATA_PROVIDER_MATCH_WEIGHTS[$this->value] ?? 0.0);
    }

    /** Whether the signal needs the candidate's details rather than its search result alone. */
    public function needsDetails(): bool
    {
        return $this === self::Seasons || $this === self::Runtime;
    }
}
