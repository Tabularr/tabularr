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
     * @param ExactCutPoint|null $opening Where the first part starts in a file whose edit list hides
     *        the frames before its first picture and whose first picture is no keyframe, or null for a
     *        first part that is copied from the file's first packet.
     * @param list<int>|null $places The byte of the file each cut's first frame stands at, in cut
     *        order, or null when the places do not tell how large each part is.
     */
    public function __construct(
        public array $stream,
        public array $sideData,
        public float $start,
        public float $formatStart,
        public array $points,
        public ?string $refusal = null,
        public ?ExactCutPoint $opening = null,
        public ?array $places = null,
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

    /** The seconds re-encoded at the start of the first part, before the file's first shown keyframe. */
    public function openingSeconds(): float
    {
        return round($this->opening?->headSeconds() ?? 0.0, 3);
    }

    /**
     * The bytes a file of `$fileBytes` bytes holds between cut `$from` and cut `$to`, where null is
     * the start or the end of the file, or null when the places do not tell.
     */
    public function bytesBetween(?int $from, ?int $to, int $fileBytes): ?int
    {
        $start = $from === null ? 0 : $this->places[$from] ?? null;
        $end = $to === null ? $fileBytes : $this->places[$to] ?? null;

        return $this->places === null || $start === null || $end === null || $start > $end || $end > $fileBytes ? null : $end - $start;
    }

    /**
     * The bytes of the largest part of a file of `$fileBytes` bytes, which a split writes as pieces
     * beside the parts, or all of them when the places do not tell, as in an MP4 whose tracks stand
     * one after the other.
     */
    public function largestPartBytes(int $fileBytes): int
    {
        $largest = 0;
        for ($part = 0; $part <= count($this->points); $part++) {
            $bytes = $this->bytesBetween($part === 0 ? null : $part - 1, $part === count($this->points) ? null : $part, $fileBytes);
            if ($bytes === null) {
                return $fileBytes;
            }
            $largest = max($largest, $bytes);
        }

        return $largest;
    }
}
