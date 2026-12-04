<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Core\Net\SecretPath;
use App\Web\Controllers\PlexProviderController;
use App\Web\Controllers\PlexProviderSettingsController;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * The address Plex asks, and the section of Settings, Metadata that gives it.
 *
 * The address is one route, because {@see Request} cuts the secret part and what follows it off the
 * path. A request the gate did not accept gets null, the answer of a path no route has.
 */
final class PlexProviderRoutes
{
    public static function register(Router $router, PlexProviderController $controller, PlexProviderSettingsController $settings): void
    {
        $router->get(SecretPath::PREFIX, static fn(Request $r): ?Response => $controller->answer($r));
        $router->post(SecretPath::PREFIX, static fn(Request $r): ?Response => $controller->answer($r));

        $router->post('/settings/connections/plex-provider/switch', static fn(Request $r): Response => $settings->switch($r));
        $router->post('/settings/connections/plex-provider/reveal', static fn(Request $r): Response => $settings->reveal($r));
        $router->post('/settings/connections/plex-provider/replace', static fn(Request $r): Response => $settings->replace($r));
        $router->post('/settings/connections/plex-provider/add', static fn(Request $r): Response => $settings->add($r));
        $router->get('/partials/settings/plex-provider/status', static fn(Request $r): Response => $settings->status($r));
        $router->get('/partials/settings/plex-provider/requests', static fn(Request $r): Response => $settings->requests($r));
        $router->get('/partials/settings/plex-provider/dialog', static fn(Request $r): Response => $settings->dialog($r));
        $router->get('/partials/settings/plex-provider/libraries', static fn(Request $r): Response => $settings->libraries($r));
    }
}
