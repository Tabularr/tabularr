<?php

declare(strict_types=1);

namespace App\MetadataProvider\Details;

/**
 * One release of a movie as TMDB's `release_dates` or TheTVDB's `releases` lists it, which is
 * one `metadataprovider_releases` row.
 */
final readonly class ProviderRelease
{
    /**
     * @param string $country The ISO 3166-1 alpha-2 code of the release's country, or '' for a
     *                        release TheTVDB marks `global`, which a column shows as Worldwide.
     * @param string $date The release's day as `Y-m-d`.
     * @param ReleaseType|null $type The kind TMDB names, or null for TheTVDB, which names none.
     * @param string $note TMDB's note, such as `Blu-ray`, or TheTVDB's detail, or ''.
     * @param string $certification The certification the release carries in its country, or ''.
     */
    public function __construct(
        public string $country,
        public string $date,
        public ?ReleaseType $type = null,
        public string $note = '',
        public string $certification = '',
    ) {}
}
