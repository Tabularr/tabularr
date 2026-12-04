<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Contracts;

/**
 * Narrow interface for resolving a task class by name at runtime.
 *
 * The single implementation wraps the DI container and is allowlisted in
 * NoServiceLocatorInjectionRule. No other App class depends on the container directly.
 */
interface TaskInstantiator
{
    /**
     * @template T of object
     * @param class-string<T> $className
     * @return T
     */
    public function instantiate(string $className): object;
}
