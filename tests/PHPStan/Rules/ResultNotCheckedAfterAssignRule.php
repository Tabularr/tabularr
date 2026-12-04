<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Core\Models\Result;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;

/**
 * Flags a {@see Result} that is assigned to a local variable but whose status is never
 * inspected within the same function or method body.
 *
 * An assigned Result has to be unwrapped, by checking its status, returning it up the call
 * chain, passing it to another handler, or logging it at the boundary. Ignoring the status means
 * failures go undetected.
 *
 * Allowed:
 *   $result = $repo->save($item);
 *   if ($result->isFailure()) { ... }          // status checked
 *
 *   $result = $repo->save($item);
 *   return $result;                            // returned up the chain
 *
 *   $result = $repo->save($item);
 *   $result->log($handler, __METHOD__);        // terminal consumption
 *
 *   $result = $repo->save($item);
 *   $this->process($result);                   // passed to callee
 *
 *   $result = $repo->save($item);
 *   $this->lastResult = $result;               // stored for later inspection
 *
 * Flagged:
 *   $result = $repo->save($item);
 *   $data = $result->getValue();               // no status check before getValue
 *
 *   $result = $repo->save($item);
 *   $msg  = $result->getMessage();             // message read, status ignored
 *
 *   $result = $repo->save($item);
 *   // $result is never used again             // discarded after assignment
 *
 * PHPStan 2.x removed the `parent` node attribute, so this rule listens on {@see ClassMethod}
 * and {@see Function_} nodes and scans the entire body in one pass using a {@see NodeFinder},
 * resolving RHS types against the method-entry scope PHPStan supplies.
 *
 * Known limitations:
 *   - Only direct method and property calls whose return type is statically known from the
 *     method-entry scope are detected, which covers almost all real usage, because
 *     Result-producing calls are almost always typed.
 *   - If the same variable name is reassigned later and only the second value is checked, the
 *     first assignment is a false negative.
 *   - The rule scans the whole function body, so a status check in an unrelated branch also
 *     suppresses the error.
 *
 * @implements Rule<Node>
 */
final class ResultNotCheckedAfterAssignRule implements Rule
{
    /**
     * Lower-cased method names on a Result that constitute a proper status inspection. Calling
     * any of these as the receiver counts as the result having been checked.
     *
     * @var list<string>
     */
    private const array STATUS_METHODS = [
        // Primary status checks
        'issuccess',
        'isfailure',
        'isnoop',
        'isfailureornoop',
        'getstatus',
        'ishandled',
        'markhandled',
        'issubtype',
        // Subtype checks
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
        // Terminal boundary consumption (logs success/failure/noop via ResultHandler)
        'log',
    ];

    private readonly NodeFinder $nodeFinder;

    public function __construct()
    {
        $this->nodeFinder = new NodeFinder();
    }

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        // Only process function/method bodies.
        if (!$node instanceof ClassMethod && !$node instanceof Function_) {
            return [];
        }

        $stmts = $node->stmts ?? [];
        if ($stmts === []) {
            return [];
        }

        $errors = [];

        /** @var list<Assign> $assigns */
        $assigns = $this->nodeFinder->findInstanceOf($stmts, Assign::class);

        foreach ($assigns as $assign) {
            // Only track simple local-variable targets: $result = ...
            // Skip property/array targets such as $this->prop = ... or $arr[] = ...
            if (!($assign->var instanceof Variable) || !\is_string($assign->var->name)) {
                continue;
            }

            $varName = $assign->var->name;

            // Guard against `never`-typed RHS (throw-expressions, functions that
            // never return). `never` is a subtype of every type including Result,
            // so isSuperTypeOf() would produce a false positive without this check.
            $rhsType = $scope->getType($assign->expr);
            if ($rhsType instanceof NeverType) {
                continue;
            }

            // Only care when the RHS resolves to a Result (or a subtype of Result).
            // PHPStan resolves method-call return types from their annotations even
            // when the scope is at the function entry, which covers the common case
            // of $result = $this->someService->doSomething(...).
            if (!(new ObjectType(Result::class))->isSuperTypeOf($rhsType)->yes()) {
                continue;
            }

            if ($this->isStatusChecked($varName, $stmts)) {
                continue;
            }

            $errors[] = RuleErrorBuilder::message(
                "Result assigned to \$$varName is never status-checked. "
                . "Its success or failure is silently ignored. "
                . "Call ->isSuccess(), ->isFailure(), ->isNoOp(), ->isFailureOrNoOp(), etc., "
                . "return it up the call chain, or consume it via ->log(\$resultHandler, __METHOD__).",
            )
                ->identifier('result.notChecked')
                ->line($assign->getStartLine())
                ->build();
        }

        return $errors;
    }

    /**
     * Returns true if $varName is "handled" anywhere within $stmts:
     *
     *  1. A status-checking method is called on the variable.
     *  2. The variable is returned up the call chain.
     *  3. The variable is passed as an argument to any callable (callee is
     *     then responsible for inspecting the Result).
     *  4. The variable is stored in a property or array element (will be
     *     inspected later at a different call site).
     *
     * @param array<Node\Stmt> $stmts
     */
    private function isStatusChecked(string $varName, array $stmts): bool
    {
        //  1. Status-checking method call on the variable
        /** @var list<MethodCall|NullsafeMethodCall> $methodCalls */
        $methodCalls = $this->nodeFinder->find(
            $stmts,
            static fn(Node $n): bool => $n instanceof MethodCall || $n instanceof NullsafeMethodCall,
        );

        foreach ($methodCalls as $call) {
            $recv = $call->var;
            if (!($recv instanceof Variable) || $recv->name !== $varName) {
                continue;
            }

            if (!($call->name instanceof Identifier)) {
                continue; // dynamic method name. Skip
            }

            if (\in_array(\strtolower($call->name->toString()), self::STATUS_METHODS, true)) {
                return true;
            }
        }

        //  2. Variable returned up the chain
        /** @var list<Return_> $returns */
        $returns = $this->nodeFinder->findInstanceOf($stmts, Return_::class);
        foreach ($returns as $ret) {
            if ($ret->expr instanceof Variable && $ret->expr->name === $varName) {
                return true;
            }
        }

        //  3. Variable passed as an argument to any callable
        //    This covers: $this->handle($result), someFunction($result),
        //    SomeClass::process($result), new Foo($result), etc.
        /** @var list<CallLike> $calls */
        $calls = $this->nodeFinder->find(
            $stmts,
            static fn(Node $n): bool => $n instanceof CallLike,
        );

        foreach ($calls as $call) {
            // A first-class callable such as `$this->keeps(...)` passes nothing. Its
            // getArgs() holds a VariadicPlaceholder, which has no `value`.
            if ($call->isFirstClassCallable()) {
                continue;
            }
            foreach ($call->getArgs() as $arg) {
                \assert($arg instanceof Arg);
                if ($arg->value instanceof Variable && $arg->value->name === $varName) {
                    return true;
                }
            }
        }

        //  4. Variable stored into a property or array element
        //    $this->lastResult = $result  /  $bag[$key] = $result
        /** @var list<Assign> $assigns */
        $assigns = $this->nodeFinder->findInstanceOf($stmts, Assign::class);
        foreach ($assigns as $assign) {
            if (!($assign->expr instanceof Variable) || $assign->expr->name !== $varName) {
                continue;
            }

            if ($assign->var instanceof PropertyFetch
                || $assign->var instanceof ArrayDimFetch
            ) {
                return true;
            }
        }

        return false;
    }
}
