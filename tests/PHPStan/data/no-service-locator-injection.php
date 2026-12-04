<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use DI\Container;
use Psr\Container\ContainerInterface;

/** Flagged: injects DI\Container directly (via imported name). */
final class ServiceLocatorWithContainer
{
    public function __construct(
        private readonly Container $container,
    )
    {
    }
}

/** Flagged: injects ContainerInterface directly. */
final class ServiceLocatorWithInterface
{
    public function __construct(
        private readonly ContainerInterface $container,
    )
    {
    }
}

/** Flagged: injects both container and interface. Two parameters flagged. */
final class ServiceLocatorWithBoth
{
    public function __construct(
        private readonly Container          $container,
        private readonly ContainerInterface $containerInterface,
    )
    {
    }
}

/** Not flagged: explicit dependency injection. No container parameter. */
final class ProperDependencyInjection
{
    public function __construct(
        private readonly SomeService    $service,
        private readonly SomeRepository $repo,
    )
    {
    }
}

/** Not flagged: uses container in a non-constructor method. */
final class ContainerAsMethodParam
{
    public function build(Container $container): object
    {
        return $container->get('some_service');
    }
}

/** Not flagged: this class is in the rule's allowlist. */
final class AllowedFactory
{
    public function __construct(
        private readonly Container $container,
    )
    {
    }
}

// Dummy classes used in the ProperDependencyInjection fixture.
final class SomeService
{
}

final class SomeRepository
{
}
