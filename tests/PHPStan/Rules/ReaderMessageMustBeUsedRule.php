<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Flags `$result->getMessage()` in code that answers a reader, where
 * {@see \App\Core\Models\ReaderMessage::of()} belongs.
 *
 * A database failure's message is SQLite's own text. Two uses stay: an argument of a logger
 * call, and an argument of `Result::databaseFailure()`, whose message reaches no reader either.
 *
 * @implements Rule<MethodCall>
 */
final class ReaderMessageMustBeUsedRule implements Rule
{
    /** @param string[] $namespaces The namespace prefixes whose text a reader sees. */
    public function __construct(private readonly array $namespaces = []) {}

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->name instanceof Identifier || $node->name->toLowerString() !== 'getmessage') {
            return [];
        }
        if (!$this->answersReaders($scope)) {
            return [];
        }
        if (!(new ObjectType(Result::class))->isSuperTypeOf($scope->getType($node->var))->yes()) {
            return [];
        }
        foreach ($scope->getFunctionCallStack() as $call) {
            if ($call instanceof MethodReflection && $this->keepsTheReason($call)) {
                return [];
            }
        }

        return [
            RuleErrorBuilder::message(
                'A Result\'s message reaches a reader here. Use ReaderMessage::of($result), '
                . 'which keeps a raw database error in the log.',
            )->identifier('tabularr.readerMessage')->build(),
        ];
    }

    private function answersReaders(Scope $scope): bool
    {
        $namespace = $scope->getNamespace() ?? '';
        foreach ($this->namespaces as $prefix) {
            if ($namespace === $prefix || str_starts_with($namespace, $prefix . '\\')) {
                return true;
            }
        }

        return false;
    }

    private function keepsTheReason(MethodReflection $call): bool
    {
        $class = $call->getDeclaringClass();
        if ($class->getName() === Result::class) {
            return $call->getName() === 'databaseFailure';
        }

        return $class->getName() === LoggerInterface::class || $class->implementsInterface(LoggerInterface::class);
    }
}
