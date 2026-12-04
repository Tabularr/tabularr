<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ResultMustBeHandledRule;

/**
 * @extends RuleTestCase<ResultMustBeHandledRule>
 */
final class ResultMustBeHandledRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new ResultMustBeHandledRule();
    }

    public function testFlagsOnlyDiscardedResults(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/result-must-be-handled.php'],
            [
                [
                    'Result is discarded - its message will be lost. Return it up the chain, '
                    . 'assign it for handling, or call ->log($resultHandler, __METHOD__) at the boundary.',
                    19, // Result::failure('boom'); inside discardsResult()
                ],
            ],
        );
    }
}
