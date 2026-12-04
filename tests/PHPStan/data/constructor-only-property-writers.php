<?php

declare(strict_types=1);

namespace App\ReadonlyFixtures;

function changeValue(ExternallyMutable $object): void
{
    $object->value = 'changed';
}

class ChildDependency extends ParentDependency
{
    public function replace(\stdClass $dependency): void
    {
        $this->dependency = $dependency;
    }
}

function replaceDependency(ReflectionSeam $object, \stdClass $dependency): void
{
    (new \ReflectionProperty(ReflectionSeam::class, 'dependency'))->setValue($object, $dependency);
}

class DynamicallyMutableChild extends DynamicallyMutableParent
{
    public function replace(string $name): void
    {
        $this->$name = 'changed';
    }
}
