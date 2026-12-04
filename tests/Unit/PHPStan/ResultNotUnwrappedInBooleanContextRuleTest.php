<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ResultNotUnwrappedInBooleanContextRule;

/**
 * @extends RuleTestCase<ResultNotUnwrappedInBooleanContextRule>
 */
final class ResultNotUnwrappedInBooleanContextRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new ResultNotUnwrappedInBooleanContextRule();
    }

    public function testFlagsResultInBooleanContext(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/ResultBooleanContextFixture.php'],
            [
                // ifMethodCall: if ($this->returnsResult())
                [
                    'Result object used directly in a boolean context — objects are always truthy. '
                    . 'Unwrap first: use ->isFailure(), ->isSuccess(), ->isNoOp(), ->getValue(), '
                    . 'or another dedicated boolean method on Result.',
                    26,
                ],
                // ifVariable: if ($result)
                [
                    'Result object used directly in a boolean context — objects are always truthy. '
                    . 'Unwrap first: use ->isFailure(), ->isSuccess(), ->isNoOp(), ->getValue(), '
                    . 'or another dedicated boolean method on Result.',
                    36,
                ],
                // booleanNot: if (!$result). The $result inside BooleanNot
                [
                    'Result object used directly in a boolean context — objects are always truthy. '
                    . 'Unwrap first: use ->isFailure(), ->isSuccess(), ->isNoOp(), ->getValue(), '
                    . 'or another dedicated boolean method on Result.',
                    46,
                ],
                // booleanAnd: if ($result && true)
                [
                    'Result object used directly in a boolean context — objects are always truthy. '
                    . 'Unwrap first: use ->isFailure(), ->isSuccess(), ->isNoOp(), ->getValue(), '
                    . 'or another dedicated boolean method on Result.',
                    56,
                ],
                // booleanOr: if ($result || false)
                [
                    'Result object used directly in a boolean context — objects are always truthy. '
                    . 'Unwrap first: use ->isFailure(), ->isSuccess(), ->isNoOp(), ->getValue(), '
                    . 'or another dedicated boolean method on Result.',
                    66,
                ],
                // ternaryCondition: $result ? 'a' : 'b'
                [
                    'Result object used directly in a boolean context — objects are always truthy. '
                    . 'Unwrap first: use ->isFailure(), ->isSuccess(), ->isNoOp(), ->getValue(), '
                    . 'or another dedicated boolean method on Result.',
                    76,
                ],
                // whileLoop: while ($this->returnsResult())
                [
                    'Result object used directly in a boolean context — objects are always truthy. '
                    . 'Unwrap first: use ->isFailure(), ->isSuccess(), ->isNoOp(), ->getValue(), '
                    . 'or another dedicated boolean method on Result.',
                    82,
                ],
                // elseifCondition: elseif ($result)
                [
                    'Result object used directly in a boolean context — objects are always truthy. '
                    . 'Unwrap first: use ->isFailure(), ->isSuccess(), ->isNoOp(), ->getValue(), '
                    . 'or another dedicated boolean method on Result.',
                    94,
                ],
                // forLoop: for ($i = 0; $result; $i++)
                [
                    'Result object used directly in a boolean context — objects are always truthy. '
                    . 'Unwrap first: use ->isFailure(), ->isSuccess(), ->isNoOp(), ->getValue(), '
                    . 'or another dedicated boolean method on Result.',
                    104,
                ],
                // doWhileLoop: do { } while ($result)
                [
                    'Result object used directly in a boolean context — objects are always truthy. '
                    . 'Unwrap first: use ->isFailure(), ->isSuccess(), ->isNoOp(), ->getValue(), '
                    . 'or another dedicated boolean method on Result.',
                    116,
                ],
            ],
        );
    }
}
