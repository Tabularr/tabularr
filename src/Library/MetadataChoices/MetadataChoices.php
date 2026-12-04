<?php

declare(strict_types=1);

namespace App\Library\MetadataChoices;

use App\Config\Model\MetadataSource;

/**
 * What a person chose for one title's metadata, or for a library path's titles. A part that is null
 * is not chosen, and the next level answers for it. See docs/METADATA_SOURCES.md "Choices for one title".
 */
final readonly class MetadataChoices
{
    /**
     * @param MetadataSource|null $firstSource The source that goes first for every field but the ids.
     * @param string|null $providerLanguage A language tag such as `es-MX`.
     * @param string|null $certificationCountry An ISO 3166-1 code such as `MX`.
     */
    public function __construct(
        public ?MetadataSource $firstSource = null,
        public ?string $providerLanguage = null,
        public ?string $certificationCountry = null,
        public ?bool $useOriginalTitle = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->firstSource === null && $this->providerLanguage === null
            && $this->certificationCountry === null && $this->useOriginalTitle === null;
    }

    /** A key that equal choices share. */
    public function key(): string
    {
        return implode('|', [
            $this->firstSource->value ?? '', $this->providerLanguage ?? '', $this->certificationCountry ?? '',
            $this->useOriginalTitle === null ? '' : ($this->useOriginalTitle ? 'yes' : 'no'),
        ]);
    }

    /** These choices, with the parts not chosen taken from the next level's. */
    public function over(self $next): self
    {
        return new self(
            $this->firstSource ?? $next->firstSource,
            $this->providerLanguage ?? $next->providerLanguage,
            $this->certificationCountry ?? $next->certificationCountry,
            $this->useOriginalTitle ?? $next->useOriginalTitle,
        );
    }
}
