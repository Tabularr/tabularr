<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Tasks\Execution\Contracts\TaskInstantiator;
use Psr\Container\ContainerInterface;

/**
 * Adapter that wraps a PSR-11 ContainerInterface behind the TaskInstantiator interface. It
 * is the single sanctioned class that may hold the container at runtime, and is allowlisted
 * in NoServiceLocatorInjectionRule.
 */
class ContainerTaskInstantiator implements TaskInstantiator
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {}

    /**
     * @template T of object
     * @param class-string<T> $className
     * @return T
     */
    public function instantiate(string $className): object
    {
        /** @var T */
        return $this->container->get($className);
    }
}
