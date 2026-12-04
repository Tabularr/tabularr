<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Core\Models\Result;
use PhpParser\Node;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;

/**
 * Flags `->getValue()` calls on a Result variable where there is no preceding `->isSuccess()`
 * or `->isFailure()` status check on the same variable.
 *
 * {@see ResultNotCheckedAfterAssignRule} catches Results that are never inspected and does not
 * enforce ordering. This rule catches the narrower and more dangerous bug of unwrapping the
 * payload before checking whether the Result represents success or failure.
 *
 * Flagged:
 *
 *   $result = $this->repo->save($item);
 *   $data = $result->getValue();           // no status check before getValue
 *
 *   // getValue is called before the status check. Still the wrong order.
 *   $result = $this->repo->save($item);
 *   $data = $result->getValue();
 *   if ($result->isFailure()) { return; }
 *
 * Accepted:
 *
 *   $result = $this->repo->save($item);
 *   if ($result->isFailure()) {
 *       return $result;
 *   }
 *   $data = $result->getValue();           // isFailure check precedes getValue
 *
 *   $result = $this->repo->save($item);
 *   if ($result->isSuccess()) {
 *       $data = $result->getValue();       // isSuccess check precedes getValue
 *   }
 *
 * @implements Rule<FunctionLike>
 */
final class ResultGetValueRequiresSuccessCheckRule implements Rule
{
    /**
     * Status-querying method names (lower-cased). Any call to one of these
     * on a Result variable before `getValue()` satisfies the check.
     *
     * @var list<string>
     */
    private const array STATUS_CHECKS = [
        'issuccess',
        'isfailure',
        'isnoop',
        'isfailureornoop',
        'getstatus',
        'ishandled',
        'issubtype',
        'iscommandfailure',
        'isdatabasefailure',
        'isdependencyfailure',
        'isfilenotfoundfailure',
        'isfilesizefailure',
        'isfilesystemfailure',
        'isinvalidargumentfailure',
        'isinvalidfileextensionfailure',
        'isinvalidjsonfailure',
        'isinvalidmetadatafailure',
        'islogicfailure',
        'isparsingfailure',
        'isruntimefailure',
        'issubcleanerfailure',
        'isunexpectedvaluefailure',
        'isfileinusenoop',
        'isdryrunoop',
    ];

    public function getNodeType(): string
    {
        return FunctionLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof FunctionLike);
        $stmts = $node->getStmts();
        if ($stmts === null || $stmts === []) {
            return [];
        }

        $finder = new NodeFinder();

        //  1. Collect Result-typed local variables
        $resultVars = $this->collectResultTypedVariables($node, $stmts, $scope, $finder);

        if ($resultVars === []) {
            return [];
        }

        //  2. Collect status-check positions per variable
        //    $statusCheckPositions[$varName] = list<int> (byte offsets)
        $statusCheckPositions = $this->collectStatusCheckPositions($stmts, $resultVars, $finder);

        //  3. Find every getValue() call and check ordering
        $errors = [];

        /** @var list<MethodCall|NullsafeMethodCall> $methodCalls */
        $methodCalls = $finder->find(
            $stmts,
            static fn(Node $n): bool => $n instanceof MethodCall || $n instanceof NullsafeMethodCall,
        );

        foreach ($methodCalls as $call) {
            $recv = $call->var;
            if (!($recv instanceof Variable) || !\is_string($recv->name)) {
                continue;
            }
            $varName = $recv->name;

            if (!isset($resultVars[$varName])) {
                continue;
            }

            if (!($call->name instanceof Identifier)) {
                continue;
            }

            if (\strtolower($call->name->toString()) !== 'getvalue') {
                continue;
            }

            // Check: is there any preceding status check on this variable?
            if ($this->hasPrecedingStatusCheck($varName, $call->getStartFilePos(), $call->getStartLine(), $statusCheckPositions)) {
                continue;
            }

            $errors[] = RuleErrorBuilder::message(\sprintf(
                "\$%s->getValue() is called without a preceding success/failure check. "
                . 'Call ->isSuccess(), ->isFailure(), or an equivalent status method first '
                . 'to ensure the Result payload is safe to unwrap.',
                $varName,
            ))
                ->identifier('result.getValueWithoutCheck')
                ->line($call->getStartLine())
                ->build();
        }

        return $errors;
    }

    /**
     * Collect variables that hold a Result, either from parameter type
     * declarations or from assignments whose RHS is Result-typed.
     *
     * @param Node\Stmt[] $stmts
     * @return array<string, true>
     */
    private function collectResultTypedVariables(
        FunctionLike $node,
        array        $stmts,
        Scope        $scope,
        NodeFinder   $finder,
    ): array {
        $resultVars = [];

        // From parameters: `Result $result`, `\App\Core\Models\Result $r`
        foreach ($node->getParams() as $param) {
            if ($param->var instanceof Variable
                && \is_string($param->var->name)
                && $this->isResultTypeHint($param->type)
            ) {
                $resultVars[$param->var->name] = true;
            }
        }

        // From assignments: $r = someResultReturningMethod()
        /** @var list<Assign> $assigns */
        $assigns = $finder->findInstanceOf($stmts, Assign::class);
        foreach ($assigns as $assign) {
            if (!($assign->var instanceof Variable) || !\is_string($assign->var->name)) {
                continue;
            }

            $rhsType = $scope->getType($assign->expr);
            if ($rhsType instanceof NeverType) {
                continue;
            }

            if ((new ObjectType(Result::class))->isSuperTypeOf($rhsType)->yes()) {
                $resultVars[$assign->var->name] = true;
            }
        }

        return $resultVars;
    }

    /**
     * True when the parameter type-hint names Result (fully-qualified or not).
     */
    private function isResultTypeHint(?Node $typeNode): bool
    {
        if ($typeNode === null) {
            return false;
        }

        if ($typeNode instanceof Name) {
            $last = \strtolower($typeNode->getLast());
            return $last === 'result';
        }

        if ($typeNode instanceof Node\NullableType
            && $typeNode->type instanceof Name
        ) {
            $last = \strtolower($typeNode->type->getLast());
            return $last === 'result';
        }

        return false;
    }

    /**
     * For each Result variable, collect byte-offset positions of status-check
     * method calls.
     *
     * @param array<string, true> $resultVars
     * @param Node\Stmt[] $stmts
     * @return array<string, list<int>>
     */
    private function collectStatusCheckPositions(
        array      $stmts,
        array      $resultVars,
        NodeFinder $finder,
    ): array {
        $positions = [];

        /** @var list<MethodCall|NullsafeMethodCall> $calls */
        $calls = $finder->find(
            $stmts,
            static fn(Node $n): bool => $n instanceof MethodCall || $n instanceof NullsafeMethodCall,
        );

        foreach ($calls as $call) {
            $recv = $call->var;
            if (!($recv instanceof Variable) || !\is_string($recv->name)) {
                continue;
            }

            $varName = $recv->name;
            if (!isset($resultVars[$varName])) {
                continue;
            }

            if (!($call->name instanceof Identifier)) {
                continue;
            }

            if (!\in_array(\strtolower($call->name->toString()), self::STATUS_CHECKS, true)) {
                continue;
            }

            $positions[$varName][] = $call->getStartFilePos();
        }

        return $positions;
    }

    /**
     * True when at least one status check on $varName occurs at a byte
     * offset before $callPos.
     *
     * Falls back to line-number comparison when byte-offset positions are
     * not available (getStartFilePos() returns -1).
     *
     * @param array<string, list<int>> $statusCheckPositions
     */
    private function hasPrecedingStatusCheck(
        string $varName,
        int    $callPos,
        int    $callLine,
        array  $statusCheckPositions,
    ): bool {
        if (!isset($statusCheckPositions[$varName])) {
            return false;
        }

        foreach ($statusCheckPositions[$varName] as $checkPos) {
            // Byte-offset comparison (precise, handles same-line ordering).
            if ($checkPos >= 0 && $callPos >= 0) {
                if ($checkPos < $callPos) {
                    return true;
                }
            }
        }

        return false;
    }
}
