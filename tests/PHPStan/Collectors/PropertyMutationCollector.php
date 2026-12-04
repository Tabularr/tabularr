<?php

declare(strict_types=1);

namespace Tests\PHPStan\Collectors;

use PhpParser\Node;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Unset_;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Type\TypeUtils;

/**
 * Collects property writes that require mutation after initialization.
 * Unsets and references also prevent a property from becoming readonly.
 * @implements Collector<Node, list<array{class: string, name: string}>>
 */
final class PropertyMutationCollector implements Collector
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if ($node instanceof MethodCall && $node->name instanceof Identifier && $node->name->toLowerString() === 'setvalue') {
            return $this->reflectionWrites($node, $scope);
        }
        // A reference to a readonly property is an error even in the constructor, so a
        // `foreach` by reference over one, or `&$this->x` in an array, is a mutation.
        $byReference = $node instanceof Unset_ || $node instanceof AssignRef
            || ($node instanceof Foreach_ && $node->byRef) || ($node instanceof ArrayItem && $node->byRef);
        $fetches = match (true) {
            $node instanceof Unset_ => $node->vars,
            $node instanceof AssignRef => [$node->expr, $node->var],
            $node instanceof Foreach_ && $node->byRef => [$node->expr],
            $node instanceof ArrayItem && $node->byRef => [$node->value],
            $node instanceof Assign, $node instanceof AssignOp,
            $node instanceof PreInc, $node instanceof PostInc,
            $node instanceof PreDec, $node instanceof PostDec => [$node->var],
            default => [],
        };
        $writes = $this->mutations($fetches, $scope, !$byReference);
        return $writes === [] ? null : $writes;
    }

    /**
     * Resolves a property explicitly replaced through ReflectionProperty::setValue().
     * @return list<array{class: string, name: string}>|null
     */
    private function reflectionWrites(MethodCall $node, Scope $scope): ?array
    {
        $reflection = $node->var;
        if (!$reflection instanceof New_ || !$reflection->class instanceof Name
            || $scope->resolveName($reflection->class) !== \ReflectionProperty::class) {
            return null;
        }
        $propertyArgument = $reflection->getArgs()[1] ?? null;
        $targetArgument = $node->getArgs()[0] ?? null;
        if ($propertyArgument === null || $targetArgument === null) {
            return null;
        }
        $names = $scope->getType($propertyArgument->value)->getConstantStrings();
        $fetches = [];
        foreach ($names as $name) {
            $fetches[] = new PropertyFetch($targetArgument->value, new Identifier($name->getValue()));
        }
        $writes = $this->mutations($fetches, $scope, false);
        return $writes === [] ? null : $writes;
    }

    /**
     * Resolves each written property to its declaring class.
     * @param array<Node> $fetches
     * @return list<array{class: string, name: string}>
     */
    public function mutations(array $fetches, Scope $scope, bool $allowInitialization): array
    {
        $writes = [];
        foreach ($fetches as $fetch) {
            $throughOffset = $fetch instanceof ArrayDimFetch;
            while ($fetch instanceof ArrayDimFetch) {
                $fetch = $fetch->var;
            }
            if (!$fetch instanceof PropertyFetch) {
                continue;
            }
            $receiver = $scope->getType($fetch->var);
            if ($throughOffset && $scope->getType($fetch)->isObject()->yes()) {
                continue;
            }
            $names = $fetch->name instanceof Identifier
                ? [$fetch->name->toString()]
                : array_map(static fn($name): string => $name->getValue(), $scope->getType($fetch->name)->getConstantStrings());
            if ($names === []) {
                foreach ($receiver->getObjectClassReflections() as $class) {
                    do {
                        $writes[] = ['class' => $class->getName(), 'name' => '*'];
                        $class = $class->getParentClass();
                    } while ($class !== null);
                }
                continue;
            }
            foreach ($names as $name) {
                $property = $scope->getInstancePropertyReflection($receiver, $name);
                if ($property === null) {
                    continue;
                }
                $class = $property->getDeclaringClass()->getName();
                if ($allowInitialization
                    && strtolower($scope->getFunctionName() ?? '') === '__construct'
                    && !$scope->isInAnonymousFunction()
                    && $scope->getClassReflection()?->getName() === $class
                    && TypeUtils::findThisType($receiver) !== null) {
                    continue;
                }
                $writes[] = ['class' => $class, 'name' => $name];
            }
        }
        return $writes;
    }
}
