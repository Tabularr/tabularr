<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\ScriptTaskApi;

/** Formats integer counts with US grouping and caller-supplied noun forms. */
#[ScriptTaskApi('The one way the app words a count.')]
final class CountFormatter
{
    public static function format(int $count): string
    {
        return number_format($count, 0, '.', ',');
    }

    /** Selects the singular form only for 1 and preserves the supplied forms verbatim. */
    public static function withNoun(int $count, string $singular, string $plural): string
    {
        return self::format($count) . ' ' . self::noun($count, $singular, $plural);
    }

    /** The noun alone, for a count the view sets in markup of its own, such as a large figure. */
    public static function noun(int $count, string $singular, string $plural): string
    {
        return $count === 1 ? $singular : $plural;
    }
}
