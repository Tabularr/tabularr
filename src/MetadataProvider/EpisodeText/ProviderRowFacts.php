<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeText;

/**
 * What {@see HandOnRule} needs to know of one metadata provider's row of a title: the connection it
 * came from, whether the connection's own key fetched its text and its episodes, and whether the app
 * is sure the row is of this title, which a match a person confirmed is, and one an id settled with
 * nothing against it is. A match found by name alone is not.
 */
final readonly class ProviderRowFacts
{
    public function __construct(
        public string $connectionKey,
        public bool $ownKey,
        public bool $episodesOwnKey,
        public bool $sure,
    ) {}
}
