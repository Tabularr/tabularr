<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * The two sites Compare Providers compares, each as the provider type that holds its ids and the
 * id of that type's first usable connection, whose rows every query of Compare Providers reads.
 */
final readonly class CompareSites
{
    public function __construct(
        public string $tvdbType,
        public int $tvdb,
        public string $tmdbType,
        public int $tmdb,
    ) {}

    /** The connection of the site of a scheme. */
    public function of(ExternalIdScheme $scheme): int
    {
        return $scheme === ExternalIdScheme::Tvdb ? $this->tvdb : $this->tmdb;
    }

    /** The provider type of the site of a scheme, such as `themoviedb`. */
    public function type(ExternalIdScheme $scheme): string
    {
        return $scheme === ExternalIdScheme::Tvdb ? $this->tvdbType : $this->tmdbType;
    }
}
