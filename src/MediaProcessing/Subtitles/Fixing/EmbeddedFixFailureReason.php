<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/** Names the MP4 overlap constraint a track fix could not satisfy. */
enum EmbeddedFixFailureReason
{
    case OverlapsRemain;
    case OverlapRemovalDisabled;
}
