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
     * @param float|null $formatEnd Where the whole file ends, in its own times, or null when it is not known.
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
        public ?float $formatEnd = null,
    ) {}

    public static function refused(string $refusal): self
    {
        return new self([], [], 0.0, 0.0, [], $refusal);
    }

    /**
     * The seconds a split re-encodes at each cut, in cut order: the end of the part before it and the start
     * of the part after it. A part re-encoded whole counts at the cut that starts it.
     *
     * @return list<float>
     */
    public function reencodedSeconds(): array
    {
        $last = count($this->points) - 1;

        return array_map(
            fn(int $cut): float => round($this->tailSeconds($cut === 0 ? null : $cut - 1, $cut) + $this->headSeconds($cut, $cut === $last ? null : $cut + 1), 3),
            array_keys($this->points),
        );
    }

    /** The seconds re-encoded at the start of the first part, which ends at cut `$to`, before the file's first shown keyframe. */
    public function openingSeconds(?int $to = null): float
    {
        return round($this->headSeconds(null, $to), 3);
    }

    /**
     * Whether no frame of the part between cut `$from` and cut `$to`, where null is the start or the end of
     * the file, can be copied, because no keyframe lies between them, so the part is re-encoded whole.
     */
    public function isReencodedWhole(?int $from, ?int $to): bool
    {
        $start = $this->startOf($from);
        if ($start === null) {
            return false;
        }

        return $start->toTheEnd || ($to !== null && $start->nextKeyframe >= $this->points[$to]->tailFrom - ExactCutPoint::SAME_FRAME);
    }

    /**
     * How many frames are re-encoded at the start of that part, or all of it, or null when the two cuts do
     * not tell. Each cut knows its frames up to the next keyframe, which is the same one for both.
     */
    public function headFrames(?int $from, ?int $to): ?int
    {
        $start = $this->startOf($from);
        if ($start === null || $to === null || !$this->isReencodedWhole($from, $to)) {
            return $start->headFrames ?? 0;
        }
        $end = $this->points[$to];
        $sameKeyframe = $end->toTheEnd === $start->toTheEnd && ($start->toTheEnd || abs($end->nextKeyframe - $start->nextKeyframe) <= ExactCutPoint::SAME_FRAME);

        return $sameKeyframe && $start->headFrames > $end->headFrames ? $start->headFrames - $end->headFrames : null;
    }

    /** The seconds re-encoded at the start of that part, or all of it. */
    public function headSeconds(?int $from, ?int $to): float
    {
        $start = $this->startOf($from);

        return match (true) {
            $start === null => 0.0,
            $to !== null && $this->isReencodedWhole($from, $to) => max(0.0, $this->points[$to]->frame - $start->frame),
            default => $start->headSeconds(),
        };
    }

    /** The seconds re-encoded at the end of that part, which are 0 for one re-encoded whole. */
    public function tailSeconds(?int $from, ?int $to): float
    {
        return $to === null || $this->isReencodedWhole($from, $to) ? 0.0 : $this->points[$to]->tailSeconds();
    }

    /** Where the part that starts at cut `$from` starts, or null for a first part copied from the file's first packet. */
    public function startOf(?int $from): ?ExactCutPoint
    {
        return $from === null ? $this->opening : $this->points[$from];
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
