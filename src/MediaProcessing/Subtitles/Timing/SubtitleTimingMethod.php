<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

/** How {@see SubtitleTimingComparison} paired the lines of two subtitles. */
enum SubtitleTimingMethod: string
{
    /** Lines with the same text, which two subtitles in one language share. */
    case Text = 'text';

    /** Lines that start and stop at the same moments, which needs no shared text. */
    case Timing = 'timing';
}
