<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\NewSubtitlesController;
use App\Web\Http\Request;
use App\Web\Http\Response;

/** New Subtitles and the actions on its rows, its bar, and Edit Subtitles' strip. */
final class NewSubtitlesRoutes
{
    public static function register(Router $router, NewSubtitlesController $controller): void
    {
        $router->get('/new-subtitles', fn(Request $request): Response => $controller->page($request));
        $router->get('/partials/new-subtitles', fn(Request $request): Response => $controller->content($request));
        $router->get('/partials/new-subtitles/alerts', fn(Request $request): Response => $controller->alerts($request));
        $router->post('/ui/new-subtitles/check', fn(Request $request): Response => $controller->check($request));
        $router->post('/ui/new-subtitles/ignore', fn(Request $request): Response => $controller->ignore($request));
        $router->post('/ui/new-subtitles/stop-ignoring', fn(Request $request): Response => $controller->stopIgnoring($request));
        $router->post('/ui/new-subtitles/counts', fn(Request $request): Response => $controller->counts($request));
        $router->post('/ui/new-subtitles/selection', fn(Request $request): Response => $controller->selection($request));
        $router->post('/ui/new-subtitles/trash-dialog', fn(Request $request): Response => $controller->trash($request));
        $router->post('/ui/new-subtitles/ask', fn(Request $request): Response => $controller->ask($request));
        $router->post('/ui/new-subtitles/check-speech', fn(Request $request): Response => $controller->checkSpeech($request));
        $router->get('/partials/new-subtitles/requests/{id}/compare', fn(Request $request): Response => $controller->compareSync($request));
        $router->get('/partials/new-subtitles/strip/{id}', fn(Request $request): Response => $controller->strip($request));
        $router->get('/partials/new-subtitles/rows', fn(Request $request): Response => $controller->rows($request));
        $router->post('/ui/new-subtitles/facts', fn(Request $request): Response => $controller->facts($request));
    }
}
