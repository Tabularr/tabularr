<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * What the matcher did with one chunk's titles: the `search` anchors it accepted, and the
 * titles it answered for, which a verdict, an unchanged attempt or a person's decline covers.
 * A title in neither waited on a source or got no verdict, so it stays owed. `$dropped` holds
 * the titles whose earlier `search` anchor a verdict by the candidates' links no longer picks,
 * and those whose earlier `search` anchor stands on a record the provider no longer holds while
 * the new search accepted no other.
 */
final readonly class MetadataProviderMatchOutcome
{
    /**
     * @param array<int, MetadataProviderAnchor> $anchors Keyed by title id.
     * @param array<int, true> $answered Keyed by title id.
     * @param array<int, true> $dropped Keyed by title id.
     */
    public function __construct(
        public array $anchors = [],
        public array $answered = [],
        public array $dropped = [],
    ) {}
}
