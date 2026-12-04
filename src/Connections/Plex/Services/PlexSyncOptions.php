<?php

declare(strict_types=1);

namespace App\Connections\Plex\Services;

/**
 * The knobs a Plex sync caller passes that no other media server has.
 *
 * `$checkFiles` asks Plex to stat each part while it answers a full-metadata fetch, which
 * fills `file_exists` and `file_accessible`.
 *
 * `$enrichLeaves` is the opt-in per-episode and per-track enrichment, off by default. It
 * batch-fetches full metadata for every matched leaf, about 635k items on a full sync, two
 * orders of magnitude more requests than the title pass. Only `Marker[]` and the leaf's
 * `Part.exists` and `Part.accessible` need it. The walk also holds one array key per matched
 * leaf until the pass runs, about 50 MB at 635k, against the task's own `memory_limit_mb`.
 */
final readonly class PlexSyncOptions
{
    public function __construct(
        public bool $checkFiles = false,
        public bool $enrichLeaves = false,
    ) {}
}
