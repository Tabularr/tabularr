<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ResultHappyPathBuriedRule;

/**
 * @extends RuleTestCase<ResultHappyPathBuriedRule>
 */
final class ResultHappyPathBuriedRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new ResultHappyPathBuriedRule();
    }

    public function testFlagsHappyPathBuried(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/result-happy-path-buried.php'],
            [
                // isSuccessWrapper. Line 35
                [
                    'Happy path buried: isSuccessWrapper() checks ->isSuccess() and wraps its main logic '
                    . "inside that block, then returns a default at line 44 outside it. "
                    . 'Flip to an early return on the failure/no-op case and let the '
                    . 'happy path run flat at the top level.',
                    35,
                ],
                // notIsFailureWrapper. Line 52
                [
                    'Happy path buried: notIsFailureWrapper() checks ->isFailure() and wraps its main logic '
                    . "inside that block, then returns a default at line 57 outside it. "
                    . 'Flip to an early return on the failure/no-op case and let the '
                    . 'happy path run flat at the top level.',
                    52,
                ],
            ],
        );
    }
}
