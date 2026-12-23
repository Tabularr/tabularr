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
     * @param float $partStart How far the part FFmpeg cut is moved to start at zero, in seconds.
     * @param float $pictureAt When the picture the part starts on is shown then, in seconds.
     * @param list<array<string, mixed>> $streams The streams of the part, as ffprobe reports them.
     * @param list<array{path: string, stream: int, source: array<string, mixed>}> $added The tracks the part lacks, because FFmpeg writes
     *        no VobSub track into an MP4 or a VOB in which none of its lines starts, each with the source's stream.
     */
    public function __construct(
        public array $tracks,
        public float $partStart,
        public float $pictureAt,
        public array $streams,
        public array $added = [],
    ) {}
}
