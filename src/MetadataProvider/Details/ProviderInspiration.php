<?php

declare(strict_types=1);

namespace App\MetadataProvider\Details;

/**
 * One work a movie is based on, as TheTVDB's `inspirations` lists it, which is one
 * `metadataprovider_inspirations` row.
 */
final readonly class ProviderInspiration
{
    /**
     * @param string $kind What the work is, in TheTVDB's words, such as `Book` or `Comic`.
     * @param string $url The address TheTVDB gives for the work, or '' when it gives no link.
     */
    public function __construct(
        public string $kind,
        public string $url = '',
    ) {}
}
