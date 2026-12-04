<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Core\Database\SqlLimitClause;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Flags SQL handed to {@see \App\Core\Database\SqliteStatementRunner::fetchOne()} (or a
 * helper that delegates to it) that already ends in a top-level `LIMIT` clause.
 *
 * `fetchOne()` appends its own ` LIMIT 1`, so a caller that supplies one produces
 * `... LIMIT 1 LIMIT 1`. SQL that fails to `prepare()` and turns the read into a
 * `Result::databaseFailure` for every input. That is not hypothetical: it shipped in
 * `TaskPresetRepository::deletePreset()` and made deleting a tracks preset fail 100% of
 * the time (fixed in a680475). It went unnoticed because the repository's tests stubbed
 * the statement runner, so no statement was ever really prepared. The class of bug a
 * unit test structurally cannot catch, which is exactly what a static rule is for.
 *
 * Why this cannot be a `/LIMIT/` match
 *
 * A `LIMIT` *inside a subquery* is legal, common, and load-bearing here. See
 * `App\Library\Libraries\LibraryPathAffinitySql::resolvedLibraryIdSubquery()` and the
 * correlated `(SELECT ... LIMIT 1) AS primary_media_entry_id` selects in
 * `App\Library\Files\MediaFileRepository`. `exists()` even wraps its caller's SQL
 * in a subquery on purpose. Only a top-level `LIMIT` is the defect, and
 * {@see \App\Core\Database\SqlLimitClause} is the one reading of that question. The same
 * class answers it at runtime inside `fetchOne()`, which refuses the SQL outright, so the
 * static report and the refusal cannot drift apart.
 *
 * Only SQL that PHPStan resolves to a constant string is examined; SQL assembled from
 * runtime values yields no constant string and is left alone rather than guessed at.
 * That also exempts `SqliteStatementRunner` itself, whose internal `fetchOne()` calls
 * pass variables.
 *
 * Direct `$db->prepare()` / `$db->query()` calls are untouched. Nothing appends a
 * `LIMIT` to those, so their own `LIMIT` is fine.
 *
 * Two consequences, two messages
 *
 * The helpers reach `fetchOne()` differently, and the rule does not pretend otherwise:
 *
 *  - Appending (`fetchOne()`, and `fetchScalarInt()` which passes its SQL straight
 *    through): the caller's SQL is concatenated with ` LIMIT 1`, producing the
 *    `LIMIT 1 LIMIT 1` syntax error. A hard, every-call bug.
 *  - Wrapping (`exists()`): the caller's SQL becomes `SELECT 1 FROM (<sql>)` before
 *    `fetchOne()` appends anything, so a trailing LIMIT lands inside a subquery and the
 *    statement still prepares and still answers correctly. It is redundant, not broken.
 *    `exists()` already stops at the first row. And it is only the wrapping that saves
 *    it. Worth removing, but the message must not claim a crash that will not happen.
 *
 * @implements Rule<MethodCall>
 */
final class FetchOneMustNotIncludeLimitRule implements Rule
{
    /**
     * @param string $runnerClass Fully-qualified name of the statement runner whose
     *                            single-row helpers append their own `LIMIT 1`.
     * @param string[] $appendingMethods Methods that hand the caller's SQL to `fetchOne()`
     *                                   unwrapped, so a top-level LIMIT fails to prepare.
     * @param string[] $wrappingMethods Methods that wrap the caller's SQL in a subquery
     *                                  first, so a top-level LIMIT is merely redundant.
     */
    public function __construct(
        private readonly string $runnerClass = 'App\\Core\\Database\\SqliteStatementRunner',
        private readonly array  $appendingMethods = ['fetchOne', 'fetchScalarInt'],
        private readonly array  $wrappingMethods = ['exists'],
    ) {}

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof MethodCall);

        if (!$node->name instanceof Identifier) {
            return [];
        }

        $calledName = $node->name->toString();
        $appending = $this->matchMethod($this->appendingMethods, $calledName);
        $wrapping = $this->matchMethod($this->wrappingMethods, $calledName);
        $methodName = $appending ?? $wrapping;
        if ($methodName === null) {
            return [];
        }

        if (!(new ObjectType($this->runnerClass))->isSuperTypeOf($scope->getType($node->var))->yes()) {
            return [];
        }

        $sqlArg = $this->findSqlArg($node);
        if ($sqlArg === null) {
            return [];
        }

        foreach ($scope->getType($sqlArg)->getConstantStrings() as $constantString) {
            if (!SqlLimitClause::hasTopLevel($constantString->getValue())) {
                continue;
            }

            return [$appending !== null
                ? $this->appendingError($methodName, $node->getStartLine())
                : $this->wrappingError($methodName, $node->getStartLine()),
            ];
        }

        return [];
    }

    private function appendingError(string $methodName, int $line): \PHPStan\Rules\IdentifierRuleError
    {
        return RuleErrorBuilder::message(\sprintf(
            '%s() is passed SQL with a top-level LIMIT clause. fetchOne() appends its own '
            . 'LIMIT 1, so this becomes "... LIMIT 1 LIMIT 1" — which fails to prepare, making '
            . 'every call return a database failure. Remove the caller\'s LIMIT; fetchOne() '
            . 'already returns at most one row. A LIMIT inside a subquery is fine — only a '
            . 'top-level one is the defect.',
            $methodName,
        ))
            ->identifier('sqlite.callerSuppliedLimit')
            ->line($line)
            ->build();
    }

    private function wrappingError(string $methodName, int $line): \PHPStan\Rules\IdentifierRuleError
    {
        return RuleErrorBuilder::message(\sprintf(
            '%s() is passed SQL with a top-level LIMIT clause. It has no effect — %s() already '
            . 'stops at the first matching row — and it only avoids fetchOne()\'s '
            . '"... LIMIT 1 LIMIT 1" prepare failure because %s() happens to wrap this SQL in a '
            . 'subquery first. Remove it.',
            $methodName,
            $methodName,
            $methodName,
        ))
            ->identifier('sqlite.redundantLimit')
            ->line($line)
            ->build();
    }

    /**
     * Resolve the called name against a configured list, returning the configured
     * spelling (so the message reads `fetchOne`, not whatever case was written).
     *
     * @param string[] $methods
     */
    private function matchMethod(array $methods, string $calledName): ?string
    {
        foreach ($methods as $method) {
            if (\strcasecmp($method, $calledName) === 0) {
                return $method;
            }
        }

        return null;
    }

    /**
     * The `$sql` parameter is first on every one of these helpers. PHP requires
     * positional arguments to precede named ones, so the first positional argument is
     * always argument 0; named arguments are matched on `sql` so they are not a blind
     * spot. Unpacked arguments (`...$args`) carry no per-argument expression to inspect.
     */
    private function findSqlArg(MethodCall $node): ?Node\Expr
    {
        foreach ($node->getArgs() as $arg) {
            if ($arg->unpack) {
                continue;
            }

            if (!$arg->name instanceof Identifier) {
                return $arg->value;
            }

            if ($arg->name->toString() === 'sql') {
                return $arg->value;
            }
        }

        return null;
    }
}
