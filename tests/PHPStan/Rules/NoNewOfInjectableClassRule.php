<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags `new ClassName(...)` when the class's constructor requires a service.
 *
 * A required parameter is a service when its type is an interface, or a class that is not
 * a value. A value is an enum, `Closure`, a class built into PHP such as `SQLite3`, or a
 * class whose instance properties are all readonly and whose own required class-typed
 * parameters are all values. A class holding mutable state is a service, so `new` on
 * anything that takes one belongs in the container or a factory.
 *
 * The caller allowlist names composition code, where `new` is the job.
 *
 * @implements Rule<New_>
 */
final class NoNewOfInjectableClassRule implements Rule
{
    /**
     * @param string $namespacePrefix Only classes whose FQCN starts with
     *                                     this prefix are checked. Built-in
     *                                     PHP classes, vendor libs, and test
     *                                     fixtures are exempt.
     * @param string[] $allowlistedCallers Fully-qualified class names of
     *                                     callers where `new` is always
     *                                     permitted (container build, factories).
     */
    public function __construct(
        private readonly string $namespacePrefix = 'App\\',
        private readonly array  $allowlistedCallers = [],
    ) {}

    public function getNodeType(): string
    {
        return New_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof New_);

        // Anonymous classes (new class { ... }). Skip, can't meaningfully
        // check their constructor ahead of time.
        /** @phpstan-ignore-next-line */
        if ($node->class === null) {
            return [];
        }

        // Resolve the fully-qualified class name being instantiated.
        $className = $this->resolveClassName($node, $scope);
        if ($className === null) {
            return [];
        }

        // Only enforce on classes within the configured namespace prefix.
        // Built-in PHP classes, vendor libraries, and irrelevant code are exempt.
        if (!str_starts_with($className, $this->namespacePrefix)) {
            return [];
        }

        // If the calling class is allowlisted (container build, kernel boot,
        // factories), any `new` inside it is permitted.
        $callerReflection = $scope->getClassReflection();
        if ($callerReflection !== null && $this->isCallerAllowlisted($callerReflection->getName())) {
            return [];
        }

        // Inspect the target class's constructor.
        if (!$this->constructorHasClassDependency($className)) {
            return [];
        }

        /** @phpstan-ignore-next-line */
        $shortName = (new \ReflectionClass($className))->getShortName();

        return [
            RuleErrorBuilder::message(sprintf(
                'new %s() is not allowed — its constructor has class-typed dependencies. '
                . 'Inject %s via the DI container instead, or use a factory.',
                $shortName,
                $shortName,
            ))
                ->identifier('di.noNewOfInjectable')
                ->build(),
        ];
    }

    /**
     * Resolve the fully-qualified class name from the New_ node.
     */
    private function resolveClassName(New_ $node, Scope $scope): ?string
    {
        if (!$node->class instanceof Name) {
            return null; // dynamic new $className(). Can't statically resolve
        }

        $name = $node->class->toString();

        if ($name === 'self' || $name === 'static') {
            $cr = $scope->getClassReflection();
            return $cr?->getName();
        }

        if ($name === 'parent') {
            $cr = $scope->getClassReflection();
            $parent = $cr?->getParentClass();
            return $parent?->getName();
        }

        if ($node->class->isSpecialClassName()) {
            return null;
        }

        // Already fully-qualified (starts with \).
        if ($node->class->isFullyQualified()) {
            return ltrim($name, '\\');
        }

        // Relative name. Resolve against the current namespace.
        $namespace = $scope->getNamespace();
        if ($namespace !== null) {
            return $namespace . '\\' . $name;
        }

        return $name;
    }

    /**
     * True when at least one required constructor parameter is typed as a
     * class or interface (not a scalar, array, callable, or enum).
     */
    private function constructorHasClassDependency(string $className): bool
    {
        if (!class_exists($className)) {
            return false;
        }

        try {
            /** @phpstan-ignore-next-line */
            $refClass = new \ReflectionClass($className);
        } catch (\ReflectionException) { // @phpstan-ignore-line
            return false;
        }

        $constructor = $refClass->getConstructor();
        if ($constructor === null) {
            return false;
        }

        foreach ($constructor->getParameters() as $param) {
            // Optional parameters (with defaults) are not hard dependencies.
            if ($param->isOptional()) {
                continue;
            }

            if ($this->parameterIsClassDependency($param)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A parameter is a class dependency when its type is (or contains) a
     * class/interface that is *not* a PHP built-in, an enum, or a scalar.
     */
    private function parameterIsClassDependency(\ReflectionParameter $param): bool
    {
        $type = $param->getType();
        if ($type === null) {
            return false; // untyped. Treat as scalar
        }

        return $this->typeContainsClassDependency($type);
    }

    private function typeContainsClassDependency(\ReflectionType $type): bool
    {
        if ($type instanceof \ReflectionNamedType) {
            return $this->namedTypeIsClassDependency($type);
        }

        if ($type instanceof \ReflectionUnionType) {
            foreach ($type->getTypes() as $inner) {
                if ($this->typeContainsClassDependency($inner)) {
                    return true;
                }
            }
            return false;
        }

        if ($type instanceof \ReflectionIntersectionType) {
            // Intersections are always class/interface types. At least one
            // is a dependency.
            return true;
        }

        return false;
    }

    private function namedTypeIsClassDependency(\ReflectionNamedType $type): bool
    {
        if ($type->isBuiltin()) {
            return false;
        }

        return $this->isServiceType($type->getName(), []);
    }

    /**
     * True when `$name` is an interface or a class that is not a value.
     *
     * @param array<string, true> $visiting Classes on the current path, so a cycle reads as a value.
     */
    private function isServiceType(string $name, array $visiting): bool
    {
        $name = ltrim($name, '\\');
        if ($name === 'Closure' || enum_exists($name)) {
            return false;
        }

        if (interface_exists($name)) {
            return true;
        }

        // Unresolvable type name. Skip to avoid false positives.
        if (!class_exists($name)) {
            return false;
        }

        /** @phpstan-ignore-next-line */
        $class = new \ReflectionClass($name);
        if ($class->isInternal()) {
            return false;
        }

        foreach ($class->getProperties() as $property) {
            if (!$property->isStatic() && !$property->isReadOnly()) {
                return true;
            }
        }

        if (isset($visiting[$name])) {
            return false;
        }
        $visiting[$name] = true;

        $constructor = $class->getConstructor();
        if ($constructor === null) {
            return false;
        }

        foreach ($constructor->getParameters() as $param) {
            if ($param->isOptional()) {
                continue;
            }
            foreach ($this->namedTypesOf($param->getType()) as $inner) {
                if (!$inner->isBuiltin() && $this->isServiceType($inner->getName(), $visiting)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<\ReflectionNamedType> */
    private function namedTypesOf(?\ReflectionType $type): array
    {
        if ($type instanceof \ReflectionNamedType) {
            return [$type];
        }
        if ($type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType) {
            $named = [];
            foreach ($type->getTypes() as $inner) {
                array_push($named, ...$this->namedTypesOf($inner));
            }

            return $named;
        }

        return [];
    }

    private function isCallerAllowlisted(string $className): bool
    {
        foreach ($this->allowlistedCallers as $allowed) {
            // Exact match or suffix match (e.g. *Factory).
            if ($className === $allowed) {
                return true;
            }
            if (str_starts_with($allowed, '*') && str_ends_with($className, substr($allowed, 1))) {
                return true;
            }
        }
        return false;
    }
}
