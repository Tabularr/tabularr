<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

/**
 * Fixtures for {@see \Tests\PHPStan\Rules\MediaQueryMustBindValuesRule}. The rule is
 * configured in the test to treat this namespace as in-scope.
 */
final class MediaQueryBadConditions
{
    /**
     * Flagged: a condition builder that still returns ?string.
     */
    public function buildBadCondition(string $col): ?string
    {
        return $col . ' IS NULL';
    }

    /**
     * Flagged: a condition builder that returns string.
     */
    public function buildAnotherCondition(string $col): string
    {
        return $col . ' = 1';
    }

    /**
     * Flagged: quote-doubling escape (scalar replacement argument).
     */
    public function escapeLikeValue(string $value): string
    {
        return str_replace("'", "''", $value);
    }

    /**
     * Flagged: quote-doubling escape hidden inside a replacement array.
     */
    public function escapeArray(string $value): string
    {
        return str_replace(['\\', "'"], ['\\\\', "''"], $value);
    }
}

/**
 * None of these should be flagged.
 */
final class MediaQueryGoodConditions
{
    /**
     * OK: a condition builder that returns something other than string is fine
     * (in real code this is ?SqlFragment).
     */
    public function buildOkCondition(string $col): ?object
    {
        return null;
    }

    /**
     * OK: LIKE-wildcard escaping keeps `\ % _` but never doubles a quote.
     */
    public function escapeLikeWildcards(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * OK: a non-condition method returning string is not a condition builder.
     */
    public function renderName(string $name): string
    {
        return $name;
    }

    /**
     * OK: un-doubling an apostrophe reads the same two characters the other way round.
     * ASS subtitle text carries `''` where SRT wants `'`, which has nothing to do with SQL,
     * so the rule looks at the replacement argument rather than at any argument.
     */
    public function undoubleApostrophes(string $text): string
    {
        return str_replace("''", "'", $text);
    }
}

/**
 * A class on the rule's allowlist. Doubling a single quote builds a PowerShell literal as
 * well as a SQL one, and neither of these goes near a database.
 */
final class MediaQueryShellQuoting
{
    public function quoteForPowerShell(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }
}
