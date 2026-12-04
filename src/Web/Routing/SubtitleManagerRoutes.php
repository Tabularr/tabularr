<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\SubtitleManagerController;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * The routes of Edit Subtitles and of its step 2 frame. The later steps add their routes here,
 * and docs/SUBTITLE_MANAGER.md "Routes" lists them all.
 */
final class SubtitleManagerRoutes
{
    public static function register(Router $router, SubtitleManagerController $controller): void
    {
        $router->getWithPostedQuery('/partials/subtitles', fn(Request $request): Response => $controller->dialog($request), '/partials/subtitles/open');
        $router->getWithPostedQuery('/partials/subtitles/tree', fn(Request $request): Response => $controller->tree($request), '/partials/subtitles/tree');
        $router->get('/partials/subtitles/video', fn(Request $request): Response => $controller->video($request));
        $router->post('/ui/subtitles/view', fn(Request $request): Response => $controller->saveView($request));
        $router->post('/partials/subtitles/step/{action}', fn(Request $request): Response => $controller->step($request));
    }
}
