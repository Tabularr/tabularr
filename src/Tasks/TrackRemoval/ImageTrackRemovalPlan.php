<?php

declare(strict_types=1);

namespace App\Tasks\TrackRemoval;

/** Names the current streams and attachments to remove and whether real video remains. */
final readonly class ImageTrackRemovalPlan
{
    /**
     * @param list<int> $orders
     * @param list<int> $attachmentIds
     * @param list<array{text: string, title: string}> $items
     */
    public function __construct(
        public array $orders,
        public array $attachmentIds,
        public array $items,
        public bool $hasRealVideo,
    ) {}
}
