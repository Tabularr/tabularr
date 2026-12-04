<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\HelpController;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * The Help page, the help pages, their shots and the help panel's fragments. A page's path
 * after `/help` and `/ui/help` is the website's.
 *
 * The router answers with the first route that matches, and a shot's address also fits the
 * page pattern, so the shot route comes first. A group's own page has the group's path, so the
 * two-part address follows the topic route, whose address it also fits.
 */
final class HelpRoutes
{
    public static function register(Router $router, HelpController $helpController): void
    {
        $router->get('/help', fn(Request $r): Response => $helpController->home($r));
        $router->get('/help/pages', fn(Request $r): Response => $helpController->pages($r));
        $router->get('/help/shots/{theme}/{file}', fn(Request $r): Response => $helpController->shot($r));
        $router->get('/help/{section}/{group}/{page}', fn(Request $r): Response => $helpController->page($r));
        $router->get('/help/{section}/{group}', fn(Request $r): Response => $helpController->page($r));
        $router->get('/ui/help', fn(Request $r): Response => $helpController->panelIndex($r));
        $router->get('/ui/help/topic/{topic}', fn(Request $r): Response => $helpController->panelTopic($r));
        $router->get('/ui/help/{section}/{group}/{page}', fn(Request $r): Response => $helpController->panelPage($r));
        $router->get('/ui/help/{section}/{group}', fn(Request $r): Response => $helpController->panelPage($r));
    }
}
