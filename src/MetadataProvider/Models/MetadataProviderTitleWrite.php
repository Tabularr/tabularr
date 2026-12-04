<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * One `metadataprovider_titles` row a pass writes: the provider's answer, or the failure of a
 * fetch when `$title` is null.
 *
 * `$externalId` is the id in the anchor's scheme that the match rests on, so a later pass sees
 * an unchanged anchor without asking the provider to convert it again. `$locale` is what the request
 * asked in, and `$ownKey` whether the connection's own key answered rather than the build's.
 * `$recheck` says the write comes from a recheck, which writes nothing when the stored row already
 * holds the answer, its fetch time included.
 */
final readonly class MetadataProviderTitleWrite
{
    /** @param string|null $originalLanguage The canonical name of the title's original language, or null. */
    public function __construct(
        public int $mediaTitleId,
        public int $connectionId,
        public string $service,
        public MetadataProviderAnchor $anchor,
        public ?string $externalId,
        public ?MetadataProviderTitle $title,
        public MetadataProviderLocale $locale,
        public bool $ownKey,
        public ?string $originalLanguage = null,
        public ?string $failure = null,
        public bool $recheck = false,
    ) {}
}
