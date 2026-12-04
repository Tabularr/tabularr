<?php

declare(strict_types=1);

namespace App\ReadonlyFixtures;

readonly class ImmutableClass
{
    public function __construct(private \stdClass $dependency) {}
}

class ExemptDeclarations
{
    private static string $staticValue;
    private $untyped;
    private string $neverWritten;

    public function __construct(private readonly \stdClass $dependency)
    {
        self::$staticValue = 'value';
        $this->untyped = 'value';
    }
}

class MutableProperties
{
    private string $setter;
    private ?\stdClass $lazy = null;
    private int $reset;
    private int $increment;
    private array $items;
    private string $cloned;
    private string $reference;
    private string $unset;

    public function __construct()
    {
        $this->lazy = null;
        $this->setter = 'initial';
        $this->reset = 1;
        $this->increment = 0;
        $this->items = [];
        $this->cloned = 'initial';
        $this->reference = 'initial';
        $this->unset = 'initial';
    }

    public function setValue(string $value): void
    {
        $this->setter = $value;
    }

    public function getLazy(): \stdClass
    {
        return $this->lazy ??= new \stdClass();
    }

    public function reset(): void
    {
        $this->reset = 0;
        $this->increment++;
        $this->items[] = 'item';
        unset($this->unset);
    }

    public function withValue(string $value): self
    {
        $copy = clone $this;
        $copy->cloned = $value;
        return $copy;
    }

    public function reference(): void
    {
        $reference =& $this->reference;
        $reference = 'changed';
    }
}

class DeferredConstructorWrite
{
    private string $value;

    public function __construct()
    {
        $this->value = 'initial';
        $callback = function (): void {
            $this->value = 'later';
        };
    }
}

class DynamicWrite
{
    public function __construct(private string $value) {}

    public function set(string $name, string $value): void
    {
        $this->$name = $value;
    }
}

class KnownDynamicWrite
{
    public function __construct(private string $value) {}

    public function set(string $value): void
    {
        $name = 'value';
        $this->$name = $value;
    }
}

class OtherInstanceWrite
{
    public function __construct(private string $value, ?self $other = null)
    {
        if ($other !== null) {
            $other->value = 'updated';
        }
    }
}

class CloneReinitialization
{
    public function __construct(private string $value) {}

    public function __clone(): void
    {
        $this->value = 'cloned';
    }
}

class PromotedReference
{
    public function __construct(private string &$value) {}
}

class ForeachReference
{
    public function __construct(private array $items) {}

    public function double(): void
    {
        foreach ($this->items as &$item) {
            $item *= 2;
        }
        unset($item);
    }
}

class BoundClosureWrite
{
    public function __construct(private string $value) {}
}

function rewriteBound(BoundClosureWrite $object): void
{
    \Closure::bind(function (): void {
        $this->value = 'changed';
    }, $object, BoundClosureWrite::class)();
}

class WakeupReinitialization
{
    public function __construct(private string $value) {}

    public function __unserialize(array $data): void
    {
        $this->value = (string) ($data['value'] ?? '');
    }
}
