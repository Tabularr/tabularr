<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

/**
 * What {@see EmbeddedTrackCueFacts} found for one subtitle track inside a video: the facts of
 * its cues when they were read, a wait while the video's tracks are being extracted, or a
 * failure when the video or the track cannot be read, after which the caller measures the
 * track from MediaInfo as before.
 */
final readonly class EmbeddedTrackCueRead
{
    private function __construct(
        public ?SubtitleContentFacts $facts,
        public bool $pending,
    ) {}

    public static function read(SubtitleContentFacts $facts): self
    {
        return new self($facts, false);
    }

    public static function pending(): self
    {
        return new self(null, true);
    }

    public static function failed(): self
    {
        return new self(null, false);
    }

    public function failedToRead(): bool
    {
        return $this->facts === null && !$this->pending;
    }
}
