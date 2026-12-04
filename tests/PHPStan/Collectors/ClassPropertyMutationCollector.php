<?php

declare(strict_types=1);

namespace Tests\PHPStan\Collectors;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\ClassPropertiesNode;
use PHPStan\Node\Property\PropertyWrite;

/**
 * Collects analyzed property writes, including arguments passed by reference and clone updates.
 * @implements Collector<ClassPropertiesNode, list<array{class: string, name: string}>>
 */
final class ClassPropertyMutationCollector implements Collector
{
    public function __construct(private readonly PropertyMutationCollector $mutations) {}

    public function getNodeType(): string
    {
        return ClassPropertiesNode::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        \assert($node instanceof ClassPropertiesNode);
        $writes = [];
        foreach ($node->getPropertyUsages() as $usage) {
            if ($usage instanceof PropertyWrite && !$usage->isViaOffsetAccess()) {
                array_push($writes, ...$this->mutations->mutations([$usage->getFetch()], $usage->getScope(), true));
            }
        }
        return $writes === [] ? null : $writes;
    }
}
