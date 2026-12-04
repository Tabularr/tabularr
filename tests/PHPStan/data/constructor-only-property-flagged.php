<?php

declare(strict_types=1);

namespace App\ReadonlyFixtures;

class PromotedDependencies
{
    public function __construct(
        private \stdClass $privateDependency,
        protected string $protectedValue,
        public int $publicValue = 1,
    ) {}
}

class AssignedDependencies
{
    private \stdClass $dependency;
    protected string $value;
    public mixed $payload;

    public function __construct(\stdClass $dependency, string $value, mixed $payload)
    {
        $this->dependency = $dependency;
        $this->value = trim($value);
        $this->payload = $payload;
    }

    public function mutateObject(): void
    {
        $this->dependency->value = 2;
    }
}

class ConditionalInitialization
{
    private string $value;

    public function __construct(bool $condition)
    {
        if ($condition) {
            $this->value = 'first';
        } else {
            $this->value = 'second';
        }
    }
}

trait ConstructorDependency
{
    public function __construct(private \stdClass $dependency) {}
}

class UsesConstructorDependency
{
    use ConstructorDependency;
}

$anonymous = new class (new \stdClass()) {
    public function __construct(private \stdClass $dependency) {}
};

class ArrayAccessMutation
{
    public function __construct(private \ArrayObject $items) {}

    public function append(): void
    {
        $this->items[] = 'item';
    }
}
