<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\TaskResultMustCarryReportRule;

/**
 * @extends RuleTestCase<TaskResultMustCarryReportRule>
 */
final class TaskResultMustCarryReportRuleTest extends RuleTestCase
{
    private const string NS = 'Tests\\PHPStan\\data\\TaskReport\\';

    protected function getRule(): Rule
    {
        return new TaskResultMustCarryReportRule(
            baseProcessorClass: 'App\\Tasks\\Batch\\Processors\\AbstractBatchProcessor',
            taskNamespacePrefixes: [self::NS],
            resultClass: 'App\\Core\\Models\\Result',
            outcomeClass: 'App\\Tasks\\Batch\\Results\\ProcessOutcome',
            builderClass: 'App\\Tasks\\Batch\\Results\\ProcessOutcomeBuilder',
            allowlist: [
                self::NS . 'AllowlistedTask'     => [TaskResultMustCarryReportRule::NO_OP],
                self::NS . 'StaleAllowlistTask' => [TaskResultMustCarryReportRule::NO_OP],
            ],
        );
    }

    /** Each result shape that reaches the monitor without a reason is flagged, and only those. */
    public function testFlagsEveryResultWithoutAReport(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/task-result-must-carry-report.php'], [
            [self::NS . 'BareNoOpTask returns Result::noOp(), which the task monitor shows as "No change" with no reason. Return ItemResult::unchanged() with the report that says why.', 20],
            [self::NS . 'DryRunTask returns Result::dryRunNoOp(), which carries no report. Return a would-change ProcessOutcome with the report a real run would write.', 28],
            [self::NS . 'OutcomeTask builds a ProcessOutcome::evaluated() with no report. Attach the FileReport that says what happened to the file.', 37],
            [self::NS . 'OutcomeTask builds a ProcessOutcomeBuilder with no report. Attach the FileReport that says what happened to the file.', 40],
            [self::NS . 'PassthroughTask returns $read unchanged after a failure or no-op check, so a shared service words the monitor\'s reason. Wrap it in the task\'s own cause with ->withCause(), or return ItemResult::unchanged().', 63],
            [self::NS . 'FailureTask builds a Result::commandFailure() whose first line is not fixed text. Put the cause first and the path, id or tool message on a later line or in ->withCause().', 83],
            [self::NS . 'FailureTask builds a Result::commandFailure() whose first line is not fixed text. Put the cause first and the path, id or tool message on a later line or in ->withCause().', 88],
            [self::NS . 'BareSuccessTask returns a bare Result::success() from processItem(), which records the file with no report. Return a ProcessOutcome with its report.', 98],
            [self::NS . 'StaleAllowlistTask is allowlisted for noOp in phpstan.neon but no longer has one. Remove the entry.', 110],
            [self::NS . 'NestedPassthroughTask returns $cleaned unchanged after a failure or no-op check, so a shared service words the monitor\'s reason. Wrap it in the task\'s own cause with ->withCause(), or return ItemResult::unchanged().', 135],
            [self::NS . 'OwnHelperTask returns $copy unchanged after a failure or no-op check, so a shared service words the monitor\'s reason. Wrap it in the task\'s own cause with ->withCause(), or return ItemResult::unchanged().', 176],
            [self::NS . 'ReassignedHelperTask returns $step unchanged after a failure or no-op check, so a shared service words the monitor\'s reason. Wrap it in the task\'s own cause with ->withCause(), or return ItemResult::unchanged().', 195],
        ]);
    }
}
