<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

/**
 * A stretch of a subtitle with no spoken line, from the end of one line to the start of the
 * next, in which another subtitle of the video in the same language has many, which
 * {@see SubtitleLineGaps} finds.
 */
final readonly class SubtitleLineGap
{
    /**
     * @param int $fromMs where the stretch starts, the end of the line before it, or 0 before the first line
     * @param int $toMs where the stretch ends, the start of the next line
     * @param int $referenceLines the spoken lines the other subtitle has inside the stretch
     */
    public function __construct(
        public int $fromMs,
        public int $toMs,
        public int $referenceLines,
    ) {}

    public function lengthMs(): int
    {
        return $this->toMs - $this->fromMs;
    }
}
