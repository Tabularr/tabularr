<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Routing;

use App\Web\Controllers\SubtitleManagerController;
use App\Web\Routing\Router;
use App\Web\Routing\SubtitleManagerRoutes;
use App\Web\Security\PublicRouteRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class SubtitleManagerRoutesTest extends TestCase
{
    public function testRegistersTheModalsRoutesAndNoneIsPublic(): void
    {
        $router = new Router();
        $controller = (new ReflectionClass(SubtitleManagerController::class))->newInstanceWithoutConstructor();

        SubtitleManagerRoutes::register($router, $controller);

        self::assertSame([
            ['method' => 'GET', 'path' => '/partials/subtitles'],
            ['method' => 'POST', 'path' => '/partials/subtitles/open'],
            ['method' => 'GET', 'path' => '/partials/subtitles/tree'],
            ['method' => 'POST', 'path' => '/partials/subtitles/tree'],
            ['method' => 'GET', 'path' => '/partials/subtitles/video'],
            ['method' => 'POST', 'path' => '/ui/subtitles/view'],
            ['method' => 'POST', 'path' => '/partials/subtitles/step/{action}'],
        ], $router->registeredRoutes());
        foreach ($router->registeredRoutes() as $route) {
            self::assertFalse((new PublicRouteRegistry())->isPublic($route['path']), $route['path']);
        }
    }
}
