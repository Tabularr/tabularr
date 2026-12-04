<?php

declare(strict_types=1);

namespace App\Kernel\Definitions;

use DI\Container;

/**
 * Type-safe container resolution shared by the DI definition providers.
 *
 * A provider closure receives the {@see Container} and pulls each collaborator through this
 * method, so PHPStan keeps the resolved type. A provider is composition-root data invoked in
 * a static context with no `$this`, so the method is static.
 */
trait ResolvesFromContainer
{
    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    private static function resolve(Container $c, string $id): object
    {
        /** @var T */
        return $c->get($id);
    }
}
