<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Http\Request;
use App\Web\Http\Response;

final class ArtworkAndHealthRoutes
{
    public static function register(
        Router $router,
        \App\Web\Controllers\MediaArtworkController $mediaArtworkController,
        \App\Web\Controllers\PersonPhotoController $personPhotoController,
        \App\Web\Controllers\IconProxyController $iconProxyController,
        \App\Web\Services\MigrationGate $migrationGate,
    ): void {
        // Source-agnostic artwork proxy keyed by canonical media_title_id.
        $router->get('/media/{id}/artwork', fn(Request $request): Response => $mediaArtworkController->proxy($request));
        $router->get('/people/{id}/photo', fn(Request $request): Response => $personPhotoController->proxy($request));

        // The icon catalogs, served from this origin so the policy names no third party.
        // App\Web\Services\IconProxyUrls owns both halves of every address here.
        $router->get('/ui/icons/iconify/{collection}/{name}', fn(Request $request): Response => $iconProxyController->iconify($request));
        $router->get('/ui/icons/selfhst/{name}', fn(Request $request): Response => $iconProxyController->selfhst($request));
        $router->get('/ui/icons/search', fn(Request $request): Response => $iconProxyController->search($request));

        // This is the uptime probe. It is public, named in PublicRouteRegistry, and thin
        // because of it. Returning `db_dir` here hands the server's filesystem layout to
        // any anonymous caller, and a liveness check says only that the app is up.
        //
        // The payload lives on MigrationGate because the gate also serves this path
        // itself while it is closed (the router is never reached then), and two
        // hand-rolled copies of a monitored shape is one copy too many.
        $router->get('/api/health', fn(Request $request): Response => $migrationGate->healthResponse());

        // Read by the gate page's poll. A file read, no database and no container
        // services beyond the state reader, which is the only reason it can answer while a
        // migration holds the writer lock.
        $router->get('/migration-status', fn(Request $r): Response => $migrationGate->statusResponse());
    }
}
