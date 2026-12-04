<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\Equal;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\If_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags a SQLite/PDO `prepare()` failure that is detected but then silently
 * swallowed. I.e. the `=== false` / `!$stmt` guard branch performs no logging,
 * no `throw`, and does not return a `Result::*Failure()`.
 *
 * A failed `prepare()` almost always means the SQL statement itself is broken
 * (syntax error, unknown column/table). Returning `null`/`false`/`[]` from that
 * branch without surfacing the SQLite error message turns a real bug into a
 * silent "nothing happened", which is exactly what CODING_STANDARDS forbids.
 *
 * Detected (flagged):
 *   $stmt = $this->db->prepare($sql);
 *   if ($stmt === false) {
 *       return null;            // ← error message never logged
 *   }
 *
 * Accepted (not flagged). The failure branch does one of:
 *   - logs (`$this->logger->error(... lastErrorMsg())`, `->warning(...)`, etc.)
 *   - throws
 *   - returns a `Result::databaseFailure(...)` / any `Result::*Failure(...)`
 *
 * @implements Rule<FunctionLike>
 */
final class SqlitePrepareErrorMustBeLoggedRule implements Rule
{
    /** Method/function simple names that count as "the error was surfaced". */
    private const array LOG_CALL_NAMES = [
        'debug', 'verbose', 'info', 'notice', 'warning', 'warn', 'error',
        'critical', 'alert', 'emergency', 'log', 'exceptionhandler', 'logexception',
        'error_log', 'trigger_error', 'syslog',
    ];

    public function getNodeType(): string
    {
        return FunctionLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof FunctionLike);
        $stmts = $node->getStmts();
        if ($stmts === null) {
            return [];
        }

        $finder = new NodeFinder();

        // 1) Collect variables assigned directly from a ->prepare(...) call.
        $prepareVars = [];
        foreach ($finder->findInstanceOf($stmts, Assign::class) as $assign) {
            /** @var Assign $assign */
            if (
                $assign->var instanceof Variable
                && is_string($assign->var->name)
                && $assign->expr instanceof MethodCall
                && $assign->expr->name instanceof Identifier
                && strtolower($assign->expr->name->toString()) === 'prepare'
            ) {
                $prepareVars[$assign->var->name] = true;
            }
        }

        if ($prepareVars === []) {
            return [];
        }

        // 2) Find false-check guards on those variables whose branch swallows the error.
        $errors = [];
        foreach ($finder->findInstanceOf($stmts, If_::class) as $if) {
            /** @var If_ $if */
            $guardedVar = $this->matchedFalseCheckVariable($if->cond, $prepareVars);
            if ($guardedVar === null) {
                continue;
            }

            if ($this->branchSurfacesError($if->stmts, $finder)) {
                continue;
            }

            $errors[] = RuleErrorBuilder::message(sprintf(
                'prepare() failure for $%s is swallowed without logging. Log the SQLite error '
                . '(e.g. $this->logger->error(..., $this->db->lastErrorMsg())) or return a '
                . 'Result::databaseFailure() before bailing out.',
                $guardedVar,
            ))
                ->identifier('sql.prepareErrorSwallowed')
                ->line($if->getStartLine())
                ->build();
        }

        return $errors;
    }

    /**
     * Returns the guarded variable name when $cond is a false-check on a prepare
     * variable (`$stmt === false`, `false === $stmt`, `== false`, or `!$stmt`).
     *
     * @param array<string, true> $prepareVars
     */
    private function matchedFalseCheckVariable(Node $cond, array $prepareVars): ?string
    {
        if (
            $cond instanceof BooleanNot
            && $cond->expr instanceof Variable
            && is_string($cond->expr->name)
            && isset($prepareVars[$cond->expr->name])
        ) {
            return $cond->expr->name;
        }

        if ($cond instanceof Identical || $cond instanceof Equal) {
            $var = $this->falseComparisonVariable($cond->left, $cond->right);
            if ($var !== null && isset($prepareVars[$var])) {
                return $var;
            }
        }

        return null;
    }

    private function falseComparisonVariable(Node $left, Node $right): ?string
    {
        if ($this->isFalseConst($left) && $right instanceof Variable && is_string($right->name)) {
            return $right->name;
        }
        if ($this->isFalseConst($right) && $left instanceof Variable && is_string($left->name)) {
            return $left->name;
        }
        return null;
    }

    private function isFalseConst(Node $node): bool
    {
        return $node instanceof ConstFetch && strtolower($node->name->toString()) === 'false';
    }

    /**
     * True when the branch logs, throws, or returns a Result failure. I.e. the
     * prepare error is surfaced rather than swallowed.
     *
     * @param Node\Stmt[] $stmts
     */
    private function branchSurfacesError(array $stmts, NodeFinder $finder): bool
    {
        return $finder->findFirst($stmts, function (Node $n): bool {
            if ($n instanceof Throw_) {
                return true;
            }

            $name = $this->callSimpleName($n);
            if ($name !== null && (in_array($name, self::LOG_CALL_NAMES, true) || str_contains($name, 'log'))) {
                return true;
            }

            // Result::databaseFailure(...) / any Result::*Failure(...) call.
            return $n instanceof StaticCall
                && $n->class instanceof Name
                && strtolower($n->class->getLast()) === 'result'
                && $n->name instanceof Identifier
                && str_ends_with(strtolower($n->name->toString()), 'failure');
        }) !== null;
    }

    private function callSimpleName(Node $n): ?string
    {
        if (($n instanceof MethodCall || $n instanceof StaticCall) && $n->name instanceof Identifier) {
            return strtolower($n->name->toString());
        }
        if ($n instanceof FuncCall && $n->name instanceof Name) {
            return strtolower($n->name->getLast());
        }
        return null;
    }
}
