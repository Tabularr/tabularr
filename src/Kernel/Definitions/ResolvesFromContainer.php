<?php

declare(strict_types=1);

namespace App\Kernel\Definitions;

use App\Core\Background\DeferredService;
use DI\Container;
use DI\Definition\Helper\FactoryDefinitionHelper;

use function DI\factory;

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

    /**
     * A new instance each time, where {@see resolve()} gives the one the process shares.
     *
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    private static function makeNew(Container $c, string $id): object
    {
        /** @var T */
        return $c->make($id);
    }

    /**
     * A definition of a constructor parameter of a background duty whose service is made when the
     * duty first uses it, see {@see DeferredService}. The service's own definition makes it, so it
     * is the one every other class of the process gets.
     *
     * @param class-string $class The class of the service, which is not an interface.
     * @param class-string|null $id The interface the container knows the service by, where that is not `$class`.
     */
    private static function deferred(string $class, ?string $id = null): FactoryDefinitionHelper
    {
        return factory(static fn(Container $container): object => DeferredService::of($class, static fn(): object => self::resolve($container, $id ?? $class)));
    }
}
