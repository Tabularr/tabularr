<?php

declare(strict_types=1);

namespace App\Library\MetadataChoices;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;

/**
 * What a person changes in the metadata choices of one title or of a selection. A part that is not set
 * stays as each title has it, and one set to null goes back to the default.
 */
final readonly class MetadataChoicePatch
{
    /**
     * @param list<MetadataChoicePart> $parts The parts that are set.
     * @param string|null $episodeOrder One provider's order, as its type and the order's value joined by `|`, or
     *     an order any provider may have, such as `absolute`. It is kept per provider, so no part of
     *     {@see MetadataChoices} holds it.
     */
    public function __construct(
        public array $parts,
        public ?MetadataSource $firstSource = null,
        public ?string $providerLanguage = null,
        public ?string $certificationCountry = null,
        public ?string $episodeOrder = null,
        public ?bool $useOriginalTitle = null,
    ) {}

    public function sets(MetadataChoicePart $part): bool
    {
        return in_array($part, $this->parts, true);
    }

    /**
     * A title's choices with the change made. An album has a first source alone, because no metadata
     * provider serves music, and it takes none that has no music.
     */
    public function applied(MetadataChoices $choices, ?MediaKind $kind): MetadataChoices
    {
        $provided = self::isProvided($kind);

        return new MetadataChoices(
            $this->sets(MetadataChoicePart::FirstSource) && self::gives($this->firstSource, $kind) ? $this->firstSource : $choices->firstSource,
            $provided && $this->sets(MetadataChoicePart::Language) ? $this->providerLanguage : $choices->providerLanguage,
            $provided && $this->sets(MetadataChoicePart::CertificationCountry) ? $this->certificationCountry : $choices->certificationCountry,
            $provided && $this->sets(MetadataChoicePart::OriginalTitle) ? $this->useOriginalTitle : $choices->useOriginalTitle,
        );
    }

    /** These choices with a chosen order's provider first, where the person left the first source alone. */
    public function withOrderOf(MetadataChoices $choices, ?MetadataSource $provider): MetadataChoices
    {
        return $provider === null || $this->sets(MetadataChoicePart::FirstSource) ? $choices : new MetadataChoices(
            $provider,
            $choices->providerLanguage,
            $choices->certificationCountry,
            $choices->useOriginalTitle,
        );
    }

    /** Whether a metadata provider serves titles of the kind. */
    public static function isProvided(?MediaKind $kind): bool
    {
        return $kind === MediaKind::Movie || $kind === MediaKind::Series;
    }

    /** Whether a source can give a title of the kind anything. Null is the default, which any title takes. */
    public static function gives(?MetadataSource $source, ?MediaKind $kind): bool
    {
        return match (true) {
            $source === null                            => true,
            $source->isMetadataProvider()                => self::isProvided($kind),
            $source->value === MetadataSource::NFO       => $kind !== null,
            $source->value === MetadataSource::MEDIAINFO => $kind === MediaKind::Music,
            default                                     => true,
        };
    }
}
