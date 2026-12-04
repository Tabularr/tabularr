<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\ScriptTaskController;
use App\Web\Http\Request;
use App\Web\Http\Response;

/** Settings → Script Tasks and the writes behind its switches and buttons. */
final class ScriptTaskRoutes
{
    public static function register(Router $router, ScriptTaskController $scriptTaskController): void
    {
        $router->get('/settings/script-tasks', fn(Request $request): Response => $scriptTaskController->index($request));
        $router->get('/settings/script-tasks/list', fn(Request $request): Response => $scriptTaskController->listPartial($request));
        $router->post('/ui/settings/script-tasks/switch', fn(Request $request): Response => $scriptTaskController->setSwitch($request));
        $router->post('/ui/settings/script-tasks/remove', fn(Request $request): Response => $scriptTaskController->remove($request));
        $router->post('/ui/settings/script-tasks/check', fn(Request $request): Response => $scriptTaskController->checkAgain($request));
        $router->post('/ui/settings/script-tasks/new-key', fn(Request $request): Response => $scriptTaskController->newKey($request));
    }
}
