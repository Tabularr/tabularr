<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

use App\Config\Model\MediaKind;

/** The Show filter of the New Subtitles page, which picks rows by the kind of their title. */
enum NewSubtitleShow: string
{
    case All = 'all';
    case Movies = 'movies';
    case Shows = 'shows';

    /** The `media_titles.kind` this choice keeps, or null for every kind. */
    public function titleKind(): ?string
    {
        return match ($this) {
            self::All => null,
            self::Movies => MediaKind::Movie->titleKind(),
            self::Shows => MediaKind::Series->titleKind(),
        };
    }
}
