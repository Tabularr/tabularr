<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1;

use PHPUnit\Framework\TestCase;
use Tests\Support\Web\RegisteredRoutes;

/**
 * Every `/api/v1/` route the app registers is an operation in `api/openapi.yaml`, and every
 * operation there has a route, so the reference never documents an endpoint that is not
 * served or serves one it does not document. It reads the real route table, so a v1 route
 * registered outside the v1 registrars counts too.
 */
final class OpenApiRouteInventoryTest extends TestCase
{
    private const string V1_PREFIX = '/api/v1/';

    /** The one route under `/api/` outside v1, as docs/API.md "Four prefixes" says. */
    private const string HEALTH_PATH = '/api/health';

    public function testTheRoutesAreTheDocumentedOperations(): void
    {
        $routes = [];
        foreach (RegisteredRoutes::all() as $route) {
            if (str_starts_with($route['path'], self::V1_PREFIX)) {
                $routes[] = $route['method'] . ' ' . $route['path'];
            }
        }

        $documented = array_map(
            static fn(string $operation): string => preg_replace('/^(\S+) /', '$1 /api/v1', $operation) ?? $operation,
            array_keys(OpenApiDocumentTest::operations()),
        );

        sort($routes);
        sort($documented);
        self::assertSame($documented, $routes);
    }

    /** A private route belongs under `/ui/`, so `/api/` holds the public API and the health probe alone. */
    public function testApiHoldsOnlyTheVersionedApiAndTheHealthProbe(): void
    {
        $strays = [];
        foreach (RegisteredRoutes::all() as $route) {
            $path = $route['path'];
            if (str_starts_with($path, '/api/') && !str_starts_with($path, self::V1_PREFIX) && $path !== self::HEALTH_PATH) {
                $strays[] = $route['method'] . ' ' . $path;
            }
        }

        self::assertSame([], $strays, 'A route the app calls itself goes under /ui/.');
    }
}
