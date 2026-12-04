<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ResultGetValueRequiresSuccessCheckRule;

/**
 * @extends RuleTestCase<ResultGetValueRequiresSuccessCheckRule>
 */
final class ResultGetValueRequiresSuccessCheckRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new ResultGetValueRequiresSuccessCheckRule();
    }

    public function testFlagsGetValueWithoutPrecedingStatusCheck(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/result-getvalue-without-check.php'],
            [
                [
                    '$result->getValue() is called without a preceding success/failure check. '
                    . 'Call ->isSuccess(), ->isFailure(), or an equivalent status method first '
                    . 'to ensure the Result payload is safe to unwrap.',
                    28,  // getValueWithoutCheck()
                ],
                [
                    '$result->getValue() is called without a preceding success/failure check. '
                    . 'Call ->isSuccess(), ->isFailure(), or an equivalent status method first '
                    . 'to ensure the Result payload is safe to unwrap.',
                    35,  // getValueBeforeCheck(). Check AFTER getValue
                ],
                [
                    '$result->getValue() is called without a preceding success/failure check. '
                    . 'Call ->isSuccess(), ->isFailure(), or an equivalent status method first '
                    . 'to ensure the Result payload is safe to unwrap.',
                    92,  // resultParamWithoutCheck()
                ],
            ],
        );
    }
}
