<?php

declare(strict_types=1);

namespace App\MediaInfo\Compare;

use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;

/**
 * What makes two tracks of one kind the same track: format, language, title, channels and
 * the forced flag, the parts of the raw label the Staged Files Changes panel matches by.
 *
 * `$position` is the track's place among the tracks of its kind, which pairs a re-encoded
 * track with the one it replaced. Track UIDs take no part, because a remux writes new ones.
 */
final readonly class TrackIdentity
{
    public function __construct(
        public string $format,
        public string $language,
        public string $title,
        public ?int   $channels,
        public bool   $forced,
        public int    $position,
    ) {}

    public static function ofVideo(MediaInfoVideo $track, int $position): self
    {
        return self::of($track->format, $track->languageNormalized ?? $track->language, $track->title, null, $track->forced, $position);
    }

    public static function ofAudio(MediaInfoAudio $track, int $position): self
    {
        return self::of($track->format, $track->languageNormalized ?? $track->language, $track->title, $track->channels, $track->forced, $position);
    }

    public static function ofText(MediaInfoText $track, int $position): self
    {
        return self::of($track->format, $track->languageNormalized ?? $track->language, $track->title, null, $track->forced, $position);
    }

    /** Whether the other track is this one, wherever it sits. */
    public function matches(self $other): bool
    {
        return $this->format === $other->format
            && $this->language === $other->language
            && $this->title === $other->title
            && $this->channels === $other->channels
            && $this->forced === $other->forced;
    }

    /** Whether the other track is a re-encode of this one: the same language at the same place. */
    public function replacedBy(self $other): bool
    {
        return $this->language === $other->language && $this->position === $other->position;
    }

    /**
     * The identity of a track known only by these parts, as a staged output's probe keeps
     * them. `$channels` is null for a video or subtitle track.
     */
    public static function of(?string $format, ?string $language, ?string $title, ?int $channels, ?bool $forced, int $position): self
    {
        return new self(
            format  : trim((string) $format),
            language: strtolower(trim((string) $language)),
            title   : trim((string) $title),
            channels: $channels,
            forced  : $forced === true,
            position: $position,
        );
    }
}
