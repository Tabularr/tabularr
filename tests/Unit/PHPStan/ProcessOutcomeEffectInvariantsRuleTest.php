<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ProcessOutcomeEffectInvariantsRule;

/**
 * @extends RuleTestCase<ProcessOutcomeEffectInvariantsRule>
 */
final class ProcessOutcomeEffectInvariantsRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new ProcessOutcomeEffectInvariantsRule();
    }

    public function testFlagsEffectInvariantViolations(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/process-outcome-effect-invariants.php'],
            [
                [
                    'ProcessOutcome sets effect(s) markChanged alongside a non-evaluated resolution '
                    . '(markSkipped). Effects (changed/matched/would_change) are only valid on an '
                    . 'evaluated outcome.',
                    19,
                ],
                [
                    'ProcessOutcome sets effect(s) markMatched alongside a non-evaluated resolution '
                    . '(markFailed). Effects (changed/matched/would_change) are only valid on an '
                    . 'evaluated outcome.',
                    28,
                ],
                [
                    'ProcessOutcome sets both markChanged() and markWouldChange(), but they are mutually '
                    . 'exclusive — a real run changed something OR a dry run predicted it would, never both.',
                    37,
                ],
                [
                    'ProcessOutcome records a metadata change fact alongside markWouldChange(). A fact '
                    . 'asserts a change that HAPPENED and becomes a durable media_file_events row — a dry '
                    . 'run must report the projection only.',
                    46,
                ],
                [
                    'ProcessOutcome records a metadata change fact alongside markSkipped(). '
                    . 'A skipped outcome drops facts because it writes no history.',
                    55,
                ],
            ],
        );
    }
}
