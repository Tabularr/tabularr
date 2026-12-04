<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Core\Models\Result;
use PhpParser\Node;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Stmt\Expression;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;

/**
 * Flags a {@see Result} that is created or returned by a call but then silently
 * discarded as a bare expression-statement.
 *
 * A Result carries a message that is lost unless it is either returned up the
 * call chain or logged at a boundary via ResultHandler (`->log(...)`). A bare
 * statement whose value is a Result. E.g. `$repo->save($item);`. Throws that
 * message away. This rule turns "someone forgot to log" into a CI failure
 * instead of a lost diagnostic.
 *
 * Allowed (not flagged):
 *   - `return $repo->save($item);`            (returned. Caller owns it; a Return_ node)
 *   - `$result = $repo->save($item);`         (assigned. Bound for later handling)
 *   - `$repo->save($item)->log($handler);`    (logged. Terminal consumption)
 *
 * Flagged:
 *   - `$repo->save($item);`                   (Result dropped on the floor)
 *   - `Result::failure('boom');`              (created then discarded)
 *
 * @implements Rule<Expression>
 */
final class ResultMustBeHandledRule implements Rule
{
    public function getNodeType(): string
    {
        return Expression::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof Expression);
        $expr = $node->expr;

        // Only enforce inside classes. Top-level scripts (bin/*.php, web/index.php,
        // integration tests) are allowed to handle Results however they want.
        if ($scope->getClassReflection() === null) {
            return [];
        }

        // Assignments bind the Result to a variable/property. It is not discarded
        // here; whoever consumes the variable is responsible for handling it.
        if ($expr instanceof Assign || $expr instanceof AssignRef || $expr instanceof AssignOp) {
            return [];
        }

        // `throw` is an expression in PHP 8+; its type is `never`. Since `never` is
        // the bottom type (a subtype of every type, including Result), it would
        // otherwise be a false positive. Skip it outright.
        if ($expr instanceof Throw_) {
            return [];
        }

        // `$result->log(...)` (optionally chained onto a creating call) is the
        // legitimate terminal consumption. Never flag it.
        if (
            $expr instanceof MethodCall
            && $expr->name instanceof Node\Identifier
            && strtolower($expr->name->toString()) === 'log'
        ) {
            return [];
        }

        $type = $scope->getType($expr);

        // Guard against `never`-typed expressions (throw, or calls to never-returning
        // functions). `never` is a subtype of Result, so isSuperTypeOf() would wrongly
        // report a match.
        if ($type instanceof NeverType) {
            return [];
        }

        if (!(new ObjectType(Result::class))->isSuperTypeOf($type)->yes()) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                'Result is discarded - its message will be lost. Return it up the chain, '
                . 'assign it for handling, or call ->log($resultHandler, __METHOD__) at the boundary.',
            )
                ->identifier('result.unhandled')
                ->build(),
        ];
    }
}
