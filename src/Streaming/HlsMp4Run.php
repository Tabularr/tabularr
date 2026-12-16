<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * How ffmpeg copies an MP4's video from one segment of its layout on.
 *
 * {@see HlsFfmpegCommandBuilder} turns it into options, so that the segments start at the
 * layout's keyframes and carry the layout's times.
 */
final readonly class HlsMp4Run
{
    /**
     * @param float|null $seek where the input is opened, or null for its start
     * @param float $start the layout's time of the run's first segment, before which no sound is kept
     * @param string $cutSeconds the `-hls_time` that cuts at the layout's keyframes and at no other
     * @param bool $startsEarly whether the run's first picture is decoded before 0
     * @param float $leadIn how long before 0 the first picture is, which the edit list hides
     * @param float|null $decode a time after the keyframe before the run's first one is decoded and
     *     before that one is, which an output seek stops at, or null for the first run
     */
    public function __construct(
        public ?float $seek,
        public float $start,
        public string $cutSeconds,
        public bool $startsEarly,
        public float $leadIn,
        public ?float $decode = null,
    ) {}
}
