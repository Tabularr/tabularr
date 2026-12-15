<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * The order New Subtitles lists its titles in. The subtitles of one title always stay together, by
 * season, episode, and file name, so an order moves whole titles and never splits one.
 */
enum NewSubtitleOrder: string
{
    /** By the title's name. */
    case Title = 'title';

    /** The title with the newest subtitle first, by the time the subtitle's row shows, then by the title's name. */
    case Newest = 'newest';

    /** The order a request names, which is Title for an unknown or missing one. */
    public static function fromInput(string $value): self
    {
        return self::tryFrom(strtolower(trim($value))) ?? self::Title;
    }

    /** The order's name in the page's Sort menu. */
    public function label(): string
    {
        return match ($this) {
            self::Title => 'Title',
            self::Newest => 'Newest First',
        };
    }

    /** What the order does, which is the tooltip of its menu item. */
    public function description(): string
    {
        return match ($this) {
            self::Title => 'Lists the titles in alphabetical order',
            self::Newest => 'Lists the title with the newest subtitle first, and keeps the subtitles of a title together',
        };
    }
}
