<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

/**
 * What {@see SubtitleTimingComparison} found when it lined one subtitle up with another: the
 * Basic Sync offset and speed that bring the first subtitle's lines onto the second's, how many
 * lines agree after that change, and how sure the comparison is.
 *
 * `found` is false when the comparison is not sure enough to say anything, because too few lines
 * agree or another offset fits almost as well, and then the offset and the speed are only what
 * fit best and are not shown to a person. The offset and the speed read as Basic Sync applies
 * them: every time is first multiplied by the speed's factor, then moved by the offset, so a
 * negative offset moves the lines earlier and means the subtitle is late.
 */
final readonly class SubtitleTimingMatch
{
    /**
     * @param bool $found whether the comparison is sure enough to show its answer
     * @param SubtitleTimingMethod|null $method how the lines were paired, or null when there were too few to try
     * @param int $offsetMs the Basic Sync offset, in milliseconds, after the speed
     * @param SubtitleSpeed $speed the Basic Sync speed, one of {@see SubtitleTimingComparison::SPEEDS}
     * @param int $agreeing how many of the subtitle's lines land on a line of the other subtitle after the change
     * @param int $subjectLines how many spoken lines the subtitle has
     * @param int $referenceLines how many spoken lines the other subtitle has
     * @param float $confidence from 0 to 1: the share of lines that agree, lowered by how well the best other offset fits
     */
    public function __construct(
        public bool $found,
        public ?SubtitleTimingMethod $method,
        public int $offsetMs,
        public SubtitleSpeed $speed,
        public int $agreeing,
        public int $subjectLines,
        public int $referenceLines,
        public float $confidence,
    ) {}

    /** The answer for two subtitles of which one has too few spoken lines to compare. */
    public static function tooFewLines(int $subjectLines, int $referenceLines): self
    {
        return new self(false, null, 0, SubtitleSpeed::None, 0, $subjectLines, $referenceLines, 0.0);
    }

    /** What the offset and the speed do to a time of the subtitle, as Basic Sync applies them. */
    public function map(int $ms): int
    {
        return (int) round($ms * $this->speed->factor(1.0)) + $this->offsetMs;
    }
}
