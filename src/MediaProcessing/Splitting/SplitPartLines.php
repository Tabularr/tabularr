<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

/**
 * The subtitle tracks a part of a split on keyframes takes from files of their own rather than from the
 * part FFmpeg cut, because a line runs across one of its cuts, as {@see KeyframePartLines} writes them.
 */
final readonly class SplitPartLines
{
    /**
     * @param array<int, array{path: string, stream: int}> $tracks Where each such track is, by the index of its stream in the part:
     *        the file, and the index of its stream there. The times of a file count from the picture the part starts on.
     * @param float $partStart The start time of the part FFmpeg cut, in its own times, in seconds.
     * @param float $pictureAt When the picture the part starts on is shown, in seconds after the start of that part.
     * @param list<array<string, mixed>> $streams The streams of the part, as ffprobe reports them.
     */
    public function __construct(
        public array $tracks,
        public float $partStart,
        public float $pictureAt,
        public array $streams,
    ) {}
}
