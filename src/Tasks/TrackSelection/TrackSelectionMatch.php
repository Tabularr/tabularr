<?php

declare(strict_types=1);

namespace App\Tasks\TrackSelection;

/**
 * Names the rule that selects or leaves one source track. The reason names the option for a log
 * line and a note that adds its own, and `because` says the same in plain words, to follow
 * "because" in a sentence that names the track.
 */
final readonly class TrackSelectionMatch
{
    public function __construct(public bool $selected, public string $reason, public string $because = '') {}
}
