<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

/**
 * The remote tags waiting for review on every Review connection, and the connections whose
 * plan could not be built. A connection that fails costs the list its own rows alone.
 */
final readonly class TagReviewList
{
    /**
     * @param list<array{connection: TagSyncConnection, row: TagSyncPlanRow}> $items
     * @param list<array{connection: TagSyncConnection, message: string}> $failures
     */
    public function __construct(
        public array $items,
        public array $failures,
    ) {}
}
