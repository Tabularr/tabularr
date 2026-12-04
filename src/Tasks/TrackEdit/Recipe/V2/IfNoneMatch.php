<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\StreamKind;

/**
 * What happens to a file when Tracks to Keep keeps no track of a type.
 */
enum IfNoneMatch: string
{
    case KeepAll = 'keep_all';
    case SkipFile = 'skip_file';
    case Remove = 'remove';

    /**
     * The choices a track type offers. Only subtitles may lose every track.
     *
     * @return list<self>
     */
    public static function offeredFor(StreamKind $kind): array
    {
        return match ($kind) {
            StreamKind::Video => [],
            StreamKind::Audio => [self::KeepAll, self::SkipFile],
            StreamKind::Text => [self::KeepAll, self::SkipFile, self::Remove],
        };
    }
}
