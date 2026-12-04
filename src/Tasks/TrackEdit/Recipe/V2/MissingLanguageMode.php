<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\StreamKind;

/**
 * Which language Missing Languages gives a track that has none.
 */
enum MissingLanguageMode: string
{
    case Leave = 'leave';
    case OriginalLanguage = 'original_language';
    case Language = 'language';

    /**
     * The modes a track type offers. Every type offers all three.
     *
     * @return list<self>
     */
    public static function offeredFor(StreamKind $kind): array
    {
        return [self::Leave, self::OriginalLanguage, self::Language];
    }
}
