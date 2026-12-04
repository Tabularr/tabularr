<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\FetchOneMustNotIncludeLimitRule;

/**
 * @extends RuleTestCase<FetchOneMustNotIncludeLimitRule>
 */
final class FetchOneMustNotIncludeLimitRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new FetchOneMustNotIncludeLimitRule(
            runnerClass: 'App\\Core\\Database\\SqliteStatementRunner',
            appendingMethods: ['fetchOne', 'fetchScalarInt'],
            wrappingMethods: ['exists'],
        );
    }

    public function testFlagsTopLevelLimitAndAllowsSubqueryLimit(): void
    {
        $appending = static fn(string $method): string => \sprintf(
            '%s() is passed SQL with a top-level LIMIT clause. fetchOne() appends its own '
            . 'LIMIT 1, so this becomes "... LIMIT 1 LIMIT 1" — which fails to prepare, making '
            . 'every call return a database failure. Remove the caller\'s LIMIT; fetchOne() '
            . 'already returns at most one row. A LIMIT inside a subquery is fine — only a '
            . 'top-level one is the defect.',
            $method,
        );

        $wrapping = static fn(string $method): string => \sprintf(
            '%s() is passed SQL with a top-level LIMIT clause. It has no effect — %s() already '
            . 'stops at the first matching row — and it only avoids fetchOne()\'s '
            . '"... LIMIT 1 LIMIT 1" prepare failure because %s() happens to wrap this SQL in a '
            . 'subquery first. Remove it.',
            $method,
            $method,
            $method,
        );

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/fetchone-must-not-include-limit.php'],
            [
                // The shipped deletePreset() shape.
                [$appending('fetchOne'), 26],
                // Lower-case keyword.
                [$appending('fetchOne'), 38],
                // Top-level LIMIT trailing a legitimate subquery LIMIT.
                [$appending('fetchOne'), 44],
                // LIMIT ... OFFSET.
                [$appending('fetchOne'), 54],
                // Concatenated literals.
                [$appending('fetchOne'), 60],
                // Delegating helper.
                [$appending('fetchScalarInt'), 66],
                // Wrapping helper. Redundant, not broken.
                [$wrapping('exists'), 72],
                // Named $sql argument.
                [$appending('fetchOne'), 78],
            ],
        );
    }
}
