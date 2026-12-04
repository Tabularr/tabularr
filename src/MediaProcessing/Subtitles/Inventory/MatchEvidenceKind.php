<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/**
 * Why a subtitle file was matched to a video. A runtime is never evidence, because the
 * episodes of one season share one.
 */
enum MatchEvidenceKind: string
{
    case ExactStem = 'exact_stem';
    case SeasonEpisode = 'season_episode';
    case CrossNotation = 'cross';
    case EpisodeNumber = 'episode_number';
    case UserPlacement = 'user_placement';

    public static function fromNotation(EpisodeNotation $notation): self
    {
        return match ($notation) {
            EpisodeNotation::SeasonEpisode => self::SeasonEpisode,
            EpisodeNotation::CrossNotation => self::CrossNotation,
            EpisodeNotation::EpisodeWord, EpisodeNotation::BareNumber => self::EpisodeNumber,
        };
    }
}
