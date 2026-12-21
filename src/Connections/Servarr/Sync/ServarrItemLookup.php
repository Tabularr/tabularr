<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Sync;

/**
 * What the lookup routes of {@see ServarrItemReconcile} found for one title: the item, or none,
 * and what tells an app that has no such item from one that did not answer.
 */
final readonly class ServarrItemLookup
{
    /**
     * @param array<string, mixed>|null $item The item the app holds at the title, or null.
     * @param bool $byStoredId Whether the item was read by the ID the title's connection stored.
     * @param bool $failedCatalog Whether the title was looked for in a catalog whose read failed.
     * @param bool $skipped Whether the lookup by the folder's ID was not asked, because the connection's lookups are off.
     * @param int $failuresBefore The fetch failure count before the title's lookups, less the failures of a history read.
     * @param bool $leftOwed Whether the title is left for the next scan of its library, which downloads the catalog.
     */
    public function __construct(
        public ?array $item,
        public bool $byStoredId = false,
        public bool $failedCatalog = false,
        public bool $skipped = false,
        public int $failuresBefore = 0,
        public bool $leftOwed = false,
    ) {}
}
