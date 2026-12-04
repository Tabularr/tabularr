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

    /** The refusal the preview and the tasks state, or null when the result may be written. */
    public static function refusal(int $inputCues, int $outputCues): ?string
    {
        if ($outputCues === 0) {
            return FixPreview::REFUSED_EMPTY;
        }
        if ($inputCues > self::SMALL_INPUT && $outputCues * 2 < $inputCues) {
            return sprintf('The fix would keep %d of %d cues.', $outputCues, $inputCues);
        }

        return null;
    }
}
