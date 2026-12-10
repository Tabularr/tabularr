<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Services;

/**
 * The knob a Jellyfin family sync caller passes that no other media server has.
 *
 * `$fullWalk` re-reads every walked library in full and bypasses the incremental baseline,
 * which is the deep tier of docs/LIBRARY_SCAN_CONTRACT.md "Fetching less is only allowed". It
 * defaults to true, so a caller that has not chosen gets the slow, complete behavior and
 * opting in to the incremental path is explicit.
 *
 * `$sweepsAfterCountCheck` lets a pass that does not sweep remove the stale rows of the shows a
 * TV library's count check read again, and of a library whose count check started a full walk
 * that then saw every item, which
 * {@see \App\MediaServer\Sync\MediaServerSyncRequest} says more about.
 *
 * `$keepsReadKeys` keeps the change key of each movie, episode, and track the walk reads, which
 * Get Recent Changes from Managers and Servers asks for, as
 * {@see \App\MediaServer\Support\MediaServerReadKeys} says.
 */
final readonly class JellyfinFamilySyncOptions
{
    public function __construct(
        public bool $fullWalk = true,
        public bool $sweepsAfterCountCheck = false,
        public bool $keepsReadKeys = false,
    ) {}
}
