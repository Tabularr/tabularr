<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * What a metadata provider is asked in: the language its titles answer in and the country
 * whose certification it reports.
 */
final readonly class MetadataProviderLocale
{
    /**
     * @param string $language A language tag such as `en-US`.
     * @param string $certificationCountry An ISO 3166-1 code such as `US`.
     */
    public function __construct(
        public string $language,
        public string $certificationCountry,
    ) {}

    /** What tells one locale's request for an id from another's. */
    public function key(): string
    {
        return $this->language . '|' . $this->certificationCountry;
    }
}
