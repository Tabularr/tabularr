<?php

declare(strict_types=1);

namespace App\Web\Presenters\Fixture;

/** Allowed: a regular expression's group, a count through the formatter, and a parenthesis that is no plural. */
final class NoPluralInParentheses
{
    public function pattern(): string
    {
        return '/Subtitle(s)? by|Caption(s|ed)? by|Translat(ion(s)*)|Movie(s)+|File(s){1,2}/ui';
    }

    public function counted(int $n): string
    {
        return 'Added ' . $n . ' files.';
    }

    public function aside(): string
    {
        return 'Read the rows (sorted by name).';
    }
}
