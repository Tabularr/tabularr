<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Core\Logging\LoggerInterface;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Routing\Router;
use App\Web\Routing\RouteTable;
use App\Web\Runtime\SaveDuringCompactionGate;
use App\Web\Security\CsrfExemptRouteRegistry;
use App\Web\Security\CsrfGuard;
use App\Web\Security\CsrfService;
use App\Web\Security\PublicRouteRegistry;
use App\Web\WebKernel;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\Support\BuildsHostNameGuard;

/**
 * The CSRF counterpart to {@see RouteAuthCoverageTest}: every state-changing route is
 * refused without a token, or is named in {@see CsrfExemptRouteRegistry} with the reason.
 *
 * ## What this asks, and of what
 *
 * It reads the real route registration, turns each state-changing route into the concrete
 * path a browser would ask for, and hands that to the real {@see CsrfGuard} with no token
 * in the session. The guard is the one the kernel runs, so a route that passes here is
 * refused in production for the same reason and by the same code.
 *
 * That is a stronger question than the one this file used to ask. Before the guard moved
 * into the kernel the check was opt-in per controller, and this test could only read each
 * handler's source and ask whether a check was reachable from it. It could not see whether
 * the check ran first, or whether its refusal was honored, and three routes were unguarded
 * when it was written: `POST /ui/hls/stop-all`, which kills every running transcode and
 * deletes its files, and the two Media Table preference writes. None of them would have
 * been noticed by a per-controller test nobody had written for those controllers. Under the
 * inversion the same omission is impossible, because forgetting to classify a route leaves
 * it guarded.
 *
 * {@see CsrfGuardTest} holds the guard's own rules. This file is about the breadth of the
 * table, and about the kernel still running the guard at all, which the last test pins.
 */
final class RouteCsrfCoverageTest extends TestCase
{
    use BuildsHostNameGuard;

    /**
     * Per-run cache. Several test methods ask for the same table, and it costs a reflection
     * pass over the kernel to build.
     *
     * @var list<array{method: string, path: string, class: class-string, action: string}>|null
     */
    private ?array $routes = null;

    protected function setUp(): void
    {
        // The guard reads the session's token, and an empty session is what a forged
        // request arrives with. Other tests in the suite leave one behind.
        unset($_SESSION['_csrf_token']);
    }

    /**
     * The claim this whole file exists for: the kernel refuses every state-changing route
     * that the registry does not name, and serves every route it does.
     *
     * Both directions are asserted from one pass, because a guard that refuses everything
     * would pass the first half while breaking the app, and an exemption that silently
     * stopped matching would pass the second half while leaving a read broken.
     */
    public function testTheKernelGuardRefusesEveryRouteTheRegistryDoesNotName(): void
    {
        $guard = $this->guard();
        $registry = new CsrfExemptRouteRegistry();
        $publicRoutes = new PublicRouteRegistry();

        $wrong = [];
        $refusedCount = 0;
        foreach ($this->stateChangingRoutes() as $route) {
            $path = self::concretePath($route['path']);
            $refused = $guard->failureForRequest(new Request($route['method'], $path)) !== null;
            // A token route is exempt by its own credential rather than by the registry.
            $exempt = $registry->isExempt($route['method'], $path)
                || $publicRoutes->carriesItsOwnCredential(new Request($route['method'], $path));
            $refusedCount += $refused ? 1 : 0;

            if ($refused === !$exempt) {
                continue;
            }

            $wrong[] = $route['method'] . ' ' . $route['path']
                . ($refused ? '  is refused but the registry exempts it' : '  is served with no token');
        }

        self::assertSame(
            [],
            $wrong,
            "The kernel CSRF guard and CsrfExemptRouteRegistry disagree about these routes. Cookies on "
            . "this host are not scoped by port (docs/SECURITY.md), so any page sharing the jar can post "
            . "to a route served without a token. Either let the guard cover it, or — if a cross-site "
            . "post really is harmless — add it to CsrfExemptRouteRegistry with the reason, in the same "
            . "commit as the route:\n  " . implode("\n  ", $wrong),
        );

        // A guard that returned null for everything would satisfy the loop above by
        // agreeing with a registry that had grown to cover the table. The count is what
        // says the refusals really happened.
        self::assertGreaterThan(
            150,
            $refusedCount,
            'The guard refused almost nothing, so the agreement above is between two empty answers.',
        );
    }

    /**
     * An exemption for a route that no longer exists is a stale claim, and it is how a list
     * like this rots into one nobody trusts.
     */
    public function testEveryExemptionNamesARouteThatStillExists(): void
    {
        $live = [];
        foreach ($this->stateChangingRoutes() as $route) {
            $live[] = $route['method'] . ' ' . $route['path'];
        }

        $stale = array_values(array_diff(array_keys(CsrfExemptRouteRegistry::EXEMPT_ROUTES), $live));

        self::assertSame(
            [],
            $stale,
            "CsrfExemptRouteRegistry::EXEMPT_ROUTES names routes that are no longer registered:\n  "
            . implode("\n  ", $stale),
        );
    }

    /** The routes that go on while a database is compacted are live ones, so a renamed route is not refused unseen. */
    public function testEveryRouteThatGoesOnDuringACompactionStillExists(): void
    {
        $live = array_column($this->stateChangingRoutes(), 'path');

        self::assertSame([], array_values(array_diff(SaveDuringCompactionGate::SAVES_NOTHING, $live)));
        self::assertSame(SaveDuringCompactionGate::SAVES_NOTHING, array_values(array_unique(SaveDuringCompactionGate::SAVES_NOTHING)));

        $gone = array_filter(SaveDuringCompactionGate::WRITES_RUNTIME_TOO, static fn(string $route): bool => !array_any($live, static fn(string $path): bool => str_ends_with($route, '*')
            ? str_starts_with($path, substr($route, 0, -1))
            : $path === $route));
        self::assertSame([], array_values($gone));
        self::assertContains(SaveDuringCompactionGate::STOP_OF_A_TASK, $live);
    }

    /**
     * An exemption is only as good as the reason beside it, and a reason nobody can weigh is
     * how a list of decisions becomes a list of habits. One sentence is the floor, not the
     * target: it has to say why a cross-site post to that route is harmless, rather than
     * that attaching a token would be inconvenient.
     */
    public function testEveryExemptionCarriesAReason(): void
    {
        $reasons = CsrfExemptRouteRegistry::EXEMPT_ROUTES;

        self::assertNotSame([], $reasons, 'The registry was emptied, so this test now checks nothing.');

        foreach ($reasons as $key => $reason) {
            self::assertGreaterThan(
                40,
                strlen($reason),
                $key . ' carries a phrase rather than a reason. Say why a cross-site post to it is harmless.',
            );
            self::assertStringContainsString(
                '.',
                $reason,
                $key . ' carries no complete sentence.',
            );
        }
    }

    /**
     * The floor under every test above. A scan that stopped resolving handlers would find
     * nothing to check and report a clean run, which is the failure mode this codebase has
     * already met: a gate that scans nothing reports clean.
     */
    public function testTheScanActuallyResolvesTheRoutingTable(): void
    {
        $routes = $this->stateChangingRoutes();

        self::assertGreaterThan(150, count($routes), 'Expected the real state-changing routing table.');

        $byKey = [];
        foreach ($routes as $route) {
            $byKey[$route['method'] . ' ' . $route['path']] = $this->shortName($route['class']) . '::' . $route['action'];
        }

        // Three routes whose handler resolution has to keep working: a plain one, one on a
        // dynamic path, and one whose guard used to live in a private helper rather than in
        // the method the router names.
        self::assertSame('LibraryController::deleteLibrary', $byKey['POST /settings/libraries/delete'] ?? null);
        self::assertSame('ApiTokenController::revoke', $byKey['POST /ui/settings/api-tokens/{id}/revoke'] ?? null);
        self::assertSame('LibraryMaintenanceController::forceMediaServer', $byKey['POST /ui/libraries/force-media-server/{type}'] ?? null);
    }

    /**
     * The premise under every test in this file: the kernel really runs the guard, after
     * the auth guard and before anything a refused request must not cause.
     *
     * Everything above asks {@see CsrfGuard} what it would answer. None of it would notice
     * the kernel dropping the call, and the suite would stay green with the check gone,
     * which is the shape of failure this codebase keeps meeting.
     *
     * Position is half the contract. After `AuthGuard`, so an anonymous caller is told it
     * is anonymous rather than that its token is wrong, and so the session this reads a
     * token out of is one the guard above accepted. Before everything listed below, because
     * a 403 that still issued a Mercure subscription, stamped the worker as active or
     * spawned the background runner is a guard in name only. That property used to be
     * asserted per controller, by mocking each collaborator and expecting it never to be
     * called; the check is in one place now, so its ordering is too.
     */
    public function testTheKernelRunsTheGuardBeforeAnythingARefusedRequestMustNotCause(): void
    {
        $dispatch = new ReflectionMethod(WebKernel::class, 'dispatchRequest');
        $file = $dispatch->getFileName();
        self::assertIsString($file);

        $lines = file($file);
        self::assertIsArray($lines);

        $body = implode('', array_slice(
            $lines,
            $dispatch->getStartLine() - 1,
            $dispatch->getEndLine() - $dispatch->getStartLine() + 1,
        ));

        $csrf = strpos($body, 'failureForRequest(');
        self::assertIsInt($csrf, 'WebKernel::dispatchRequest() no longer calls the CSRF guard.');

        $auth = strpos($body, 'AuthGuard::class');
        self::assertIsInt($auth, 'WebKernel::dispatchRequest() no longer resolves AuthGuard.');
        self::assertGreaterThan($auth, $csrf, 'The CSRF guard runs before AuthGuard.');

        // Every side effect between the auth decision and the response, in the order the
        // method performs them. A new one added above the guard belongs below it.
        $after = [
            'MercureSubscriberCookie'          => 'a refused request would be handed a live subscription',
            'stampRequest('                    => 'a refused request would count as use of the app',
            // The call, not the name: the method's own prose names both of these above the
            // guard, explaining where they run.
            '$this->releaseSessionLockForSafeMethod(' => 'a refused request would release the session lock',
            '$this->ensureBackgroundRunner('          => 'a refused request would spawn the background runner',
            '$this->dispatchSettlingOwnWrites(' => 'the handler would already have run',
        ];

        foreach ($after as $needle => $consequence) {
            $position = strpos($body, $needle);
            self::assertIsInt($position, 'WebKernel::dispatchRequest() no longer contains ' . $needle);
            self::assertLessThan(
                $position,
                $csrf,
                'The CSRF guard runs after ' . $needle . ', so ' . $consequence . '.',
            );
        }
    }

    /** GET routes are out of scope: a CSRF check on one would break every page. */
    public function testTheScanExcludesReadRoutes(): void
    {
        foreach ($this->stateChangingRoutes() as $route) {
            self::assertNotSame('GET', $route['method'], $route['path'] . ' was picked up as state-changing.');
        }
    }

    /**
     * A route pattern as the browser asks for it.
     *
     * The guard runs before the router, so it never sees `{id}`. Every placeholder becomes
     * one segment, which is what {@see \App\Web\Routing\Router} would have matched.
     */
    private static function concretePath(string $pattern): string
    {
        return (string) preg_replace('#\{[A-Za-z_][A-Za-z0-9_]*\}#', '1', $pattern);
    }

    private function guard(): CsrfGuard
    {
        return new CsrfGuard(
            new CsrfService(),
            self::createStub(LoggerInterface::class),
            $this->hostNameGuard(),
            new CsrfExemptRouteRegistry(),
        );
    }

    /**
     * The real routing table, restricted to POST/PUT/DELETE, with each route resolved to the
     * controller class and method it dispatches to.
     *
     * The handler is an arrow function, so `getClosureUsedVariables()` hands back the
     * captured controller *object*, which gives the class, and the closure's own file and
     * line give the registration line, which gives the method name. Both come from the code
     * that really runs; nothing here is restated from a list.
     *
     * @return list<array{method: string, path: string, class: class-string, action: string}>
     */
    private function stateChangingRoutes(): array
    {
        if ($this->routes !== null) {
            return $this->routes;
        }

        $router = new class extends Router {
            /** @var list<array{method: string, path: string, handler: callable}> */
            public array $recorded = [];

            public function post(string $path, callable $handler): void
            {
                $this->recorded[] = ['method' => 'POST', 'path' => $this->recordPath($path), 'handler' => $handler];
                parent::post($path, $handler);
            }

            /**
             * The POST answers with the GET handler, which names the controller method, so it
             * is recorded with that handler rather than the router's own wrapper around it.
             */
            public function getWithPostedQuery(string $path, callable $handler, string $postPath): void
            {
                $this->recorded[] = ['method' => 'POST', 'path' => $this->recordPath($postPath), 'handler' => $handler];
                parent::get($path, $handler);
                parent::post($postPath, $handler);
            }

            public function put(string $path, callable $handler): void
            {
                $this->recorded[] = ['method' => 'PUT', 'path' => $this->recordPath($path), 'handler' => $handler];
                parent::put($path, $handler);
            }

            public function delete(string $path, callable $handler): void
            {
                $this->recorded[] = ['method' => 'DELETE', 'path' => $this->recordPath($path), 'handler' => $handler];
                parent::delete($path, $handler);
            }

            /** Router::normalizePath() is private; this is the same rule, for the key only. */
            private function recordPath(string $path): string
            {
                $path = trim($path);
                if ($path === '' || $path === '/') {
                    return '/';
                }

                return rtrim('/' . ltrim($path, '/'), '/');
            }
        };

        $this->invokeRegisterRoutes($router);

        $routes = [];
        foreach ($router->recorded as $entry) {
            $resolved = $this->resolveHandler($entry['handler']);
            if ($resolved === null) {
                self::fail(sprintf(
                    '%s %s could not be resolved to a controller method. The registration syntax has '
                    . 'changed and this test would silently stop checking it.',
                    $entry['method'],
                    $entry['path'],
                ));
            }

            $routes[] = [
                'method' => $entry['method'],
                'path'   => $entry['path'],
                'class'  => $resolved['class'],
                'action' => $resolved['action'],
            ];
        }

        return $this->routes = $routes;
    }

    /**
     * The controller class and method behind one registered handler.
     *
     * @return array{class: class-string, action: string}|null
     */
    private function resolveHandler(callable $handler): ?array
    {
        if (!$handler instanceof \Closure) {
            return null;
        }

        $function = new ReflectionFunction($handler);

        $controller = null;
        foreach ($function->getClosureUsedVariables() as $captured) {
            if (is_object($captured) && str_starts_with($captured::class, 'App\\Web\\')) {
                $controller = $captured;
                break;
            }
        }
        if ($controller === null) {
            return null;
        }

        $file = $function->getFileName();
        $line = $function->getStartLine();
        if ($file === false || $line < 1) {
            return null;
        }

        $lines = file($file);
        if ($lines === false || !isset($lines[$line - 1])) {
            return null;
        }

        if (preg_match('#->([A-Za-z_][A-Za-z0-9_]*)\(\$#', $lines[$line - 1], $matches) !== 1) {
            return null;
        }

        return ['class' => $controller::class, 'action' => $matches[1]];
    }

    /**
     * Drive the real route table against the recording router, with
     * uninitialized controllers. The same trick, and the same reason, as
     * {@see RouteAuthCoverageTest::registeredRoutes()}: the closures are never called here,
     * and building thirty real controllers would mean booting the container and opening the
     * library database to answer a static question.
     */
    private function invokeRegisterRoutes(Router $router): void
    {
        $register = new ReflectionMethod(RouteTable::class, 'register');

        $arguments = [];
        foreach ($register->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
                self::fail('RouteTable::register() gained a non-class parameter this test cannot supply.');
            }

            $name = $type->getName();
            if ($name === Router::class) {
                $arguments[] = $router;
                continue;
            }

            self::assertTrue(class_exists($name), $name . ' must be a real class.');
            $arguments[] = (new ReflectionClass($name))->newInstanceWithoutConstructor();
        }

        $register->invokeArgs(null, $arguments);
    }

    private function shortName(string $class): string
    {
        $position = strrpos($class, '\\');

        return $position === false ? $class : substr($class, $position + 1);
    }

    /** Keeps the Request/Response imports honest for static analysis of the closure shape. */
    public function testTheRouterContractIsTheOneThisTestAssumes(): void
    {
        $dispatch = new ReflectionMethod(Router::class, 'dispatch');

        self::assertSame(Request::class, ($dispatch->getParameters()[0]->getType() instanceof ReflectionNamedType)
            ? $dispatch->getParameters()[0]->getType()->getName()
            : '');
        self::assertStringContainsString(Response::class, (string) $dispatch->getReturnType());
    }
}
