<?php

declare(strict_types=1);

namespace App\Library\Models;

/**
 * The kinds of title art the browser asks for, by the name the artwork route takes.
 *
 * Each adapter maps a kind to its own image name, such as Plex's `thumb` for the poster.
 */
enum ArtworkKind: string
{
    case Poster = 'poster';
    case Fanart = 'fanart';
    case Banner = 'banner';
    case ClearLogo = 'clearlogo';
    case SquareArt = 'square';

    /** The {@see ArtworkFlags} bit a source sets when it holds this kind of art. */
    public function bit(): ?int
    {
        return match ($this) {
            self::Poster => ArtworkFlags::POSTER,
            self::Banner => ArtworkFlags::BANNER,
            self::Fanart => ArtworkFlags::FANART,
            self::ClearLogo, self::SquareArt => null,
        };
    }
}
