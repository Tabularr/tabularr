<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Every hole in a SQL string is an identifier, an integer or a fragment, never a value.
 *
 * A value goes in through a placeholder and is bound, which is the contract
 * `MediaQueryMustBindValuesRule` states for the query builders and this rule states for
 * every statement the app runs. What is left over after the values are bound is a table
 * name, a column name, an alias, a placeholder run or a piece of SQL another routine
 * already built, and each of those is decided by this code rather than by a request.
 *
 * The rule reads the SQL argument of a statement-runner or `SqliteConnection` call and
 * collects its holes. A hole is any part PHPStan cannot fold to a constant string, so a
 * statement written out in full is never examined, and neither is one assembled from class
 * constants: both are the source itself, which no request can reach. It is the mirror of
 * {@see BulkReadMustBeBoundedRule}, which reads the constant SQL around the holes and asks
 * whether the read is bounded rather than whether a hole is safe.
 *
 * A hole is accepted when it is an integer or a float, a {@see \App\Core\Database\SqlIdentifier},
 * the `sql` of a {@see \App\Core\Database\SqlFragment}, a
 * {@see \App\Core\Database\BuiltQuery}, a {@see \App\Core\Database\SqlBoundList} or a
 * {@see \App\Core\Database\SqlBoundValues}, the `sqlLiteral()` of an enum or of a literal class,
 * or a placeholder run built by `implode` over `array_fill`. Anything else is reported at the call, because the rule
 * cannot see where the value came from.
 *
 * `SqlIdentifier` is a type rather than a call, so a name quoted once travels to wherever
 * the SQL is assembled: a local, a property or a parameter that holds one is accepted
 * wherever it lands.
 *
 * A site the rule cannot see through carries `/* sql-identifier: <where it was validated> *\/`
 * in the statement, which is a comment to SQLite as well as to a reader, so the allowlist
 * is at the site and travels in the diff rather than sitting in a file nobody opens. The
 * same idiom as `/* bulk-read-allow *\/` and {@see \App\Core\Database\QueryPlanAuditor}'s
 * marker.
 *
 * @implements Rule<MethodCall>
 */
final class SqlInterpolationMustBeIdentifierOrFragmentRule implements Rule
{
    /** Travels in the SQL, and is a SQL comment as well as a PHP one. */
    public const string ALLOW_MARKER = '/* sql-identifier:';

    /** @var array<string, list<string>> */
    private array $fileLines = [];

    /**
     * @param string[] $runnerClasses Classes whose methods run a statement.
     * @param string[] $methods The methods on those classes that take SQL as their first argument.
     * @param string[] $namespacePrefixes Namespaces the rule applies to.
     * @param string[] $excludedNamespacePrefixes Namespaces inside those that it does not.
     * @param string[] $fragmentClasses Value objects whose `sql` is a finished statement
     *                                  or a piece of one, with its bindings beside it.
     * @param string[] $literalClasses Value classes whose instances exist only for values a
     *                                 catalog validated, so their `sqlLiteral()` is as safe as
     *                                 an enum's.
     */
    public function __construct(
        private readonly array  $runnerClasses = [
            'App\\Core\\Database\\SqliteStatementRunner',
            'App\\Core\\Database\\SqliteConnection',
        ],
        private readonly array  $methods = [
            'fetchAll', 'fetchUntil', 'fetchOne', 'fetchScalarInt', 'fetchColumnList',
            'execute', 'exists', 'prepare', 'query', 'exec', 'querySingle',
        ],
        private readonly array  $namespacePrefixes = ['App\\'],
        private readonly array  $excludedNamespacePrefixes = [],
        private readonly string $identifierClass = 'App\\Core\\Database\\SqlIdentifier',
        private readonly array  $fragmentClasses = [
            'App\\Core\\Database\\SqlFragment',
            'App\\Core\\Database\\BuiltQuery',
            'App\\Core\\Database\\SqlBoundList',
            'App\\Core\\Database\\SqlBoundValues',
        ],
        private readonly array  $literalClasses = [
            'App\\MediaServer\\MediaServerService',
        ],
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

        $methodName = $node->name->toString();
        if (!\in_array($methodName, $this->methods, true)) {
            return [];
        }

        $classReflection = $scope->getClassReflection();
        if ($classReflection === null || !$this->inScope($classReflection->getName())) {
            return [];
        }

        if (!$this->isRunner($scope->getType($node->var))) {
            return [];
        }

        $sqlArg = $this->sqlArgument($node);
        if ($sqlArg === null) {
            return [];
        }

        if ($this->isMarked($sqlArg, $scope, $node)) {
            return [];
        }

        $errors = [];
        foreach ($this->holes($sqlArg, $scope) as $hole) {
            if ($this->isIdentifierOrFragment($hole, $scope)) {
                continue;
            }
            $errors[] = $this->error($methodName, $hole, $scope, $node->getStartLine());
        }

        return $errors;
    }

    private function inScope(string $className): bool
    {
        foreach ($this->excludedNamespacePrefixes as $prefix) {
            if (\str_starts_with($className, $prefix)) {
                return false;
            }
        }

        foreach ($this->namespacePrefixes as $prefix) {
            if (\str_starts_with($className, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private function isRunner(\PHPStan\Type\Type $callerType): bool
    {
        foreach ($this->runnerClasses as $class) {
            if ((new ObjectType($class))->isSuperTypeOf($callerType)->yes()) {
                return true;
            }
        }
        return false;
    }

    private function sqlArgument(MethodCall $node): ?Node\Expr
    {
        foreach ($node->getArgs() as $position => $arg) {
            if ($arg->name instanceof Identifier) {
                if ($arg->name->toString() === 'sql' || $arg->name->toString() === 'query') {
                    return $arg->value;
                }
                continue;
            }
            if ($position === 0) {
                return $arg->value;
            }
        }
        return null;
    }

    /**
     * The parts of the SQL expression PHPStan cannot fold to a constant string.
     *
     * A constant string is the source itself, whatever built it, so it is not a hole. A
     * concatenation and an interpolated string are walked, and anything else is the hole.
     *
     * @return list<Node\Expr>
     */
    private function holes(Node\Expr $expr, Scope $scope): array
    {
        if ($scope->getType($expr)->getConstantStrings() !== []) {
            return [];
        }

        if ($expr instanceof Node\Expr\BinaryOp\Concat) {
            return \array_merge(
                $this->holes($expr->left, $scope),
                $this->holes($expr->right, $scope),
            );
        }

        if ($expr instanceof Node\Scalar\InterpolatedString) {
            $holes = [];
            foreach ($expr->parts as $part) {
                if ($part instanceof Node\InterpolatedStringPart) {
                    continue;
                }
                $holes = \array_merge($holes, $this->holes($part, $scope));
            }
            return $holes;
        }

        return [$expr];
    }

    private function isIdentifierOrFragment(Node\Expr $hole, Scope $scope): bool
    {
        $type = $scope->getType($hole);
        if ($type->isInteger()->yes() || $type->isFloat()->yes()) {
            return true;
        }

        if ((new ObjectType($this->identifierClass))->isSuperTypeOf($type)->yes()) {
            return true;
        }

        if ($hole instanceof Node\Expr\PropertyFetch
            && $hole->name instanceof Identifier
            && $hole->name->toString() === 'sql'
            && $this->isFragment($scope->getType($hole->var))) {
            return true;
        }

        if ($hole instanceof MethodCall
            && $hole->name instanceof Identifier
            && $hole->name->toString() === 'sqlLiteral'
            && $this->isLiteralSource($scope->getType($hole->var))) {
            return true;
        }

        return $this->isPlaceholderRun($hole, $scope);
    }

    private function isFragment(\PHPStan\Type\Type $type): bool
    {
        foreach ($this->fragmentClasses as $class) {
            if ((new ObjectType($class))->isSuperTypeOf($type)->yes()) {
                return true;
            }
        }
        return false;
    }

    private function isLiteralSource(\PHPStan\Type\Type $type): bool
    {
        foreach ($type->getObjectClassReflections() as $reflection) {
            if ($reflection->isEnum() || \in_array($reflection->getName(), $this->literalClasses, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * `implode(', ', array_fill(0, count($ids), '?'))` and its named-placeholder siblings.
     *
     * The run is as long as the value list and holds nothing but placeholders, so it
     * carries no value into the SQL.
     */
    private function isPlaceholderRun(Node\Expr $hole, Scope $scope): bool
    {
        if (!$hole instanceof Node\Expr\FuncCall
            || !$hole->name instanceof Node\Name
            || \strtolower($hole->name->toString()) !== 'implode') {
            return false;
        }

        $args = $hole->getArgs();
        if (\count($args) !== 2) {
            return false;
        }

        if ($scope->getType($args[0]->value)->getConstantStrings() === []) {
            return false;
        }

        $list = $args[1]->value;

        return $list instanceof Node\Expr\FuncCall
            && $list->name instanceof Node\Name
            && \strtolower($list->name->toString()) === 'array_fill';
    }

    /**
     * Whether the statement carries the marker, either inside the SQL, where a constant
     * fragment of it is readable, or as a comment on the lines the call spans.
     *
     * The second spelling is what a statement assembled in a variable needs, because the
     * variable's type holds no constant fragment for the first one to find.
     */
    private function isMarked(Node\Expr $sqlArg, Scope $scope, MethodCall $node): bool
    {
        foreach ($this->constantFragments($sqlArg, $scope) as $fragment) {
            if (\str_contains($fragment, self::ALLOW_MARKER)) {
                return true;
            }
        }

        $lines = $this->lines($scope->getFile());
        $from = \max(1, $node->getStartLine() - 1);
        for ($number = $from; $number <= $node->getEndLine(); $number++) {
            if (\str_contains($lines[$number - 1] ?? '', self::ALLOW_MARKER)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The literal pieces of the SQL expression, in order, skipping the holes.
     *
     * @return list<string>
     */
    private function constantFragments(Node\Expr $expr, Scope $scope): array
    {
        if ($expr instanceof Node\Expr\BinaryOp\Concat) {
            return \array_merge(
                $this->constantFragments($expr->left, $scope),
                $this->constantFragments($expr->right, $scope),
            );
        }

        if ($expr instanceof Node\Scalar\InterpolatedString) {
            $fragments = [];
            foreach ($expr->parts as $part) {
                if ($part instanceof Node\InterpolatedStringPart) {
                    $fragments[] = $part->value;
                }
            }
            return $fragments;
        }

        $fragments = [];
        foreach ($scope->getType($expr)->getConstantStrings() as $constantString) {
            $fragments[] = $constantString->getValue();
        }

        return $fragments;
    }

    /** @return list<string> */
    private function lines(string $file): array
    {
        if (!isset($this->fileLines[$file])) {
            $contents = \is_readable($file) ? (string) \file_get_contents($file) : '';
            $this->fileLines[$file] = \explode("\n", $contents);
        }

        return $this->fileLines[$file];
    }

    private function error(string $methodName, Node\Expr $hole, Scope $scope, int $line): IdentifierRuleError
    {
        return RuleErrorBuilder::message(\sprintf(
            'The SQL passed to %s() carries a hole (%s, of type %s) that this rule cannot read as '
            . 'an identifier. A value belongs in a placeholder and is bound; what is interpolated '
            . 'is a table or column name, an integer, a SqlFragment->sql, an enum or MediaServerService sqlLiteral(), or '
            . 'a placeholder run built by implode over array_fill. Route the name through '
            . 'SqlIdentifier::quote(), or, if the value really is decided by this code and not by '
            . 'a request, say so at the site with %s <where it was validated> */.',
            $methodName,
            $this->describe($hole),
            $scope->getType($hole)->describe(\PHPStan\Type\VerbosityLevel::typeOnly()),
            self::ALLOW_MARKER,
        ))
            ->identifier('sql.interpolatedValue')
            ->line($line)
            ->build();
    }

    private function describe(Node\Expr $hole): string
    {
        if ($hole instanceof Node\Expr\Variable && \is_string($hole->name)) {
            return '$' . $hole->name;
        }
        if ($hole instanceof Node\Expr\PropertyFetch && $hole->name instanceof Identifier) {
            return '->' . $hole->name->toString();
        }
        if ($hole instanceof MethodCall && $hole->name instanceof Identifier) {
            return $hole->name->toString() . '()';
        }
        if ($hole instanceof Node\Expr\StaticCall && $hole->name instanceof Identifier) {
            return $hole->name->toString() . '()';
        }
        if ($hole instanceof Node\Expr\FuncCall && $hole->name instanceof Node\Name) {
            return $hole->name->toString() . '()';
        }

        $class = \get_class($hole);
        $separator = \strrpos($class, chr(92));

        return $separator === false ? $class : \substr($class, $separator + 1);
    }
}
