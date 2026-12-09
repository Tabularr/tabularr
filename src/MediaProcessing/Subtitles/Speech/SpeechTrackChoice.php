<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

/**
 * The audio track a speech profile reads, why, and whether the file has a track in the film's
 * original language at all.
 */
final readonly class SpeechTrackChoice
{
    /**
     * @param SpeechAudioTrack|null $track The track to read, or null when none fits, which {@see $reason} says why.
     * @param string|null $originalLanguage The film's original language as a two-letter code, or null when it is not known.
     * @param bool|null $hasOriginalTrack Whether a track is in the original language: false when every track names
     *        another, and null when the original language or a track's language is not known.
     */
    public function __construct(
        public ?SpeechAudioTrack $track,
        public SpeechTrackReason $reason,
        public ?string $originalLanguage,
        public ?bool $hasOriginalTrack,
    ) {}

    /** Whether the file holds only dubs, which a sync refuses, because a dub is timed to its own speech. */
    public function isDubOnly(): bool
    {
        return $this->hasOriginalTrack === false;
    }
}
