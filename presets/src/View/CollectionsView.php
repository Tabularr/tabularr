<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Collections\Collection;

/**
 * Every collection that shows.
 */
final readonly class CollectionsView
{
    /**
     * @param list<Collection> $collections
     */
    public function __construct(
        public array $collections,
        public string $newUrl,
    ) {}
}
