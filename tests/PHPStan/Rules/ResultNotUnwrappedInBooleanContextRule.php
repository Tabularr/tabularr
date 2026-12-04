<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Core\Models\Result;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\While_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Flags a {@see Result} object used directly in a boolean context without being
 * unwrapped first (e.g. via {@see Result::isFailure()}, {@see Result::getValue()},
 * {@see Result::isSuccess()}, etc.).
 *
 * Since PHP objects are always truthy, using a Result directly in an `if`,
 * `while`, ternary, `!`, `&&`, or `||` is nearly always a bug. The condition
 * will never be false, which means the failure path is silently skipped.
 *
 * Instead of matching every Result-typed expression and walking up to check its
 * parent (the `parent` AST attribute is not reliably set by PHPStan's parser),
 * this rule listens on the boolean-context *container* nodes and checks the
 * type of the condition/operand sub-expressions.
 *
 * Detected (flagged):
 *   if ($this->hasAudioVideo($item))           // Result returned, never false
 *   if ($result)                               // variable holding a Result
 *   !$result                                   // negation of Result. Always false
 *   $result && $other                          // Result as boolean operand
 *   $result ? $a : $b                          // Result as ternary condition
 *
 * Allowed (not flagged):
 *   if ($result->isFailure())                  // returns bool
 *   if ($result->getValue())                // returns bool
 *   if ($result === $otherResult)              // comparison returns bool
 *
 * @implements Rule<Node>
 */
final class ResultNotUnwrappedInBooleanContextRule implements Rule
{
    private const string ERROR_MESSAGE = 'Result object used directly in a boolean context — '
        . 'objects are always truthy. Unwrap first: use ->isFailure(), ->isSuccess(), '
        . '->isNoOp(), ->getValue(), or another dedicated boolean method on Result.';

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        // Control-flow statements: if / elseif / while / do
        if ($node instanceof If_ || $node instanceof ElseIf_
            || $node instanceof While_ || $node instanceof Do_
        ) {
            return $this->checkCondition($node->cond, $scope);
        }

        // For: $cond is an array of expressions (all evaluated as boolean)
        if ($node instanceof For_) {
            $errors = [];
            foreach ($node->cond as $condExpr) {
                $errors = array_merge($errors, $this->checkCondition($condExpr, $scope));
            }
            return $errors;
        }

        // Ternary: $cond ? $then : $else
        if ($node instanceof Ternary) {
            return $this->checkCondition($node->cond, $scope);
        }

        // Boolean operators: both operands are in boolean context
        if ($node instanceof BooleanAnd || $node instanceof BooleanOr) {
            return array_merge(
                $this->checkCondition($node->left, $scope),
                $this->checkCondition($node->right, $scope),
            );
        }

        // Negation: !$expr
        if ($node instanceof BooleanNot) {
            return $this->checkCondition($node->expr, $scope);
        }

        return [];
    }

    /**
     * Returns an error if the given expression is a {@see Result} object being
     * treated as a boolean, or an empty array otherwise.
     *
     * @return list<IdentifierRuleError>
     */
    private function checkCondition(Expr $expr, Scope $scope): array
    {
        $type = $scope->getType($expr);

        if (!(new ObjectType(Result::class))->isSuperTypeOf($type)->yes()) {
            return [];
        }

        return [
            RuleErrorBuilder::message(self::ERROR_MESSAGE)
                ->identifier('result.unwrappedBoolean')
                ->line($expr->getStartLine())
                ->build(),
        ];
    }
}
