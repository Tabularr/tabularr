<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Naming;

/**
 * A property a Label change sets that the subtitle cannot hold, so the Apply leaves it out.
 *
 * A file name holds the language, `forced` and `sdh`, and keeps a `default` or `commentary`
 * tag it already has, so a new commentary tag is dropped, as are AD, original and a title. An
 * MP4 holds every flag except original. See docs/SUBTITLE_MANAGER.md "Label".
 */
enum SubtitleDroppedProperty: string
{
    case Commentary = 'commentary';
    case VisualImpaired = 'ad';
    case Original = 'original';
    case Title = 'title';

    /** The property as a warning names it. */
    public function label(): string
    {
        return match ($this) {
            self::Commentary => 'commentary',
            self::VisualImpaired => 'AD',
            self::Original => 'original',
            self::Title => 'a title',
        };
    }
}
