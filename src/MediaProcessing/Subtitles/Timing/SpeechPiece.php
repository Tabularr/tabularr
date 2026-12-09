<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

/**
 * One piece of a subtitle during a {@see SpeechSearch}: the spoken lines `first` to `last`,
 * counted from zero among the spoken lines, with one factor and one shift.
 *
 * `ratio` is how clearly the piece's own search found its shift.
 */
final readonly class SpeechPiece
{
    /**
     * @param non-negative-int $first
     * @param non-negative-int $last
     */
    public function __construct(
        public int $first,
        public int $last,
        public int $offsetMs,
        public float $factor,
        public float $ratio = 0.0,
    ) {}

    /**
     * @param non-negative-int $first
     * @param non-negative-int $last
     */
    public function withLines(int $first, int $last): self
    {
        return new self($first, $last, $this->offsetMs, $this->factor, $this->ratio);
    }

    public function withShift(int $offsetMs, float $ratio): self
    {
        return new self($this->first, $this->last, $offsetMs, $this->factor, $ratio);
    }

    public function withChange(float $factor, int $offsetMs): self
    {
        return new self($this->first, $this->last, $offsetMs, $factor, $this->ratio);
    }

    /** Where a time of one of the piece's lines lands, before any rounding to whole milliseconds. */
    public function timeOf(int $ms): float
    {
        return $ms * $this->factor + $this->offsetMs;
    }
}
