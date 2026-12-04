<?php

declare(strict_types=1);

namespace App\MediaInfo\Compare;

/**
 * One line of a track pairing: the index of a Before track, of the After track it became, or
 * both. `$sameIdentity` is false for a re-encode, which pairs two tracks of different
 * identity at one place.
 */
final readonly class TrackPair
{
    public function __construct(
        public ?int $before,
        public ?int $after,
        public bool $sameIdentity,
    ) {}
}
