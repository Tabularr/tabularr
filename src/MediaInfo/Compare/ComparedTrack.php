<?php

declare(strict_types=1);

namespace App\MediaInfo\Compare;

use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;

/**
 * One track of a track map: the Before track, the After track it became, or both, with the
 * track numbers each file gives it. A number counts from 1 over every track in stream order.
 */
final readonly class ComparedTrack
{
    public function __construct(
        public TrackKind                                  $kind,
        public MediaInfoVideo|MediaInfoAudio|MediaInfoText|null $before,
        public MediaInfoVideo|MediaInfoAudio|MediaInfoText|null $after,
        public ?int                                       $beforeNumber,
        public ?int                                       $afterNumber,
        public bool                                       $sameIdentity,
    ) {}

    public function isRemoved(): bool
    {
        return $this->after === null;
    }

    public function isAdded(): bool
    {
        return $this->before === null;
    }

    /** Whether a track both files hold has another number in the After file. */
    public function moved(): bool
    {
        return $this->beforeNumber !== null && $this->afterNumber !== null && $this->beforeNumber !== $this->afterNumber;
    }
}
