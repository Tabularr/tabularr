<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * One reason a cue changed, with the aspects of the cue that step changed.
 *
 * Steps undo each other: one moves a lyric to the top and a later one lowers it again. The
 * aspects let the Fix preview keep a reason only when its aspect differs between the source
 * cues and the output cues. `$aspects` is a mask of the constants below.
 */
final readonly class FixStep
{
    public const int TEXT = 1;
    public const int TIMING = 2;
    public const int POSITION = 4;
    public const int STRUCTURE = 8;

    /** The top-of-screen tag, which is a position rather than text. */
    private const string TOP = '{\an8}';

    public function __construct(
        public FixReason $reason,
        public int $aspects,
    ) {}

    /** Whether this step changed any of the aspects in the mask. */
    public function touches(int $aspects): bool
    {
        return ($this->aspects & $aspects) !== 0;
    }

    /** The aspects a text rewrite changed: the words, the position, or both. */
    public static function aspectsOfText(string $previous, string $current): int
    {
        $aspects = 0;
        if (self::isTop($previous) !== self::isTop($current)) {
            $aspects |= self::POSITION;
        }
        if (self::words($previous) !== self::words($current)) {
            $aspects |= self::TEXT;
        }

        return $aspects;
    }

    /** Whether cue text carries the top-of-screen tag. */
    public static function isTop(string $text): bool
    {
        return str_contains($text, self::TOP);
    }

    /** Cue text without its position tag, with one line ending and no outer blanks. */
    public static function words(string $text): string
    {
        return trim(str_replace(["\r\n", "\r", self::TOP], ["\n", "\n", ''], $text));
    }
}
