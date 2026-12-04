<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags methods that bury their happy path inside a *success* check instead of
 * using an early-return guard on the failure case.
 *
 * The anti-pattern (the success branch wraps the body, trivial default after):
 *   if ($result->isSuccess()) { ... all the work ...; return $work; }
 *   return $default;
 *
 * The fix:
 *   if ($result->isFailure()) { return $default; }
 *   ... happy path, flat ...
 *   return $work;
 *
 * Polarity matters. Failure-side guards are NOT flagged
 *
 * A non-negated `isFailure()` / `isNoOp()` / `isFailureOrNoOp()` early return is
 * the *recommended* guard-clause pattern (the happy path already runs flat below
 * it), so it is never flagged. Even when the guard block also logs before
 * returning. Only the success polarity wraps the body:
 *   - non-negated `isSuccess()`, or
 *   - negated failure/no-op checks: `!$result->isFailure()`, `!$result->isNoOp()`.
 *
 * To stay conservative, the trailing default `return` must be the *immediate*
 * next statement after the wrapper block; an early success-return followed by
 * substantial fallback logic is a legitimate short-circuit, not a buried body.
 *
 * @implements Rule<Node>
 */
final class ResultHappyPathBuriedRule implements Rule
{
    /** Success-polarity checks when used non-negated (lowercase). */
    private const array SUCCESS_CHECKS = [
        'issuccess',
    ];

    /** Failure/no-op checks that become success-polarity when negated (lowercase). */
    private const array FAILURE_CHECKS = [
        'isfailure',
        'isnoop',
        'isfailureornoop',
    ];

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof ClassMethod && !$node instanceof Function_) {
            return [];
        }

        $stmts = $node->stmts ?? [];
        if ($stmts === []) {
            return [];
        }

        $errors = [];
        $methodName = (string) ($node->name->name ?? '');

        // Walk top-level statements looking for the anti-pattern:
        // an if-block that checks a Result status, followed by a return
        // at the same (top) level.
        $count = count($stmts);
        for ($i = 0; $i < $count; $i++) {
            $stmt = $stmts[$i];

            if (!$stmt instanceof If_) {
                continue;
            }

            // Must check a Result status with SUCCESS polarity in its condition
            // (non-negated isSuccess, or negated isFailure/isNoOp). Failure-side
            // guards are the recommended pattern and are intentionally ignored.
            if (!$this->isSuccessPolarityCheck($stmt)) {
                continue;
            }

            // The if-block must contain more than a trivial single-statement
            // bail-out (to avoid flagging genuine guard clauses).
            if ($this->isTrivialBlock($stmt)) {
                continue;
            }

            // An if/elseif/else chain already handles both branches explicitly;
            // "flip to an early return" does not cleanly apply, so skip it to
            // avoid false positives.
            if ($stmt->else !== null || $stmt->elseifs !== []) {
                continue;
            }

            // The wrapper block must terminate with the buried happy-path
            // return/throw. If it merely runs side effects and falls through,
            // it is not the "happy path buried" shape and flipping is awkward.
            if (!$this->blockEndsInReturnOrThrow($stmt)) {
                continue;
            }

            // The trailing default must be the IMMEDIATE next statement. A
            // success-return followed by more work is a short-circuit, not a
            // buried body, so we do not flag it.
            if (!$this->hasImmediateTrailingReturn($stmts, $i)) {
                continue;
            }

            $statusMethod = $this->detectedStatusMethod($stmt);
            $returnLine = $stmts[$i + 1]->getStartLine();

            $errors[] = RuleErrorBuilder::message(sprintf(
                'Happy path buried: %s() checks ->%s() and wraps its main logic inside '
                . 'that block, then returns a default at line %d outside it. '
                . 'Flip to an early return on the failure/no-op case and let the '
                . 'happy path run flat at the top level.',
                $methodName,
                $statusMethod,
                $returnLine,
            ))
                ->identifier('result.happyPathBuried')
                ->line($stmt->getStartLine())
                ->build();
        }

        return $errors;
    }

    /**
     * True only when the If_ condition has SUCCESS polarity. I.e. its TRUE
     * branch is the happy path: a non-negated `isSuccess()`, or a negated
     * failure/no-op check (`!isFailure()`, `!isNoOp()`, `!isFailureOrNoOp()`).
     *
     * Non-negated failure/no-op checks are guard clauses (failure handled
     * first, happy path flat below) and are deliberately NOT matched.
     */
    private function isSuccessPolarityCheck(If_ $if): bool
    {
        $cond = $if->cond;
        $negated = false;
        if ($cond instanceof Node\Expr\BooleanNot) {
            $negated = true;
            $cond = $cond->expr;
        }

        if (!$cond instanceof MethodCall && !$cond instanceof NullsafeMethodCall) {
            return false;
        }

        if (!$cond->name instanceof Identifier) {
            return false;
        }

        $name = strtolower($cond->name->toString());

        if (!$negated) {
            return in_array($name, self::SUCCESS_CHECKS, true);
        }

        return in_array($name, self::FAILURE_CHECKS, true);
    }

    /**
     * True if the if-block is just a single return/throw/assign. I.e. it
     * looks like a legitimate guard clause, not a wrapper around the body.
     * (A `throw` statement is a Stmt\Expression wrapping an Expr\Throw_.)
     */
    private function isTrivialBlock(If_ $if): bool
    {
        if (count($if->stmts) > 1) {
            return false;
        }

        // Single statement. Guard clause unless it's another if/foreach/etc.
        $only = $if->stmts[0] ?? null;
        return $only instanceof Return_
            || $only instanceof Node\Stmt\Expression;
    }

    /**
     * True if the if-block's last statement is a return or throw. The buried
     * happy-path result that should become the flat, top-level return.
     */
    private function blockEndsInReturnOrThrow(If_ $if): bool
    {
        if ($if->stmts === []) {
            return false;
        }

        $last = $if->stmts[count($if->stmts) - 1];
        if ($last instanceof Return_) {
            return true;
        }

        // A `throw` statement is a Stmt\Expression wrapping an Expr\Throw_.
        return $last instanceof Node\Stmt\Expression
            && $last->expr instanceof Node\Expr\Throw_;
    }

    /**
     * True if the statement IMMEDIATELY following the if-block (at $pos) is a
     * top-level return. The trivial default that the buried happy path falls
     * through to. Requiring immediacy avoids flagging legitimate early
     * success-returns that are followed by more fallback logic.
     *
     * @param Node\Stmt[] $stmts
     */
    private function hasImmediateTrailingReturn(array $stmts, int $pos): bool
    {
        return ($stmts[$pos + 1] ?? null) instanceof Return_;
    }

    private function detectedStatusMethod(If_ $if): string
    {
        $cond = $if->cond;
        if ($cond instanceof Node\Expr\BooleanNot) {
            $cond = $cond->expr;
        }
        /** @var MethodCall|NullsafeMethodCall $cond */
        $name = $cond->name;
        \assert($name instanceof Identifier);
        return $name->toString();
    }
}
