<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cover;

use App\MediaProcessing\Subtitles\Cues\CueList;

/** The cues with cover timing, in source order, and the cues whose end the bridge moved. */
final readonly class CoverTimingOutcome
{
    /** @param list<int> $bridgedIndexes The `Cue::$index` of each cue the bridge closed a gap after. */
    public function __construct(
        public CueList $cues,
        public array $bridgedIndexes,
    ) {}
}
