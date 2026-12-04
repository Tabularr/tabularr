<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\StreamKind;

/**
 * How Track Names rewrites the title of each track of a type.
 */
enum NamesMode: string
{
    case Leave = 'leave';
    case LanguageName = 'language_name';
    case Template = 'template';
    case Clear = 'clear';

    /**
     * The modes a track type offers. Video has no Language Name.
     *
     * @return list<self>
     */
    public static function offeredFor(StreamKind $kind): array
    {
        return $kind === StreamKind::Video
            ? [self::Leave, self::Template, self::Clear]
            : [self::Leave, self::LanguageName, self::Template, self::Clear];
    }
}
