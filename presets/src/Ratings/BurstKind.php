<?php

declare(strict_types=1);

namespace PresetSite\Ratings;

/**
 * What ratings look like that were made together.
 */
enum BurstKind: string
{
    /** Many ratings of one preset in an hour. */
    case Hour = 'hour';

    /** Ratings of one preset by accounts that GitHub made in the same week. */
    case Week = 'week';

    /** The same few accounts on the presets of one author. */
    case Author = 'author';

    /** How many accounts it takes. */
    public function least(): int
    {
        return match ($this) {
            self::Hour   => 8,
            self::Week   => 5,
            self::Author => 3,
        };
    }

    /** What was found, such as "9 accounts rated it within an hour". */
    public function sentence(int $accounts): string
    {
        return $accounts . match ($this) {
            self::Hour   => ' accounts rated it within an hour',
            self::Week   => ' accounts that rated it were made on GitHub within a week',
            self::Author => ' accounts rated three or more presets of this author, and little else',
        };
    }
}
