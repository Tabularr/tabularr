<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\StreamKind;

/**
 * How Forced Flag and SDH Flag set their flag on each subtitle.
 *
 * From Title reads {@see \App\Tasks\TrackEdit\TrackRoleDetector::isForcedByTitle()} for
 * the forced flag and {@see \App\Tasks\TrackEdit\TrackRoleDetector::isSdhByTitle()} for
 * the hearing impaired flag.
 */
enum FlagMode: string
{
    case Leave = 'leave';
    case FromTitle = 'from_title';
    case Clear = 'clear';

    /**
     * The modes a track type offers. Only subtitles have Forced Flag and SDH Flag.
     *
     * @return list<self>
     */
    public static function offeredFor(StreamKind $kind): array
    {
        return $kind === StreamKind::Text ? [self::Leave, self::FromTitle, self::Clear] : [];
    }
}
