<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\StreamKind;

/**
 * Which track of a type Default Track marks as the default. No mode picks a forced
 * subtitle, so a subtitle is never both forced and the default.
 */
enum DefaultMode: string
{
    case Leave = 'leave';
    case Position = 'position';
    case OriginalLanguage = 'original_language';
    case Language = 'language';
    case None = 'none';

    /**
     * The modes a track type offers. Original Language is audio only, and video offers Track
     * Number alone.
     *
     * @return list<self>
     */
    public static function offeredFor(StreamKind $kind): array
    {
        return match ($kind) {
            StreamKind::Video => [self::Leave, self::Position],
            StreamKind::Audio => [self::Leave, self::Position, self::OriginalLanguage, self::Language, self::None],
            StreamKind::Text => [self::Leave, self::Position, self::Language, self::None],
        };
    }
}
