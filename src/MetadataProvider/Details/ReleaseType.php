<?php

declare(strict_types=1);

namespace App\MetadataProvider\Details;

/**
 * The kind of a movie's release, stored as the small number TMDB gives it in `release_dates`,
 * so `metadataprovider_releases.release_kind` holds TMDB's own value and this enum is the one
 * place that names it. TheTVDB names no kind, so its releases store none.
 */
enum ReleaseType: int
{
    case Premiere = 1;
    case LimitedTheatrical = 2;
    case Theatrical = 3;
    case Digital = 4;
    case Physical = 5;
    case Tv = 6;

    /** The name a person reads in a column and picks in a filter. */
    public function label(): string
    {
        return match ($this) {
            self::Premiere          => 'Premiere',
            self::LimitedTheatrical => 'Limited Theatrical',
            self::Theatrical        => 'Theatrical',
            self::Digital           => 'Digital',
            self::Physical          => 'Physical',
            self::Tv                => 'TV',
        };
    }

    /**
     * Every kind's name keyed by its stored number, in TMDB's order.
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
