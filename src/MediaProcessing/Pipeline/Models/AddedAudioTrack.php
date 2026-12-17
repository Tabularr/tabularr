<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Models;

/**
 * One audio track a task adds to a video, encoded from one of the video's own audio tracks, as
 * {@see \App\MediaProcessing\Pipeline\Processors\FfmpegProcessor::addAudioTracks()} writes it.
 *
 * `$sourceAudioIndex` names the source by its place among the video's audio tracks, counting
 * from 0, as FFmpeg's `0:a:N` does. `$encoder` is FFmpeg's encoder, `aac` or `ac3`, and
 * `$filter` an audio filter the new track is made through, such as a dialogue boost, or an empty
 * string for none. `$language` is the source's language tag, which the new track takes, and an
 * empty `$title` leaves the new track with no title. `$sampleRate` is the rate the new track is
 * written at, or 0 to keep the source's.
 */
final readonly class AddedAudioTrack
{
    public function __construct(
        public int $sourceAudioIndex,
        public string $encoder,
        public int $channels,
        public int $bitrateKbps,
        public string $language,
        public string $title = '',
        public string $filter = '',
        public int $sampleRate = 0,
        public bool $isDefault = false,
    ) {}
}
