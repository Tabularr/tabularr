<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags canonical filesystem-path normalization declared or reimplemented outside
 * {@see \App\Core\Utils\PathNormalizer}.
 *
 * PathNormalizer is the single canonical filesystem-path normalizer (see
 * CODING_STANDARDS.md "Paths"). The app previously had competing implementations
 * that disagreed on trimming and case-folding, so a path's identity depended on
 * which helper the caller chose. This rule keeps the "one home" invariant checked
 * in two ways:
 *   - the signature `normalize(string $path)` is reserved for PathNormalizer;
 *   - its trim/slash expression is rejected wherever it appears. Aliased helpers,
 *     closures, view partials, and top-level code alike.
 *
 * Deliberately matching the exact expression avoids conflating filesystem identity
 * with HTTP-route normalization or provider-specific case-folding, which have
 * different semantics despite similarly named helpers.
 *
 * @implements Rule<Node>
 */
final class SinglePathNormalizerRule implements Rule
{
    /**
     * @param string[] $allowlistedClasses FQCNs allowed to own canonical path normalization.
     */
    public function __construct(
        private readonly array $allowlistedClasses = [],
    ) {}

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ($this->isAllowlisted($scope)) {
            return [];
        }

        if ($node instanceof ClassMethod && $this->declaresReservedSignature($node)) {
            return [
                RuleErrorBuilder::message(
                    'normalize(string $path) declared outside PathNormalizer. PathNormalizer is the '
                    . 'single canonical path normalizer — reuse it (or add an intent method there, e.g. '
                    . 'equalsOnDisk()), never re-implement path normalization. '
                    . 'See CODING_STANDARDS.md "Paths".',
                )
                    ->identifier('paths.duplicateNormalizer')
                    ->line($node->getStartLine())
                    ->build(),
            ];
        }

        if ($node instanceof FuncCall && $this->isCanonicalNormalizationExpression($node)) {
            return [
                RuleErrorBuilder::message(
                    'Canonical path normalization is reimplemented outside PathNormalizer. '
                    . 'Call PathNormalizer::normalize() instead of duplicating its trim/slash logic. '
                    . 'See CODING_STANDARDS.md "Paths".',
                )
                    ->identifier('paths.inlineNormalizer')
                    ->line($node->getStartLine())
                    ->build(),
            ];
        }

        return [];
    }

    /** Whether a method claims PathNormalizer's reserved canonical signature. */
    private function declaresReservedSignature(ClassMethod $method): bool
    {
        if (\strtolower($method->name->toString()) !== 'normalize' || \count($method->params) !== 1) {
            return false;
        }

        $param = $method->params[0];

        return $param->var instanceof Variable
            && $param->var->name === 'path'
            && $this->isStringType($param->type);
    }

    /**
     * Whether a call is the expression implemented by PathNormalizer::normalize().
     * `rtrim(str_replace('\', '/', …), '/')`, with or without the whitespace `trim()`
     * inside (a copy that merely drops the trim is still a fork of the canonical
     * normalizer). A `trim($path, '/…')` with a character list is NOT matched: stripping
     * leading separators changes the path's identity, so that is a different operation.
     */
    private function isCanonicalNormalizationExpression(FuncCall $call): bool
    {
        if ($this->functionName($call) !== 'rtrim' || \count($call->args) !== 2) {
            return false;
        }
        if (!$this->isString($this->argumentValue($call, 1), '/')) {
            return false;
        }

        $replace = $this->argumentValue($call, 0);
        if (!$replace instanceof FuncCall || $this->functionName($replace) !== 'str_replace') {
            return false;
        }
        if (\count($replace->args) !== 3
            || !$this->isBackslashesOnly($this->argumentValue($replace, 0))
            || !$this->isString($this->argumentValue($replace, 1), '/')) {
            return false;
        }

        $inner = $this->argumentValue($replace, 2);
        if ($inner instanceof FuncCall && $this->functionName($inner) === 'trim') {
            return \count($inner->args) === 1;
        }

        return true;
    }

    /** A backslash search literal (`'\'`, or the doubly-escaped `'\\'` copies grow). */
    private function isBackslashesOnly(?Node $node): bool
    {
        return $node instanceof String_
            && $node->value !== ''
            && \trim($node->value, '\\') === '';
    }

    private function argumentValue(FuncCall $call, int $index): ?Node
    {
        $argument = $call->args[$index] ?? null;

        return $argument instanceof Arg ? $argument->value : null;
    }

    private function functionName(FuncCall $call): ?string
    {
        if (!$call->name instanceof Name) {
            return null;
        }

        return \strtolower($call->name->toString());
    }

    private function isString(?Node $node, string $expected): bool
    {
        return $node instanceof String_ && $node->value === $expected;
    }

    private function isStringType(?Node $type): bool
    {
        if ($type instanceof Identifier) {
            return \strtolower($type->toString()) === 'string';
        }
        if ($type instanceof NullableType) {
            return $type->type instanceof Identifier && \strtolower($type->type->toString()) === 'string';
        }

        return false;
    }

    private function isAllowlisted(Scope $scope): bool
    {
        $classReflection = $scope->getClassReflection();
        if ($classReflection === null) {
            return false;
        }

        return \in_array($classReflection->getName(), $this->allowlistedClasses, true);
    }
}
