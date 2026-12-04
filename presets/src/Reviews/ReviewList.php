<?php

declare(strict_types=1);

namespace PresetSite\Reviews;

/**
 * The lists of versions on the review page, by their path below it.
 */
enum ReviewList: string
{
    case Waiting = '';
    case Public = 'public';
    case Refused = 'refused';
    case Removed = 'removed';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'Waiting',
            self::Public  => 'Public',
            self::Refused => 'Refused',
            self::Removed => 'Removed',
        };
    }

    /** What the page says when the list is empty. */
    public function emptyText(): string
    {
        return match ($this) {
            self::Waiting => 'Nothing waits.',
            self::Public  => 'Nothing that people made is public.',
            self::Refused => 'Nothing was refused.',
            self::Removed => 'Nothing was removed.',
        };
    }
}
