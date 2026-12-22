<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

/**
 * The exact cuts {@see ExactCutter::plan()} worked out for a file, or why the file keeps the cuts
 * a stream copy makes.
 */
final readonly class ExactCutPlan
{
    /**
     * @param array<string, mixed> $stream The first video stream, as ffprobe reports it.
     * @param array<string, array<string, mixed>> $sideData Its HDR side data by type.
     * @param float $start The start time of the video stream, which times from the start of the video are counted from.
     * @param float $formatStart The start time of the whole file, which a seek counts from.
     * @param list<ExactCutPoint> $points Each cut, in order.
     * @param string|null $refusal Why the file keeps the cuts a stream copy makes, as the end of a
     *        sentence such as "because the video of this file is interlaced, which Exact Cuts does
     *        not re-encode", or null when it is cut exactly.
     */
    public function __construct(
        public array $stream,
        public array $sideData,
        public float $start,
        public float $formatStart,
        public array $points,
        public ?string $refusal = null,
    ) {}

    public static function refused(string $refusal): self
    {
        return new self([], [], 0.0, 0.0, [], $refusal);
    }

    /**
     * The seconds each cut re-encodes, in cut order.
     *
     * @return list<float>
     */
    public function reencodedSeconds(): array
    {
        return array_map(static fn(ExactCutPoint $point): float => round($point->reencodedSeconds(), 3), $this->points);
    }
}
