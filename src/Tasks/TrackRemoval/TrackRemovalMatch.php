<?php

declare(strict_types=1);

namespace App\Tasks\TrackRemoval;

use App\Tasks\TrackEdit\TrackSnapshot;

/** A selected track and the first rule that removes it. */
final readonly class TrackRemovalMatch
{
    public function __construct(public TrackSnapshot $track, public string $reason) {}
}
