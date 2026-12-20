<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * The one bound on how many cues a fix may lose, shared by the Fix preview and Fix Subtitle
 * Files.
 *
 * An empty result is refused. A result that keeps less than half the cues of an input with
 * more than {@see SMALL_INPUT} is refused too, as a clean that scores all but one cue as ads
 * leaves it. One cue of one is a subtitle, such as a forced subtitle of one sign.
 */
final class CueLossGuard
{
    /** Inputs this small may lose any share of their cues, short of all of them. */
    public const int SMALL_INPUT = 10;

    /** The refusal of a result that keeps less than half the cues, with the cues kept and the cues read. */
    private const string KEEPS_TOO_FEW = 'The fix would keep %d of %d cues.';

    /** The refusal the preview and the tasks state, or null when the result may be written. */
    public static function refusal(int $inputCues, int $outputCues): ?string
    {
        if ($outputCues === 0) {
            return FixPreview::REFUSED_EMPTY;
        }
        if ($inputCues > self::SMALL_INPUT && $outputCues * 2 < $inputCues) {
            return sprintf(self::KEEPS_TOO_FEW, $outputCues, $inputCues);
        }

        return null;
    }

    /** Whether `$reason` is a refusal {@see refusal()} gave, so a track it left is told from one that needed no fix. */
    public static function isRefusal(string $reason): bool
    {
        return $reason === FixPreview::REFUSED_EMPTY || sscanf($reason, self::KEEPS_TOO_FEW, $kept, $read) === 2;
    }
}
