<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Web\Routing\Router;
use App\Web\Routing\RouteTable;
use PHPUnit\Framework\Assert;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * The real route table, read by driving {@see RouteTable::register()} against a bare Router.
 *
 * The controllers are only captured inside closures that dispatch never calls here, so
 * uninitialized instances are enough. `newInstanceWithoutConstructor()` is used rather than
 * `createMock()` because some controllers are `final`, and skipping the constructor keeps
 * the read away from the filesystem and SQLite.
 */
final class RegisteredRoutes
{
    /** @return list<array{method: string, path: string}> */
    public static function all(): array
    {
        $router = new Router();
        $register = new ReflectionMethod(RouteTable::class, 'register');

        $arguments = [];
        foreach ($register->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
                Assert::fail('RouteTable::register() gained a non-class parameter this helper cannot supply.');
            }

            $name = $type->getName();
            if ($name === Router::class) {
                $arguments[] = $router;
                continue;
            }

            // class_exists() proves to static analysis that the hint names a real class.
            Assert::assertTrue(class_exists($name), $name . ' must be a real class.');
            $arguments[] = (new ReflectionClass($name))->newInstanceWithoutConstructor();
        }

        $register->invokeArgs(null, $arguments);

        return $router->registeredRoutes();
    }
}
