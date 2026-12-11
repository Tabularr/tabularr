<?php

declare(strict_types=1);

namespace App\Tasks\TrackRemoval;

use App\Tasks\TrackEdit\TrackSnapshot;

/**
 * A selected track and the first rule that removes it. The reason names the option, for the
 * Removed tag's tooltip, and `because` says the same in plain words, after the track's name as
 * its note gives it.
 */
final readonly class TrackRemovalMatch
{
    public function __construct(public TrackSnapshot $track, public string $reason, public string $name = '', public string $because = '') {}
}
