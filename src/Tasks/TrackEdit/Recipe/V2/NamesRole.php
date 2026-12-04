<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\StreamKind;

/**
 * The role a Track Names exception matches. The value is the name of the track flag the
 * role reads, so a stored recipe and a custom rule name a flag the same way.
 */
enum NamesRole: string
{
    case Forced = 'forced';
    case Sdh = 'hearing_impaired';
    case AudioDescription = 'visual_impaired';
    case Commentary = 'commentary';
    case Original = 'original';

    /**
     * The roles a track type offers, in the builder's order. Video offers none.
     *
     * @return list<self>
     */
    public static function offeredFor(StreamKind $kind): array
    {
        return $kind === StreamKind::Video ? [] : self::cases();
    }
}
