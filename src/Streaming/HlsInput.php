<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * What a session knows of its file before ffmpeg opens it, which {@see HlsFfmpegCommandBuilder}
 * turns into the options of every run.
 */
final readonly class HlsInput
{
    /**
     * @param bool $isMatroska whether the file is an MKV or a WebM, whose copied video takes a step
     *     past its keyframe in a restart and keeps its true times from 0
     * @param float $firstKeyframe the time a Matroska file's first keyframe is shown, which a first
     *     run starts at, on the clock the session plays
     * @param float $shift the seconds taken off every time of the file, {@see SourceFacts::shift()}
     * @param int|null $videoTrack which video track is played, counted among the file's video
     *     tracks, or null when none is and the file plays its sound alone
     * @param bool $parametersApart whether the played track is H.264 whose decoding parameters the
     *     file holds apart from the pictures, {@see SourceFacts::$parametersApart}
     */
    public function __construct(
        public bool $isMatroska = false,
        public float $firstKeyframe = 0.0,
        public float $shift = 0.0,
        public ?int $videoTrack = 0,
        public bool $parametersApart = false,
    ) {}
}
