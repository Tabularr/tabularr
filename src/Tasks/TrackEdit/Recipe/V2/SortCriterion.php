<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\StreamKind;

/**
 * What one sort rule of Order compares.
 *
 * Language and format rank tracks by a list of values. Every other criterion sorts in a
 * direction.
 */
enum SortCriterion: string
{
    case Language = 'language';
    case Channels = 'channels';
    case Format = 'format';
    case Bitrate = 'bitrate';
    case Commentary = 'commentary';
    case AudioDescription = 'audio_description';
    case Forced = 'forced';
    case Sdh = 'sdh';

    /**
     * The criteria a track type offers, in the order the builder lists them.
     *
     * @return list<self>
     */
    public static function offeredFor(StreamKind $kind): array
    {
        return match ($kind) {
            StreamKind::Video => [],
            StreamKind::Audio => [self::Language, self::Channels, self::Format, self::Bitrate, self::Commentary, self::AudioDescription],
            StreamKind::Text => [self::Forced, self::Language, self::Format, self::Sdh, self::Commentary],
        };
    }

    /** Whether the rule ranks tracks by a list of values rather than by a direction. */
    public function ranksByValues(): bool
    {
        return $this === self::Language || $this === self::Format;
    }

    /**
     * The directions a direction rule offers. A ranked list offers none.
     *
     * @return list<SortDirection>
     */
    public function directions(): array
    {
        return match ($this) {
            self::Language, self::Format => [],
            self::Channels, self::Bitrate => [SortDirection::Descending, SortDirection::Ascending],
            self::Commentary, self::AudioDescription, self::Forced, self::Sdh => [SortDirection::First, SortDirection::Last],
        };
    }
}
