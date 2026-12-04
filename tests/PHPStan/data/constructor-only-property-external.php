<?php

declare(strict_types=1);

namespace App\ReadonlyFixtures;

class ExternallyMutable
{
    public function __construct(public string $value) {}
}

class ParentDependency
{
    public function __construct(protected \stdClass $dependency) {}
}

class CloneWithMutation
{
    public function __construct(private string $value) {}

    public function withValue(string $value): self
    {
        return clone($this, ['value' => $value]);
    }
}

class ReferenceArgument
{
    public function __construct(private array $values) {}

    public function sort(): void
    {
        sort($this->values);
    }
}

class ReflectionSeam
{
    public function __construct(private \stdClass $dependency) {}
}

class DynamicallyMutableParent
{
    public function __construct(protected string $value) {}
}
