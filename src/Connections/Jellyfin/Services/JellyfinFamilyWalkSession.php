<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Services;

/**
 * What a Jellyfin family walk of one connection carries between its libraries. One is
 * built per connection pass and discarded after it.
 */
final readonly class JellyfinFamilyWalkSession
{
    /**
     * @param bool $fullWalk see {@see JellyfinFamilySyncOptions}
     * @param bool $sweepsAfterCountCheck see {@see JellyfinFamilySyncOptions}
     * @param string|null $userId the full-access user context, resolved per pass rather than
     *        cached, because user policy can change between requests to a long-lived worker
     * @param JellyfinFamilySegmentReads $segments the TV libraries the pass walked, whose
     *        episodes' segments it reads when its walks end
     */
    public function __construct(
        public bool    $fullWalk,
        public ?string $userId,
        public bool    $sweepsAfterCountCheck = false,
        public JellyfinFamilySegmentReads $segments = new JellyfinFamilySegmentReads(),
    ) {}
}
