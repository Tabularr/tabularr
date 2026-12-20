<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cleaning;

use App\MediaProcessing\Subtitles\SubtitleLine;

final class CleanCueIdentity
{
    /**
     * Identifies a parsed cue by its start millisecond and the unstripped text the parser
     * read, so a choice made on the Before list still names the cue once it is corrected.
     */
    public static function forLine(SubtitleLine $line): string
    {
        return self::of(
            (int) round(($line->getStartTime() ?? 0.0) * 1000),
            $line->getCleanerData()->getTextBeforeCorrections() ?? $line->getText(),
        );
    }

    /** Identifies a cue by its start in milliseconds and its text. */
    public static function of(int $startMs, string $text): string
    {
        return $startMs . ':' . hash('sha256', $text);
    }
}
