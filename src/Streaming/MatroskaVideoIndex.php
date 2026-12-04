<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * The first video track of a Matroska file, where its clusters start and its cue times.
 *
 * Ticks convert to seconds through the timestamp scale, in nanoseconds per tick. The color
 * is described when the track's Color element names its primaries, transfer and matrix.
 * The first cluster is null when the scan stopped before one, and the cue times are null
 * unless the caller asked for the Cues.
 */
final readonly class MatroskaVideoIndex
{
    public function __construct(
        public int $timestampScale,
        public int $trackNumber,
        public string $codecId,
        public int $codecPrivateBytes,
        public ?int $defaultDurationNs,
        public bool $contentEncoded,
        public bool $colorDescribed = false,
        public ?int $firstClusterPosition = null,
        public int $segmentEnd = 0,
        public ?MatroskaCueTimes $cueTimes = null,
    ) {}

    /** A tick count in seconds. */
    public function seconds(int $ticks): float
    {
        return $ticks * $this->timestampScale / 1e9;
    }

    /**
     * The cue times in seconds, ascending, and none when the Cues were not read.
     *
     * @return list<float>
     */
    public function cueSeconds(): array
    {
        return array_map(fn(int $ticks): float => $this->seconds($ticks), $this->cueTimes?->all() ?? []);
    }
}
