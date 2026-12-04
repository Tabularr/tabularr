<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\MetadataLockController;
use App\Web\Http\Request;
use App\Web\Http\Response;

/** The Sources tab's sentence about a title's locks, its Unlock, and the undo of a lock run. */
final class MetadataLockRoutes
{
    public static function register(Router $router, MetadataLockController $controller): void
    {
        $router->get('/partials/title/{id}/metadata-locks', fn(Request $request): Response => $controller->block($request));
        $router->post('/ui/title/{id}/metadata-locks/unlock', fn(Request $request): Response => $controller->unlock($request));
        $router->post('/ui/tasks/{id}/undo-lock', fn(Request $request): Response => $controller->undo($request));
    }
}
