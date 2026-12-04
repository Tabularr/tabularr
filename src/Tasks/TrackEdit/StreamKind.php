<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

/**
 * The three stream kinds understood by the track-editing domain.
 */
enum StreamKind: string
{
    case Video = 'video';
    case Audio = 'audio';
    case Text = 'text';

    /**
     * @return list<self>
     */
    public static function ordered(): array
    {
        return [self::Video, self::Audio, self::Text];
    }
}
