<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/**
 * The carry of one subtitle track of a new video: the index of the new track, the index of the
 * old track it holds or null, and for `TrackCarry::FromSidecar` the path of the embedded file.
 */
final readonly class TrackCarryDecision
{
    public function __construct(
        public ?int $before,
        public int $after,
        public TrackCarry $carry,
        public string $sidecarPath = '',
    ) {}
}
