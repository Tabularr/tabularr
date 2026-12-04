<?php

declare(strict_types=1);

namespace App\Tasks\TrackSelection;

/** Names the rule that selects or leaves one source track. */
final readonly class TrackSelectionMatch
{
    public function __construct(public bool $selected, public string $reason) {}
}
