<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\NotificationController;
use App\Web\Http\Request;
use App\Web\Http\Response;

/** The Notifications settings page, its partials and the JSON writes behind its dialog. */
final class NotificationRoutes
{
    public static function register(Router $router, NotificationController $controller): void
    {
        $router->get('/settings/notifications', fn(Request $request): Response => $controller->index($request));
        $router->get('/settings/notifications/list', fn(Request $request): Response => $controller->listPartial($request));
        $router->get('/settings/notifications/{id}/deliveries', fn(Request $request): Response => $controller->deliveries($request));
        $router->post('/ui/settings/notifications', fn(Request $request): Response => $controller->create($request));
        $router->post('/ui/settings/notifications/{id}', fn(Request $request): Response => $controller->update($request));
        $router->post('/ui/settings/notifications/{id}/enabled', fn(Request $request): Response => $controller->setEnabled($request));
        $router->post('/ui/settings/notifications/{id}/delete', fn(Request $request): Response => $controller->delete($request));
        $router->post('/ui/settings/notifications/{id}/test', fn(Request $request): Response => $controller->test($request));
        $router->post('/ui/settings/notifications/{id}/reveal', fn(Request $request): Response => $controller->reveal($request));
        $router->post('/ui/settings/notifications/{id}/signing-secret', fn(Request $request): Response => $controller->regenerateSigningSecret($request));
    }
}
