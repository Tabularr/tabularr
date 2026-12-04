<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Http\Request;
use App\Web\Http\Response;

class Router
{
    /** @var array<string, callable(Request): Response> */
    private array $routes = [];
    /** @var array<int, array{method:string,path:string,regex:string,paramNames:array<int,string>,handler:callable(Request):Response}> */
    private array $dynamicRoutes = [];

    public function get(string $path, callable $handler): void
    {
        $this->addRoute('GET', $path, $handler);
    }

    public function post(string $path, callable $handler): void
    {
        $this->addRoute('POST', $path, $handler);
    }

    public function put(string $path, callable $handler): void
    {
        $this->addRoute('PUT', $path, $handler);
    }

    public function delete(string $path, callable $handler): void
    {
        $this->addRoute('DELETE', $path, $handler);
    }

    public function patch(string $path, callable $handler): void
    {
        $this->addRoute('PATCH', $path, $handler);
    }

    /**
     * Registers a GET route, and a POST route at `$postPath` that answers the same GET for a
     * query posted as the body.
     *
     * A selection of table rows names each file by its id, so from about 1,500 rows its address
     * passes what a server or a proxy in front of Tabularr accepts, which then answers 431 or 414
     * before Tabularr reads the request. The page posts such a selection as a JSON body instead,
     * and the handler gets {@see Request::asGetOf()}, which it cannot tell from the GET. The post
     * meets the CSRF check and the sign-in like every other POST, because the kernel checks both
     * before it dispatches.
     *
     * @param callable(Request): Response $handler
     */
    public function getWithPostedQuery(string $path, callable $handler, string $postPath): void
    {
        $this->get($path, $handler);
        $getPath = $this->normalizePath($path);
        $this->post($postPath, static fn(Request $request): Response => $handler($request->asGetOf($getPath)));
    }

    public function dispatch(Request $request): ?Response
    {
        $method = $request->getMethod();
        $normalizedPath = $this->normalizePath($request->getPath());

        $routeKey = $method . ' ' . $normalizedPath;
        $handler = $this->routes[$routeKey] ?? null;
        if ($handler === null && $method === 'HEAD') {
            $handler = $this->routes['GET ' . $normalizedPath] ?? null;
        }
        if ($handler === null) {
            foreach ($this->dynamicRoutes as $route) {
                if ($route['method'] !== $method && !($method === 'HEAD' && $route['method'] === 'GET')) {
                    continue;
                }

                if (!preg_match($route['regex'], $normalizedPath, $matches)) {
                    continue;
                }

                $params = [];
                foreach ($route['paramNames'] as $paramName) {
                    if (array_key_exists($paramName, $matches)) {
                        $params[$paramName] = $matches[$paramName];
                    }
                }

                return ($route['handler'])($request->withRouteParams($params));
            }

            return null;
        }

        return $handler($request);
    }

    /**
     * Every registered route, as `{method, path}` pairs, static routes first and then
     * dynamic ones with their `{param}` placeholders intact.
     *
     * Read-only introspection with no effect on dispatch. It exists so
     * {@see \Tests\Unit\Web\Security\RouteAuthCoverageTest} can walk the real routing
     * table and fail the build when a new endpoint is neither gated by
     * {@see \App\Web\Security\AuthGuard} nor listed in
     * {@see \App\Web\Security\PublicRouteRegistry}. A hand-maintained copy of the
     * route list would drift from this one without saying so.
     *
     * @return list<array{method: string, path: string}>
     */
    public function registeredRoutes(): array
    {
        $routes = [];

        foreach (array_keys($this->routes) as $routeKey) {
            $parts = explode(' ', $routeKey, 2);
            if (count($parts) !== 2) {
                continue;
            }

            $routes[] = ['method' => $parts[0], 'path' => $parts[1]];
        }

        foreach ($this->dynamicRoutes as $route) {
            $routes[] = ['method' => $route['method'], 'path' => $route['path']];
        }

        return $routes;
    }

    /**
     * The methods some route answers at this path, for a 405's `Allow` header. Empty when no
     * route serves the path under any method.
     *
     * @return list<string>
     */
    public function allowedMethods(string $path): array
    {
        $normalizedPath = $this->normalizePath($path);
        $methods = [];
        foreach (array_keys($this->routes) as $routeKey) {
            $parts = explode(' ', $routeKey, 2);
            if (count($parts) === 2 && $parts[1] === $normalizedPath) {
                $methods[] = $parts[0];
            }
        }
        foreach ($this->dynamicRoutes as $route) {
            if (preg_match($route['regex'], $normalizedPath) === 1) {
                $methods[] = $route['method'];
            }
        }

        return array_values(array_unique($methods));
    }

    private function addRoute(string $method, string $path, callable $handler): void
    {
        $normalizedPath = $this->normalizePath($path);
        if (!str_contains($normalizedPath, '{')) {
            $this->routes[$method . ' ' . $normalizedPath] = $handler;
            return;
        }

        $paramNames = [];
        $segments = explode('/', ltrim($normalizedPath, '/'));
        $regexParts = [];

        foreach ($segments as $segment) {
            if (preg_match('/^\{([a-zA-Z_][a-zA-Z0-9_]*)}$/', $segment, $matches) === 1) {
                $paramNames[] = $matches[1];
                $regexParts[] = '(?P<' . $matches[1] . '>[^/]+)';
                continue;
            }

            $regexParts[] = preg_quote($segment, '#');
        }

        $regex = '#^/' . implode('/', $regexParts) . '$#';

        $this->dynamicRoutes[] = [
            'method'     => $method,
            'path'       => $normalizedPath,
            'regex'      => $regex,
            'paramNames' => $paramNames,
            'handler'    => $handler,
        ];
    }

    private function normalizePath(string $path): string
    {
        $path = trim($path);
        if ($path === '' || $path === '/') {
            return '/';
        }

        $path = '/' . ltrim($path, '/');
        return rtrim($path, '/');
    }
}
