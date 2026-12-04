<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\TryCatch;
use PhpParser\Node\Stmt\While_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags the "arrow anti-pattern": a chain of nested `if` statements where each
 * one is the *sole* content of the one above it and none has an `else`/`elseif`
 * branch. That exact shape can always be flattened into early-return guard
 * clauses (the happy path). Invert each condition, bail early, then let the
 * real work run flat.
 *
 * The anti-pattern (flagged at 3+ deep):
 *   if ($a) {
 *       if ($b) {
 *           if ($c) {
 *               doWork();
 *           }
 *       }
 *   }
 *
 * The fix (happy path):
 *   if (!$a) { return; }
 *   if (!$b) { return; }
 *   if (!$c) { return; }
 *   doWork();
 *
 * Deliberately conservative. It only triggers on the unambiguous case where
 * each nested `if` is the *only* statement in its parent and has no `else`. It
 * does NOT count loops/try as nesting, and it does NOT fire on `if`s that carry
 * sibling statements or `else` branches, because flattening those is a judgment
 * call rather than a mechanical inversion. The goal is to catch code that was
 * needlessly nested, not to force every method to be broken up.
 *
 * @implements Rule<Node>
 */
final class DeepNestingGuardClauseRule implements Rule
{
    /**
     * Minimum length of a sole-child, else-free `if` chain before it is
     * flagged. A depth of 3 means three nested `if`s that could each become a
     * guard clause.
     */
    private readonly int $maxNestingDepth;

    public function __construct(int $maxNestingDepth = 3)
    {
        $this->maxNestingDepth = $maxNestingDepth;
    }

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

        $methodName = (string) ($node->name->name ?? '');

        $errors = [];
        // Object-ids of `if`s that are inner members of an already-reported
        // chain, so we never double-report links of the same chain.
        $covered = [];

        $this->inspect($stmts, $methodName, $errors, $covered);

        return $errors;
    }

    /**
     * Recursively walk statement lists, reporting the head of any qualifying
     * nested-if chain and descending past it to find independent chains.
     *
     * @param Node\Stmt[]            $stmts
     * @param list<\PHPStan\Rules\IdentifierRuleError> $errors
     * @param array<int, true>       $covered
     */
    private function inspect(array $stmts, string $methodName, array &$errors, array &$covered): void
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof If_) {
                $depth = $this->chainLength($stmt);

                if ($depth >= $this->maxNestingDepth && !isset($covered[spl_object_id($stmt)])) {
                    $errors[] = RuleErrorBuilder::message(sprintf(
                        'Deep nesting in %s(): %d levels of nested if-statements, each the sole '
                        . 'content of the one above it, form an arrow anti-pattern. Flatten them '
                        . 'into early-return guard clauses (the happy path): invert each condition, '
                        . 'return/continue early, then let the main logic run flat.',
                        $methodName,
                        $depth,
                    ))
                        ->identifier('control.deepNesting')
                        ->line($stmt->getStartLine())
                        ->build();

                    // Mark every inner link of this chain as covered and keep
                    // scanning the innermost block for unrelated chains.
                    $innermost = $this->markChainAndReturnInnermost($stmt, $covered);
                    $this->inspect($innermost->stmts, $methodName, $errors, $covered);
                    continue;
                }

                // Not a chain head. Inspect every branch normally.
                $this->inspect($stmt->stmts, $methodName, $errors, $covered);
                foreach ($stmt->elseifs as $elseif) {
                    $this->inspect($elseif->stmts, $methodName, $errors, $covered);
                }
                if ($stmt->else !== null) {
                    $this->inspect($stmt->else->stmts, $methodName, $errors, $covered);
                }
                continue;
            }

            foreach ($this->childStmtLists($stmt) as $childStmts) {
                $this->inspect($childStmts, $methodName, $errors, $covered);
            }
        }
    }

    /**
     * Length of the sole-child, else-free `if` chain rooted at $if. A chain
     * extends only while the current `if` has no else/elseif and its body is
     * exactly one further `if`.
     */
    private function chainLength(If_ $if): int
    {
        if ($if->else !== null || $if->elseifs !== []) {
            return 1;
        }

        if (count($if->stmts) === 1 && $if->stmts[0] instanceof If_) {
            return 1 + $this->chainLength($if->stmts[0]);
        }

        return 1;
    }

    /**
     * Mark the inner links of the chain as covered (so they are not reported
     * again) and return the innermost `if` whose body holds the real work.
     *
     * @param array<int, true> $covered
     */
    private function markChainAndReturnInnermost(If_ $if, array &$covered): If_
    {
        $current = $if;
        while (
            $current->else === null
            && $current->elseifs === []
            && count($current->stmts) === 1
            && $current->stmts[0] instanceof If_
        ) {
            $current = $current->stmts[0];
            $covered[spl_object_id($current)] = true;
        }

        return $current;
    }

    /**
     * Statement lists nested inside non-if control structures. Loops and
     * try/catch introduce necessary nesting, so we descend into them but never
     * count them toward the if-chain depth.
     *
     * @return list<Node\Stmt[]>
     */
    private function childStmtLists(Node $stmt): array
    {
        if ($stmt instanceof Foreach_
            || $stmt instanceof For_
            || $stmt instanceof While_
            || $stmt instanceof Do_
        ) {
            return [$stmt->stmts];
        }

        if ($stmt instanceof TryCatch) {
            $lists = [$stmt->stmts];
            foreach ($stmt->catches as $catch) {
                $lists[] = $catch->stmts;
            }
            if ($stmt->finally !== null) {
                $lists[] = $stmt->finally->stmts;
            }
            return $lists;
        }

        return [];
    }
}
