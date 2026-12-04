<?php

declare(strict_types=1);

namespace App\MetadataProvider\Details;

/**
 * One award a movie won or was nominated for, as TheTVDB's `awards` lists it, which is one
 * `metadataprovider_awards` row.
 */
final readonly class ProviderAward
{
    /**
     * @param string $name The award's name, such as `Academy Awards`.
     * @param string $awardCategory The award's category, such as `Film Editing`, or ''.
     * @param int|null $year The year of the award, or null when TheTVDB gives none.
     * @param bool $won Whether the movie won it, rather than being nominated only.
     */
    public function __construct(
        public string $name,
        public string $awardCategory = '',
        public ?int $year = null,
        public bool $won = false,
    ) {}
}
