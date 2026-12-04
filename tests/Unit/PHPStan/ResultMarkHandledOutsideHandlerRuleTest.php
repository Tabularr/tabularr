<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ResultMarkHandledOutsideHandlerRule;

/**
 * @extends RuleTestCase<ResultMarkHandledOutsideHandlerRule>
 */
final class ResultMarkHandledOutsideHandlerRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new ResultMarkHandledOutsideHandlerRule();
    }

    public function testFlagsMarkHandledOutsideHandler(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/result-mark-handled-outside-handler.php'],
            [
                [
                    'Result::markHandled() may only be called by ResultHandler — '
                    . 'log the result instead of marking it handled.',
                    14,
                ],
            ],
        );
    }
}
