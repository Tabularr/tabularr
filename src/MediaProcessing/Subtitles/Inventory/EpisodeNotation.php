<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/**
 * How a file name writes an episode, strongest first.
 *
 * The first two carry a season. The last two carry only an episode number, so they match
 * only among videos that differ in episode, such as one season's folder.
 */
enum EpisodeNotation: string
{
    case SeasonEpisode = 'season_episode';
    case CrossNotation = 'cross';
    case EpisodeWord = 'episode_word';
    case BareNumber = 'bare_number';

    public function carriesSeason(): bool
    {
        return $this === self::SeasonEpisode || $this === self::CrossNotation;
    }
}
