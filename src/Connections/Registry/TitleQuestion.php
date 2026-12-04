<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * A question every app that looks titles up answers for itself, such as where names come from.
 *
 * A connection type's descriptor says where its app answers each one, and Setup shows those
 * answers beside Tabularr's own.
 */
enum TitleQuestion: string
{
    case Source = 'source';
    case EpisodeOrder = 'episode_order';
    case Language = 'language';
    case RatingCountry = 'rating_country';
    case OriginalTitle = 'original_title';

    /** The question as a heading. */
    public function label(): string
    {
        return match ($this) {
            self::Source => 'Where names come from',
            self::EpisodeOrder => 'How episodes are numbered',
            self::Language => 'Which language',
            self::RatingCountry => 'Which country\'s age rating',
            self::OriginalTitle => 'Original or translated titles',
        };
    }
}
