<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cleaning;

/** Names the refusal of a clean that a caller may answer differently from any other failure. */
enum CleanFailure
{
    /** Every cue scores as an ad, so the clean would delete them all and writes nothing. */
    case EveryCueIsAnAd;
}
