<?php

declare(strict_types=1);

namespace Tests\PHPStan\NodeVisitors;

use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;

/**
 * Hands {@see \Tests\PHPStan\Rules\BulkReadMustBeBoundedRule} the SQL a variable holds when a
 * method call reads it, such as `$this->runner->fetchAll($sql, ...)` after `$sql = 'SELECT ...';`
 * and `$sql .= ' AND ...';`.
 *
 * PHPStan types such a variable as a plain string once a runtime value joins it, and a rule sees
 * only the call, so without this visitor the rule could not read SQL built in steps at all. The
 * visitor records, in source order, every `=` and `.=` of a variable in the function that holds
 * it, and stores on each method call whose first argument is that variable the expressions that
 * make up its value at that point, as {@see self::ATTRIBUTE}.
 *
 * Only what surely runs is kept. A `.=` inside a branch or a loop the call is not in may not run,
 * so it is left out, which means a `LIMIT` added on one branch does not count as a bound. An `=`
 * inside such a branch leaves the value unknown, so the call gets no attribute until a later `=`
 * the call surely sees.
 */
final class SqlVariableAssignmentsVisitor extends NodeVisitorAbstract
{
    /** The attribute that holds a call's list of value parts, `list<Node\Expr>`. */
    public const string ATTRIBUTE = 'bulkReadSqlParts';

    /**
     * The assignments of each variable of the function being read, in source order.
     *
     * @var array<string, list<array{expr: Node\Expr, append: bool, path: list<int>}>>
     */
    private array $assigns = [];

    /**
     * The branches open at the current node of that function, by object id.
     *
     * @var list<int>
     */
    private array $path = [];

    /**
     * The state of each function a closure or a nested function sits in, restored when it ends.
     *
     * @var list<array{assigns: array<string, list<array{expr: Node\Expr, append: bool, path: list<int>}>>, path: list<int>}>
     */
    private array $outer = [];

    public function beforeTraverse(array $nodes): ?array
    {
        $this->assigns = [];
        $this->path = [];
        $this->outer = [];

        return null;
    }

    public function enterNode(Node $node): null
    {
        if ($node instanceof Node\FunctionLike) {
            $this->outer[] = ['assigns' => $this->assigns, 'path' => $this->path];
            $this->assigns = [];
            $this->path = [];

            return null;
        }
        if (self::isBranch($node)) {
            $this->path[] = \spl_object_id($node);

            return null;
        }
        if (($node instanceof Node\Expr\Assign || $node instanceof Node\Expr\AssignOp\Concat)
            && $node->var instanceof Node\Expr\Variable
            && \is_string($node->var->name)) {
            $this->assigns[$node->var->name][] = [
                'expr' => $node->expr,
                'append' => $node instanceof Node\Expr\AssignOp\Concat,
                'path' => $this->path,
            ];

            return null;
        }
        if ($node instanceof Node\Expr\MethodCall && !$node->isFirstClassCallable()) {
            $first = $node->getArgs()[0]->value ?? null;
            if ($first instanceof Node\Expr\Variable && \is_string($first->name)) {
                $parts = self::valueParts($this->assigns[$first->name] ?? [], $this->path);
                if ($parts !== null) {
                    $node->setAttribute(self::ATTRIBUTE, $parts);
                }
            }
        }

        return null;
    }

    public function leaveNode(Node $node): null
    {
        if ($node instanceof Node\FunctionLike) {
            $restored = \array_pop($this->outer);
            $this->assigns = $restored['assigns'] ?? [];
            $this->path = $restored['path'] ?? [];

            return null;
        }
        if (self::isBranch($node)) {
            \array_pop($this->path);
        }

        return null;
    }

    /**
     * The parts of the value a variable surely holds at a call whose open branches are
     * `$callPath`, or null when no `=` the call surely sees gave it a value.
     *
     * @param list<array{expr: Node\Expr, append: bool, path: list<int>}> $assigns
     * @param list<int> $callPath
     * @return list<Node\Expr>|null
     */
    private static function valueParts(array $assigns, array $callPath): ?array
    {
        $parts = null;
        foreach ($assigns as $assign) {
            $sure = \array_slice($callPath, 0, \count($assign['path'])) === $assign['path'];
            if (!$assign['append']) {
                $parts = $sure ? [$assign['expr']] : null;
                continue;
            }
            if ($parts !== null && $sure) {
                $parts[] = $assign['expr'];
            }
        }

        return $parts;
    }

    /** Whether code inside `$node` may run fewer times than the code around it, or not at all. */
    private static function isBranch(Node $node): bool
    {
        return $node instanceof Node\Stmt\If_
            || $node instanceof Node\Stmt\ElseIf_
            || $node instanceof Node\Stmt\Else_
            || $node instanceof Node\Stmt\For_
            || $node instanceof Node\Stmt\Foreach_
            || $node instanceof Node\Stmt\While_
            || $node instanceof Node\Stmt\Do_
            || $node instanceof Node\Stmt\Switch_
            || $node instanceof Node\Stmt\Case_
            || $node instanceof Node\Stmt\TryCatch
            || $node instanceof Node\Stmt\Catch_
            || $node instanceof Node\Expr\Ternary
            || $node instanceof Node\Expr\Match_
            || $node instanceof Node\Expr\BinaryOp\BooleanAnd
            || $node instanceof Node\Expr\BinaryOp\BooleanOr
            || $node instanceof Node\Expr\BinaryOp\Coalesce;
    }
}
