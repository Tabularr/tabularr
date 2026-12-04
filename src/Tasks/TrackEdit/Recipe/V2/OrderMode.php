<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\StreamKind;

/**
 * Whether Order leaves the tracks of a type in place or sorts them by its rules.
 */
enum OrderMode: string
{
    case Leave = 'leave';
    case Sort = 'sort';

    /**
     * The modes a track type offers. Video has no Order.
     *
     * @return list<self>
     */
    public static function offeredFor(StreamKind $kind): array
    {
        return $kind === StreamKind::Video ? [] : [self::Leave, self::Sort];
    }
}
