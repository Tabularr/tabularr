<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1;

use App\Web\Api\V1\V1Auth;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Routing\Router;
use App\Web\Routing\RouteTable;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\Support\Web\RecordingApiAuthGuard;

/**
 * Every `/api/v1/` handler checks the caller's token for the scope `api/openapi.yaml` names
 * before it does anything else.
 *
 * Each route is dispatched with a bearer token against controllers that hold nothing but a
 * {@see V1Auth} whose guard refuses every token. A handler that authorizes first answers 401
 * and asks for its scope once. A handler that skips the check, asks for another scope, or
 * touches a dependency first fails here, because every other dependency is uninitialized and
 * reading one throws.
 */
final class V1HandlersAuthorizeFirstTest extends TestCase
{
    /** The operations that need no token, each a deliberate decision. */
    private const array PUBLIC_OPERATIONS = ['GET /openapi.json'];

    public function testEveryHandlerAsksForItsDocumentedScopeBeforeAnythingElse(): void
    {
        [$router, $guard] = self::routerWithRefusingAuth();
        $wrong = [];
        $checked = 0;

        foreach (OpenApiDocumentTest::operations() as $operation => $spec) {
            [$method, $path] = explode(' ', $operation, 2);
            $scope = $spec['x-required-scope'] ?? null;
            if (!is_string($scope)) {
                if (!in_array($operation, self::PUBLIC_OPERATIONS, true)) {
                    $wrong[] = $operation . ' documents no scope and is not a listed public operation';
                }
                continue;
            }

            $problem = self::askedScope($router, $guard, $method, '/api/v1' . $path, $scope);
            if ($problem !== null) {
                $wrong[] = $operation . ': ' . $problem;
            }
            $checked++;
        }

        self::assertSame([], $wrong);
        self::assertGreaterThanOrEqual(50, $checked, 'The walk lost its operations.');
    }

    public function testTheCheckCatchesAHandlerThatSkipsOrMisnamesTheScope(): void
    {
        $guard = new RecordingApiAuthGuard();
        $auth = new V1Auth($guard);
        $router = new Router();
        $router->get('/api/v1/planted/skips', static fn(Request $r): Response => Response::json([]));
        $router->get('/api/v1/planted/misnames', static function (Request $r) use ($auth): Response {
            $auth->authorize($r, 'library:read');

            return Response::json([]);
        });
        $router->get('/api/v1/planted/right', static function (Request $r) use ($auth): Response {
            $auth->authorize($r, 'tasks:read');

            return Response::json([], 401);
        });

        self::assertNotNull(self::askedScope($router, $guard, 'GET', '/api/v1/planted/skips', 'tasks:read'));
        self::assertNotNull(self::askedScope($router, $guard, 'GET', '/api/v1/planted/misnames', 'tasks:read'));
        self::assertNull(self::askedScope($router, $guard, 'GET', '/api/v1/planted/right', 'tasks:read'));
    }

    public function testAHandlerThatTouchesADependencyFirstFailsTheWalk(): void
    {
        $guard = new RecordingApiAuthGuard();
        $handler = new class {
            public \Countable $jobs;

            public function list(Request $request): Response
            {
                return Response::json(['count' => count($this->jobs)]);
            }
        };
        $router = new Router();
        $router->get('/api/v1/planted/works-first', static fn(Request $r): Response => $handler->list($r));

        $this->expectException(\Error::class);
        self::askedScope($router, $guard, 'GET', '/api/v1/planted/works-first', 'tasks:read');
    }

    /**
     * What is wrong with how a route authorizes, or null when it asks for `$scope` first.
     *
     * A handler that touches a dependency before authorizing throws, which fails the test.
     */
    private static function askedScope(Router $router, RecordingApiAuthGuard $guard, string $method, string $path, string $scope): ?string
    {
        $guard->forget();
        $request = new Request($method, preg_replace('/\{[^}]+\}/', '999999', $path) ?? $path, [], ['Authorization' => 'Bearer tbr_authorize_first_test']);

        $response = $router->dispatch($request);
        $asked = $guard->asked();
        if ($asked !== [$scope]) {
            return 'asked for [' . implode(', ', $asked) . '], not ' . $scope;
        }

        return $response?->getStatusCode() === 401 ? null : 'answered ' . ($response?->getStatusCode() ?? 'nothing') . ' to a refused token';
    }

    /**
     * The real route table over controllers whose only initialized dependency is a V1Auth.
     *
     * @return array{Router, RecordingApiAuthGuard}
     */
    private static function routerWithRefusingAuth(): array
    {
        $guard = new RecordingApiAuthGuard();
        $auth = new V1Auth($guard);
        $router = new Router();
        $register = new ReflectionMethod(RouteTable::class, 'register');

        $arguments = [];
        foreach ($register->getParameters() as $parameter) {
            $type = $parameter->getType();
            Assert::assertInstanceOf(ReflectionNamedType::class, $type);
            $name = $type->getName();
            if ($name === Router::class) {
                $arguments[] = $router;
                continue;
            }
            Assert::assertTrue(class_exists($name), $name . ' must be a real class.');
            $arguments[] = self::withAuth((new ReflectionClass($name))->newInstanceWithoutConstructor(), $auth);
        }
        $register->invokeArgs(null, $arguments);

        return [$router, $guard];
    }

    /** The controller with every V1Auth property it declares set to `$auth`. */
    private static function withAuth(object $controller, V1Auth $auth): object
    {
        foreach ((new ReflectionClass($controller))->getProperties() as $property) {
            $type = $property->getType();
            if ($type instanceof ReflectionNamedType && $type->getName() === V1Auth::class) {
                $name = $property->getName();
                \Closure::bind(function () use ($name, $auth): void {
                    $this->{$name} = $auth;
                }, $controller, $controller::class)();
            }
        }

        return $controller;
    }
}
