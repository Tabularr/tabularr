<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\MediaQueryMustBindValuesRule;

/**
 * @extends RuleTestCase<MediaQueryMustBindValuesRule>
 */
final class MediaQueryMustBindValuesRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        // Scope the rule to the fixture namespace so its classes are analyzed.
        return new MediaQueryMustBindValuesRule(
            namespacePrefixes: ['Tests\\PHPStan\\data\\'],
            allowlistedClasses: ['Tests\\PHPStan\\data\\MediaQueryShellQuoting'],
        );
    }

    public function testFlagsQuoteDoublingAndStringReturningConditions(): void
    {
        $returnMessage = static fn(string $method): string => \sprintf(
            'Condition builder %s() must return SqlFragment (or ?SqlFragment), not string — '
            . 'filter values must be bound, not quoted into SQL.',
            $method,
        );

        $quoteDoublingMessage = 'Quote-doubling escape (str_replace with a "\'\'" replacement). A value '
            . 'belongs in a placeholder and is bound through SqlFragment, and an identifier goes '
            . 'through SqlIdentifier::quote(). Hand-escaping a value into a SQL string literal is '
            . 'the one thing neither of those leaves room for.';

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/media-query-must-bind-values.php'],
            [
                [$returnMessage('buildBadCondition'), 16],
                [$returnMessage('buildAnotherCondition'), 24],
                [$quoteDoublingMessage, 34],
                [$quoteDoublingMessage, 42],
            ],
        );
    }
}
