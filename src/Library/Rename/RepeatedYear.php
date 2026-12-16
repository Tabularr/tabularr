<?php

declare(strict_types=1);

namespace App\Library\Rename;

/**
 * Keeps a release year once where a name holds the same year in parentheses twice in a row, as
 * `Titanic (2002) (2002)`, which a format writes when the title already ends in its year.
 *
 * Only copies of one year that follow each other count, so `Blade Runner 2049 (2017)` and
 * `2012 (2009)` keep their names. The file and folder names Sonarr and Radarr suggest and the
 * folder names the Naming Formats give all pass through here.
 */
final class RepeatedYear
{
    public static function keptOnce(string $name): string
    {
        return preg_replace('/\s*\((\d{4})\)(?:\s*\(\1\))+/', ' ($1)', $name) ?? $name;
    }
}
