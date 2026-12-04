<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ResultNotCheckedAfterAssignRule;

/**
 * @extends RuleTestCase<ResultNotCheckedAfterAssignRule>
 */
final class ResultNotCheckedAfterAssignRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new ResultNotCheckedAfterAssignRule();
    }

    public function testFlagsUncheckedResultAssignments(): void
    {
        $errorMessage = static fn(string $var): string => "Result assigned to \$$var is never status-checked. "
            . "Its success or failure is silently ignored. "
            . "Call ->isSuccess(), ->isFailure(), ->isNoOp(), ->isFailureOrNoOp(), etc., "
            . "return it up the call chain, or consume it via ->log(\$resultHandler, __METHOD__).";

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/ResultNotCheckedAfterAssignFixture.php'],
            [
                // assignedThenGetValue: $result = $this->returnsResult(); then getValue() only
                [$errorMessage('result'), 32],
                // assignedThenGetMessage: $result = $this->returnsResult(); then getMessage() only
                [$errorMessage('result'), 39],
                // assignedAndNeverUsed: $result = $this->returnsResult(); never used
                [$errorMessage('result'), 46],
            ],
        );
    }
}
