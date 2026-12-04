<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\PathListController;
use App\Web\Controllers\PathNavController;
use App\Web\Http\Request;
use App\Web\Http\Response;

final class PathNavigationRoutes
{
    public static function register(
        Router $router,
        PathNavController $pathNavController,
        PathListController $pathListController,
    ): void {
        $router->get('/partials/path-lists/favorites', fn(Request $r): Response => $pathListController->favorites($r));
        $router->post('/partials/path-lists/favorites/save', fn(Request $r): Response => $pathListController->saveFavorite($r));
        $router->post('/partials/path-lists/favorites/delete', fn(Request $r): Response => $pathListController->deleteFavorite($r));
        $router->get('/partials/path-lists/recent', fn(Request $r): Response => $pathListController->recent($r));
        $router->post('/partials/path-lists/recent/clear', fn(Request $r): Response => $pathListController->clearRecent($r));
        $router->post('/ui/path-lists/recent/add', fn(Request $r): Response => $pathListController->addRecentPath($r));
        $router->get('/partials/path-nav/tags', fn(Request $r): Response => $pathNavController->tagsPartial($r));
        $router->post('/partials/path-nav/tags/pin', fn(Request $r): Response => $pathNavController->toggleTagPin($r));
        $router->get('/partials/path-nav/subfolders', fn(Request $r): Response => $pathNavController->subfoldersPartial($r));
        $router->get('/ui/path-nav/check-subfolders', fn(Request $r): Response => $pathNavController->checkSubfolders($r));
    }
}
