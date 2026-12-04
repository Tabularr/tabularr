<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Enforces the {@see \App\Tasks\Batch\Results\ProcessOutcome} effect invariants on
 * a {@see \App\Tasks\Batch\Results\ProcessOutcomeBuilder} fluent chain (replacing
 * the retired single-disposition rule). Four invariants:
 *
 * 1. Effects only on an evaluated resolution. `markChanged()`/`markMatched()`/
 *    `markWouldChange()` describe what evaluation discovered, so they are only valid
 *    when the resolution is Evaluated. A chain that sets a non-evaluated resolution
 *    (`markSkipped()` / `markFailed()`) AND an effect is contradictory.
 * 2. `changed` and `wouldChange` are mutually exclusive. A real run changed
 *    something (changed) OR a dry run predicted it would (wouldChange), never both.
 * 3. A metadata fact is never recorded on a projection.
 *    `recordMetadataChange()` asserts a change that HAPPENED, and each fact becomes
 *    a durable `media_file_events` row; pairing it with `markWouldChange()` would
 *    write a dry run's imagination into the permanent record.
 * 4. Facts survive a failed outcome because accepted changes remain true. A skipped
 *    outcome drops facts because it writes no history.
 *
 * Detected (flagged)
 *
 *   (new ProcessOutcomeBuilder())->markSkipped()->markChanged()->build()   // effect on non-evaluated
 *   (new ProcessOutcomeBuilder())->markChanged()->markWouldChange()->build() // changed + would-change
 *   (new ProcessOutcomeBuilder())->markWouldChange()->recordMetadataChange($f)->build() // fact on a dry run
 *   (new ProcessOutcomeBuilder())->markSkipped()->recordMetadataChange($f)->build() // fact on a skip
 *
 * Allowed (not flagged)
 *
 *   (new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate()->build()   // effect on evaluated
 *   (new ProcessOutcomeBuilder())->markSkipped()->build()                       // resolution only
 *   (new ProcessOutcomeBuilder())->markMatched()->build()                       // one effect, evaluated
 *   (new ProcessOutcomeBuilder())->recordMetadataChange($fact)->build()          // fact on evaluated
 *   (new ProcessOutcomeBuilder())->recordMetadataChange($fact)->markFailed()->build() // fact before failure
 *
 * Only unconditional setters count (a bare `markX()` or literal `markX(true)`),
 * so the compute-then-set pattern (`markChanged($cond)`) is never flagged. The rule
 * anchors on the terminal `->build()` and walks the `->var` chain back to the
 * originating `new ProcessOutcomeBuilder()`.
 *
 * @implements Rule<MethodCall>
 */
final class ProcessOutcomeEffectInvariantsRule implements Rule
{
    /** Resolution setters that make the resolution NOT Evaluated. */
    private const array NON_EVALUATED_RESOLUTION_SETTERS = ['markSkipped', 'markFailed'];

    /** The orthogonal effect setters (valid only on an evaluated resolution). */
    private const array EFFECT_SETTERS = ['markChanged', 'markMatched', 'markWouldChange'];

    /**
     * Setters recording non-file evidence. Unlike the flag setters these take a
     * value object rather than a bool, so there is no conditional form to exempt:
     * any call records a fact.
     */
    private const array FACT_SETTERS = ['recordMetadataChange'];

    private const string BUILDER_CLASS = 'ProcessOutcomeBuilder';

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof MethodCall);

        if (!$node->name instanceof Identifier || $node->name->toString() !== 'build') {
            return [];
        }

        $nonEvaluated = [];
        $effects = [];
        $facts = [];
        $expr = $node->var;
        while ($expr instanceof MethodCall) {
            if ($expr->name instanceof Identifier) {
                $method = $expr->name->toString();
                if (in_array($method, self::FACT_SETTERS, true)) {
                    $facts[] = $method;
                } elseif ($this->isUnconditionalTrue($expr)) {
                    if (in_array($method, self::NON_EVALUATED_RESOLUTION_SETTERS, true)) {
                        $nonEvaluated[] = $method;
                    } elseif (in_array($method, self::EFFECT_SETTERS, true)) {
                        $effects[] = $method;
                    }
                }
            }
            $expr = $expr->var;
        }

        $rootIsBuilder = $expr instanceof New_
            && $expr->class instanceof Name
            && $expr->class->getLast() === self::BUILDER_CLASS;
        if (!$rootIsBuilder) {
            return [];
        }

        $errors = [];

        if ($facts !== [] && in_array('markSkipped', $nonEvaluated, true)) {
            $errors[] = RuleErrorBuilder::message(
                'ProcessOutcome records a metadata change fact alongside markSkipped(). '
                . 'A skipped outcome drops facts because it writes no history.',
            )
                ->identifier('processOutcome.factOnSkipped')
                ->line($node->name->getStartLine())
                ->build();
        }

        if ($effects !== [] && $nonEvaluated !== []) {
            $errors[] = RuleErrorBuilder::message(sprintf(
                'ProcessOutcome sets effect(s) %s alongside a non-evaluated resolution (%s). '
                . 'Effects (changed/matched/would_change) are only valid on an evaluated outcome.',
                implode(', ', array_reverse($effects)),
                implode(', ', array_reverse($nonEvaluated)),
            ))
                ->identifier('processOutcome.effectOnNonEvaluated')
                ->line($node->name->getStartLine())
                ->build();
        }

        if (in_array('markChanged', $effects, true) && in_array('markWouldChange', $effects, true)) {
            $errors[] = RuleErrorBuilder::message(
                'ProcessOutcome sets both markChanged() and markWouldChange(), but they are mutually '
                . 'exclusive — a real run changed something OR a dry run predicted it would, never both.',
            )
                ->identifier('processOutcome.changedAndWouldChange')
                ->line($node->name->getStartLine())
                ->build();
        }

        if ($facts !== [] && in_array('markWouldChange', $effects, true)) {
            $errors[] = RuleErrorBuilder::message(
                'ProcessOutcome records a metadata change fact alongside markWouldChange(). A fact '
                . 'asserts a change that HAPPENED and becomes a durable media_file_events row — a dry '
                . 'run must report the projection only.',
            )
                ->identifier('processOutcome.factOnWouldChange')
                ->line($node->name->getStartLine())
                ->build();
        }

        return $errors;
    }

    /**
     * A setter counts only when unconditional: a bare `markX()` (defaults to true)
     * or an explicit literal `markX(true)`.
     */
    private function isUnconditionalTrue(MethodCall $call): bool
    {
        $args = $call->getArgs();
        if ($args === []) {
            return true;
        }

        $value = $args[0]->value;

        return $value instanceof Node\Expr\ConstFetch
            && strtolower($value->name->toString()) === 'true';
    }
}
