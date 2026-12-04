<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\StreamKind;

/**
 * How Tracks to Keep chooses the tracks of a type that stay in the file.
 */
enum KeepMode: string
{
    case Leave = 'leave';
    case Only = 'only';
    case Except = 'except';
    case None = 'none';

    /**
     * The modes a track type offers. Video has no Tracks to Keep, and only subtitles offer
     * None.
     *
     * @return list<self>
     */
    public static function offeredFor(StreamKind $kind): array
    {
        return match ($kind) {
            StreamKind::Video => [],
            StreamKind::Audio => [self::Leave, self::Only, self::Except],
            StreamKind::Text => [self::Leave, self::Only, self::Except, self::None],
        };
    }

    /** Whether the mode reads the language list. */
    public function readsLanguages(): bool
    {
        return $this === self::Only || $this === self::Except;
    }
}
