<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * A title's name with its year after it, as in "Lanternfish (2019)", where a person reads it.
 *
 * A stored name can already end with a year in parentheses, because the scanner keeps the year
 * of a folder named "Mommy Dearest (2025)" and Sonarr spells a show it has to tell apart that
 * way, so such a name is shown as it is and never gains a second year. A name that ends with a
 * year in square brackets is kept the same way, because the scanner reads the year of a folder
 * named "Angel's Egg [1985]" from the brackets as it does from parentheses, and a folder that
 * is nothing but that year keeps its whole name as the title.
 */
final class TitleYear
{
    public static function name(string $title, ?int $year): string
    {
        $title = trim($title);
        if ($title === '' || $year === null || $year <= 0 || preg_match('/(?:\(\d{4}\)|\[(?:19|20)\d{2}\])$/u', $title) === 1) {
            return $title;
        }

        return $title . ' (' . $year . ')';
    }
}
