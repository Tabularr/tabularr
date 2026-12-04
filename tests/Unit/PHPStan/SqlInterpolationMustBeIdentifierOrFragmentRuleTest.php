<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\SqlInterpolationMustBeIdentifierOrFragmentRule;

/**
 * @extends RuleTestCase<SqlInterpolationMustBeIdentifierOrFragmentRule>
 */
final class SqlInterpolationMustBeIdentifierOrFragmentRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        // Scope the rule to the fixture namespace so its classes are analyzed.
        return new SqlInterpolationMustBeIdentifierOrFragmentRule(
            namespacePrefixes: ['Tests\\PHPStan\\data\\'],
        );
    }

    public function testFlagsOnlyAHoleItCannotReadAsAnIdentifier(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/sql-interpolation-must-be-identifier-or-fragment.php'],
            [
                [$this->message('fetchAll', '$table', 'string'), 124],
                [$this->message('fetchAll', 'implode()', 'string'), 134],
                [$this->message('querySingle', 'escapeString()', 'string'), 144],
            ],
        );
    }

    private function message(string $method, string $hole, string $type): string
    {
        return \sprintf(
            'The SQL passed to %s() carries a hole (%s, of type %s) that this rule cannot read as '
            . 'an identifier. A value belongs in a placeholder and is bound; what is interpolated '
            . 'is a table or column name, an integer, a SqlFragment->sql, an enum or MediaServerService sqlLiteral(), or '
            . 'a placeholder run built by implode over array_fill. Route the name through '
            . 'SqlIdentifier::quote(), or, if the value really is decided by this code and not by '
            . 'a request, say so at the site with /* sql-identifier: <where it was validated> */.',
            $method,
            $hole,
            $type,
        );
    }
}
