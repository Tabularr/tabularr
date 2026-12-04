<?php

declare(strict_types=1);

namespace App\Library\MetadataChoices;

use App\Config\Model\MetadataSource;

/**
 * The metadata choices that count for one title. The language and the country are always known, and
 * `$languageChosen` and `$countryChosen` say whether a title or a library path chose them, because
 * only a chosen one moves the metadata providers ahead of the other sources.
 */
final readonly class ResolvedMetadataChoices
{
    /** @param MetadataSource|null $firstSource Null when the install's source order stands as it is. */
    public function __construct(
        public ?MetadataSource $firstSource,
        public string $providerLanguage,
        public bool $languageChosen,
        public string $certificationCountry,
        public bool $countryChosen,
        public bool $useOriginalTitle,
    ) {}

    /** Whether the title's sources rank otherwise than the install ranks them. */
    public function ranksSources(): bool
    {
        return $this->firstSource !== null || $this->languageChosen || $this->countryChosen;
    }
}
