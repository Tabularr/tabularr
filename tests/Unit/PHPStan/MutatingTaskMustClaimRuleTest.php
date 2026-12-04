<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\MutatingTaskMustClaimRule;

/**
 * @extends RuleTestCase<MutatingTaskMustClaimRule>
 */
final class MutatingTaskMustClaimRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new MutatingTaskMustClaimRule(
            baseProcessorClass: 'Tests\\PHPStan\\data\\FakeBatchProcessorBase',
            taskAttributeClass: 'Tests\\PHPStan\\data\\FakeTaskAttribute',
        );
    }

    public function testFlagsMutatingProcessItemWithoutClaimCall(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/mutating-task-must-claim.php'],
            [
                [
                    'Tests\\PHPStan\\data\\MutatingTaskWithoutClaim declares mutatesFiles: true and implements '
                    . 'processItem() but never calls claimFileForMutation(). Claim the file at the exact point '
                    . 'the task has decided a change WILL happen (right after the dry-run gate, before the '
                    . 'first mutating operation) — without it the mutation runs unserialized against '
                    . 'concurrent workers.',
                    61,
                ],
                [
                    'Tests\\PHPStan\\data\\ImplicitlyMutatingTaskWithoutClaim declares mutatesFiles: true and implements '
                    . 'processItem() but never calls claimFileForMutation(). Claim the file at the exact point '
                    . 'the task has decided a change WILL happen (right after the dry-run gate, before the '
                    . 'first mutating operation) — without it the mutation runs unserialized against '
                    . 'concurrent workers.',
                    71,
                ],
            ],
        );
    }
}
