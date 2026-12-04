<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Web\Config\Icon;

/**
 * The glyphs that stand for a media kind: a library of the kind, one title of it and one entry.
 *
 * `MediaKind` owns the words, and the glyphs stay in the web layer with the rest of the icons.
 */
final class MediaKindIcons
{
    /** A library path of this kind, or of no kind. */
    public static function library(?MediaKind $kind): Icon
    {
        return match ($kind) {
            MediaKind::Movie  => Icon::MovieType,
            MediaKind::Series => Icon::SeriesType,
            MediaKind::Music  => Icon::MusicLibraryType,
            null              => Icon::OtherLibraryType,
        };
    }

    /** One title of this kind. */
    public static function title(MediaKind $kind): Icon
    {
        return match ($kind) {
            MediaKind::Movie  => Icon::MovieType,
            MediaKind::Series => Icon::SeriesType,
            MediaKind::Music  => Icon::AlbumType,
        };
    }

    /** One entry of a title of this kind, or null when the kind has no entries. */
    public static function entry(MediaKind $kind): ?Icon
    {
        return match ($kind) {
            MediaKind::Movie  => null,
            MediaKind::Series => Icon::EpisodeType,
            MediaKind::Music  => Icon::TrackType,
        };
    }
}
