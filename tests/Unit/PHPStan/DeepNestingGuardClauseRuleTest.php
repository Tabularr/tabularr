<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\DeepNestingGuardClauseRule;

/**
 * @extends RuleTestCase<DeepNestingGuardClauseRule>
 */
final class DeepNestingGuardClauseRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new DeepNestingGuardClauseRule(3);
    }

    public function testFlagsArrowAntiPattern(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/deep-nesting-guard-clause.php'],
            [
                // threeDeep. Head if on line 20, depth 3
                [
                    'Deep nesting in threeDeep(): 3 levels of nested if-statements, each the sole '
                    . 'content of the one above it, form an arrow anti-pattern. Flatten them '
                    . 'into early-return guard clauses (the happy path): invert each condition, '
                    . 'return/continue early, then let the main logic run flat.',
                    20,
                ],
                // fourDeep. Head if on line 34, depth 4
                [
                    'Deep nesting in fourDeep(): 4 levels of nested if-statements, each the sole '
                    . 'content of the one above it, form an arrow anti-pattern. Flatten them '
                    . 'into early-return guard clauses (the happy path): invert each condition, '
                    . 'return/continue early, then let the main logic run flat.',
                    34,
                ],
                // chainAfterStatement. Head if on line 52, depth 4
                [
                    'Deep nesting in chainAfterStatement(): 4 levels of nested if-statements, each the sole '
                    . 'content of the one above it, form an arrow anti-pattern. Flatten them '
                    . 'into early-return guard clauses (the happy path): invert each condition, '
                    . 'return/continue early, then let the main logic run flat.',
                    52,
                ],
            ],
        );
    }
}
