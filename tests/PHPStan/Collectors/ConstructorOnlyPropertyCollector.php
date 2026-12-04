<?php

declare(strict_types=1);

namespace Tests\PHPStan\Collectors;

use PhpParser\Node;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Identifier;
use PhpParser\Node\Param;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\ClassPropertiesNode;
use PHPStan\Node\Property\PropertyWrite;
use PHPStan\Type\ObjectType;
use PHPStan\Type\TypeUtils;
use Tests\PHPStan\Rules\SourceTree;

/**
 * Collects typed instance properties initialized only in the constructor.
 * @implements Collector<ClassPropertiesNode, list<array{class: string, name: string, label: string, line: int}>>
 */
final class ConstructorOnlyPropertyCollector implements Collector
{
    public function __construct(private readonly bool $sourceOnly = true) {}

    public function getNodeType(): string
    {
        return ClassPropertiesNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof ClassPropertiesNode);
        $class = $node->getClassReflection();
        if ($class->isReadOnly() || ($this->sourceOnly && SourceTree::relativePath($scope->getFile()) === null)) {
            return [];
        }

        $initialized = [];
        $mutable = [];
        $classType = new ObjectType($class->getName());
        foreach ($node->getPropertyUsages() as $usage) {
            if (!$usage instanceof PropertyWrite || $usage->isViaOffsetAccess()) {
                continue;
            }
            $fetch = $usage->getFetch();
            if (!$fetch instanceof PropertyFetch) {
                continue;
            }
            $writeScope = $usage->getScope();
            $receiver = $writeScope->getType($fetch->var);
            if ($classType->isSuperTypeOf($receiver)->no()) {
                continue;
            }
            $names = $fetch->name instanceof Identifier
                ? [$fetch->name->toString()]
                : array_map(static fn($name): string => $name->getValue(), $writeScope->getType($fetch->name)->getConstantStrings());
            if ($names === []) {
                foreach ($node->getProperties() as $property) {
                    $mutable[$property->getName()] = true;
                }
                continue;
            }

            $inConstructor = $usage->isPromotedPropertyWrite()
                || (strtolower($writeScope->getFunctionName() ?? '') === '__construct'
                    && !$writeScope->isInAnonymousFunction()
                    && TypeUtils::findThisType($receiver) !== null);
            foreach ($names as $name) {
                if ($inConstructor) {
                    $initialized[$name] = true;
                } else {
                    $mutable[$name] = true;
                }
            }
        }

        $errors = [];
        foreach ($node->getProperties() as $property) {
            $name = $property->getName();
            $declaration = $property->getOriginalNode();
            if ($declaration instanceof Param && $declaration->byRef) {
                continue;
            }
            if ($property->isStatic() || $property->isReadOnly() || $property->getNativeType() === null
                || !isset($initialized[$name]) || isset($mutable[$name])) {
                continue;
            }
            $errors[] = [
                'class' => $class->getName(),
                'name' => $name,
                'label' => $class->isAnonymous() ? 'anonymous class' : $class->getDisplayName(),
                'line' => $property->getStartLine(),
            ];
        }

        return $errors;
    }

}
