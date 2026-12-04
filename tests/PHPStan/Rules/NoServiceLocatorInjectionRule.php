<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags constructors that type-hint the DI container as a parameter.
 * the service-locator anti-pattern.
 *
 * Injecting the container directly lets any method pull arbitrary
 * dependencies at runtime, hiding the real dependency graph and making
 * tests harder. Every dependency should be explicit in the constructor
 * signature instead.
 *
 * @implements Rule<ClassMethod>
 */
final class NoServiceLocatorInjectionRule implements Rule
{
    /**
     * @param string[] $containerTypes Fully-qualified class/interface names
     *                                    that are considered a DI container.
     * @param string[] $allowlistedClasses Fully-qualified class names where
     *                                    injecting the container is permitted
     *                                    (e.g. bootstrap, kernel).
     */
    public function __construct(
        private readonly array $containerTypes = [],
        private readonly array $allowlistedClasses = [],
    ) {}

    public function getNodeType(): string
    {
        return ClassMethod::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof ClassMethod);

        // Only inspect constructors.
        if ($node->name->toString() !== '__construct') {
            return [];
        }

        $classReflection = $scope->getClassReflection();
        if ($classReflection !== null && $this->isAllowlisted($classReflection->getName())) {
            return [];
        }

        $errors = [];

        foreach ($node->getParams() as $param) {
            $paramType = $param->type;

            if (!$paramType instanceof Name) {
                continue;
            }

            $resolvedName = $scope->resolveName($paramType);
            $resolvedString = $resolvedName;

            if ($this->matchesContainerType($resolvedString)) {
                $errors[] = RuleErrorBuilder::message(sprintf(
                    'Constructor injects the DI container ($%s: %s) — a service-locator anti-pattern. '
                    . 'Inject each dependency explicitly instead.',
                    // @phpstan-ignore property.notFound, argument.type
                    $param->var->name,
                    $resolvedString,
                ))
                    ->identifier('di.containerInjection')
                    ->line($node->getStartLine())
                    ->build();
            }
        }

        return $errors;
    }

    private function matchesContainerType(string $resolvedTypeName): bool
    {
        foreach ($this->containerTypes as $containerType) {
            if ($resolvedTypeName === $containerType) {
                return true;
            }
        }
        return false;
    }

    private function isAllowlisted(string $className): bool
    {
        foreach ($this->allowlistedClasses as $allowed) {
            if ($className === $allowed) {
                return true;
            }
        }
        return false;
    }
}
