<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Issues;

use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackSnapshot;

/** Holds effective retained tracks in the order the submitted plan writes. */
final readonly class TrackOutputProjection
{
    /** @param list<TrackSnapshot> $tracks */
    public function __construct(public TrackFileSnapshot $source, public array $tracks) {}
}
