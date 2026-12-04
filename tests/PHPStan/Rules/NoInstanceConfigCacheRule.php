<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\PropertyProperty;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags {@code *Service} / {@code *Repository} classes that declare their own
 * nullable cache property. Pushing new caches through {@see VersionedCache}
 * instead of hand-rolled instance arrays.
 *
 * @implements Rule<Property>
 */
final class NoInstanceConfigCacheRule implements Rule
{
    /**
     * @param string[] $allowlistedClasses Classes allowed to hold cache
     *                                     properties (e.g. the cache core itself).
     */
    public function __construct(
        private readonly array $allowlistedClasses = [],
    ) {}

    public function getNodeType(): string
    {
        return Property::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof Property);

        $classReflection = $scope->getClassReflection();
        if ($classReflection === null) {
            return [];
        }

        $className = $classReflection->getName();

        // Allowlisted classes are exempt.
        if ($this->isAllowlisted($className)) {
            return [];
        }

        // Only flag *Service or *Repository classes.
        if (!$this->isServiceOrRepo($className)) {
            return [];
        }

        // Only flag nullable properties.
        $type = $node->type;
        if ($type === null) {
            return [];
        }

        // Check for nullable array/mixed type.
        if (!$this->isNullableCacheType($node)) {
            return [];
        }

        // Check property name matches cache-like patterns.
        foreach ($node->props as $prop) {
            \assert($prop instanceof PropertyProperty);
            $name = $prop->name->toString();
            if ($this->isCachePropertyName($name)) {
                return [
                    RuleErrorBuilder::message(\sprintf(
                        'Class %s declares a nullable cache property $%s. '
                        . 'Use VersionedCache::get() instead of hand-rolled instance caches to ensure cross-worker invalidation.',
                        $className,
                        $name,
                    ))
                        ->identifier('cache.noInstanceConfigCache')
                        ->line($node->getStartLine())
                        ->build(),
                ];
            }
        }

        return [];
    }

    private function isAllowlisted(string $className): bool
    {
        foreach ($this->allowlistedClasses as $allowed) {
            if (\str_starts_with($className, $allowed)) {
                return true;
            }
        }
        return false;
    }

    private function isServiceOrRepo(string $className): bool
    {
        $short = \substr($className, (int) \strrpos($className, '\\') + 1);
        return \str_ends_with($short, 'Service') || \str_ends_with($short, 'Repository');
    }

    private function isNullableCacheType(Property $node): bool
    {
        return $node->type instanceof \PhpParser\Node\NullableType;
    }

    private function isCachePropertyName(string $name): bool
    {
        // Matches: cachedRules, cachedOverrides, nameMapCache, $cache, etc.
        return \preg_match('/^(cached[A-Z]|[a-z].*Cache$)/', $name) === 1;
    }
}
