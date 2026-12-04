<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Keeps the media-table query builder parameterized. Within the configured namespace(s)
 *. `App\Web\Query\`. It flags the two realistic ways the "bind, never quote"
 * contract regresses:
 *
 *  1. Quote-doubling escapes. Any `str_replace(...)` whose arguments contain the
 *     literal `"''"`. The fingerprint of hand-escaping a value into a SQL string
 *     literal (`str_replace("'", "''", $v)`). Filter values must be bound through
 *     {@see \App\Core\Database\SqlFragment}, not doubled and interpolated.
 *  2. String-returning condition builders. Any method named `build*Condition`
 *     declared to return `string`/`?string`. Conditions must return `SqlFragment`
 *     (or `?SqlFragment`) so their bound values travel with the SQL.
 *
 * Keyed on `ClassMethod` so it fires once per method (not once per node): the return
 * type is checked directly, and the method body is scanned for the `str_replace`
 * fingerprint, which covers helpers like `escapeLike()` too, not just condition
 * builders.
 *
 * @implements Rule<ClassMethod>
 */
final class MediaQueryMustBindValuesRule implements Rule
{
    /**
     * @param string[] $namespacePrefixes Fully-qualified namespace prefixes whose
     *                                     classes are subject to the rule.
     * @param string[] $allowlistedClasses Classes whose quote-doubling escapes a shell
     *                                     literal rather than a SQL one.
     */
    public function __construct(
        private readonly array $namespacePrefixes = [],
        private readonly array $allowlistedClasses = [],
    ) {}

    public function getNodeType(): string
    {
        return ClassMethod::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof ClassMethod);

        $classReflection = $scope->getClassReflection();
        if ($classReflection === null || !$this->inScope($classReflection->getName())) {
            return [];
        }

        $errors = [];

        // (1) build*Condition methods must not return string / ?string.
        $methodName = $node->name->toString();
        if ($this->isConditionBuilderName($methodName) && $this->returnsString($node->returnType)) {
            $errors[] = RuleErrorBuilder::message(\sprintf(
                'Condition builder %s() must return SqlFragment (or ?SqlFragment), not string — '
                . 'filter values must be bound, not quoted into SQL.',
                $methodName,
            ))
                ->identifier('mediaQuery.conditionReturnsString')
                ->line($node->getStartLine())
                ->build();
        }

        // (2) No quote-doubling str_replace anywhere in the method body.
        foreach ($this->findStrReplaceCalls($node) as $call) {
            if ($this->isQuoteDoublingStrReplace($call)) {
                $errors[] = RuleErrorBuilder::message(
                    'Quote-doubling escape (str_replace with a "\'\'" replacement). A value belongs in '
                    . 'a placeholder and is bound through SqlFragment, and an identifier goes through '
                    . 'SqlIdentifier::quote(). Hand-escaping a value into a SQL string literal is the '
                    . 'one thing neither of those leaves room for.',
                )
                    ->identifier('mediaQuery.quoteDoubling')
                    ->line($call->getStartLine())
                    ->build();
            }
        }

        return $errors;
    }

    private function inScope(string $className): bool
    {
        if (\in_array($className, $this->allowlistedClasses, true)) {
            return false;
        }

        foreach ($this->namespacePrefixes as $prefix) {
            if (\str_starts_with($className, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private function isConditionBuilderName(string $methodName): bool
    {
        return \preg_match('/^build.*Condition$/', $methodName) === 1;
    }

    private function returnsString(?Node $returnType): bool
    {
        if ($returnType instanceof NullableType) {
            $returnType = $returnType->type;
        }
        return $returnType instanceof Identifier && \strtolower($returnType->toString()) === 'string';
    }

    /**
     * @return list<FuncCall>
     */
    private function findStrReplaceCalls(ClassMethod $method): array
    {
        /** @var list<FuncCall> $calls */
        $calls = (new NodeFinder())->findInstanceOf($method->stmts ?? [], FuncCall::class);
        return $calls;
    }

    private function isQuoteDoublingStrReplace(FuncCall $call): bool
    {
        if (!$call->name instanceof Name || \strtolower($call->name->toString()) !== 'str_replace') {
            return false;
        }

        // The replacement argument, not any argument. `str_replace("''", "'", $text)`
        // un-doubles an apostrophe in subtitle text, which is the same two characters
        // read the other way round and has nothing to do with SQL.
        $replacement = $call->getArgs()[1] ?? null;
        if ($replacement === null) {
            return false;
        }

        /** @var list<String_> $strings */
        $strings = (new NodeFinder())->findInstanceOf([$replacement->value], String_::class);
        foreach ($strings as $string) {
            if ($string->value === "''") {
                return true;
            }
        }

        return false;
    }
}
