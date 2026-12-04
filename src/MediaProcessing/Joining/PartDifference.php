<?php

declare(strict_types=1);

namespace App\MediaProcessing\Joining;

/**
 * The first difference between part 1 and a later part that keeps the parts from being joined.
 *
 * `$track` names the track as a reader counts it, such as `Audio track 1`, and `Track 2` for a
 * type that differs. It is empty for a track count.
 */
final readonly class PartDifference
{
    public function __construct(
        public PartDifferenceKind $kind,
        public int                $part,
        public string             $track,
        public string             $inFirst,
        public string             $inPart,
    ) {}
}
