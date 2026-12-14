<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\PlexmatchController;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * The Order tab's block about a series' `.plexmatch`, the buttons of an Episode Matching card's
 * panels that queue a task for one series, Rename in Sonarr's dialog, and the live notices of a
 * task's options.
 */
final class PlexmatchRoutes
{
    public static function register(Router $router, PlexmatchController $controller): void
    {
        $router->get('/partials/title/{id}/plexmatch', fn(Request $request): Response => $controller->block($request));
        $router->post('/ui/title/{id}/plexmatch/write', fn(Request $request): Response => $controller->write($request));
        $router->post('/ui/title/{id}/plexmatch/remove', fn(Request $request): Response => $controller->remove($request));
        $router->post('/ui/title/{id}/episode-panels/{action}', fn(Request $request): Response => $controller->queuePanelAction($request));
        $router->get('/partials/title/{id}/rename-in-sonarr', fn(Request $request): Response => $controller->renameInSonarr($request));
        $router->post('/ui/title/{id}/rename-in-sonarr', fn(Request $request): Response => $controller->startRenameInSonarr($request));
        $router->get('/partials/title/{id}/choose-and-rename', fn(Request $request): Response => $controller->chooseAndRename($request));
        $router->post('/partials/title/{id}/choose-and-rename', fn(Request $request): Response => $controller->chooseAndRename($request));
        $router->post('/ui/title/{id}/choose-and-rename', fn(Request $request): Response => $controller->startChooseAndRename($request));
        $router->get('/partials/tasks/live-notices', fn(Request $request): Response => $controller->liveNotices($request));
        $router->post('/ui/tasks/live-notices/nfo-schedule', fn(Request $request): Response => $controller->addNfoSchedule($request));
    }
}
