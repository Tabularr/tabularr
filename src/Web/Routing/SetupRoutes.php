<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\SetupConnectionsController;
use App\Web\Controllers\SetupController;
use App\Web\Controllers\SetupFirstScanController;
use App\Web\Controllers\SetupLibrariesController;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * The guided setup's pages: `/setup` opens Summary and `/setup/{step}` one place of it. Each
 * step's own requests sit under `/setup/{step}/`.
 */
final class SetupRoutes
{
    public static function register(
        Router $router,
        SetupController $setupController,
        SetupConnectionsController $setupConnectionsController,
        SetupFirstScanController $setupFirstScanController,
        SetupLibrariesController $librariesController,
    ): void {
        $router->get('/setup', fn(Request $request): Response => $setupController->show($request));
        $router->get('/setup/live', fn(Request $request): Response => $setupController->live($request));
        $router->get('/setup/{step}', fn(Request $request): Response => $setupController->show($request));
        $router->post('/setup/connections/discover', fn(Request $request): Response => $setupConnectionsController->discover($request));
        $router->post('/setup/connections/save', fn(Request $request): Response => $setupConnectionsController->save($request));
        $router->post('/setup/connections/every-connection', fn(Request $request): Response => $setupConnectionsController->saveEveryConnection($request));
        $router->get('/setup/first-scan/estimate', fn(): Response => $setupFirstScanController->estimate());
        $router->get('/setup/first-scan/actions', fn(Request $request): Response => $setupFirstScanController->actions($request));
        $router->post('/setup/first-scan/start', fn(Request $request): Response => $setupFirstScanController->start($request));
        $router->get('/setup/libraries/suggestions', fn(Request $request): Response => $librariesController->suggestions($request));
        $router->post('/setup/libraries/folder', fn(Request $request): Response => $librariesController->folder($request));
        $router->post('/setup/libraries/create', fn(Request $request): Response => $librariesController->create($request));
        $router->post('/setup/safety/scan-requests', fn(Request $request): Response => $setupController->saveScanRequests($request));
        $router->post('/setup/features/save', fn(Request $request): Response => $setupController->saveFeatures($request));
        $router->post('/setup/automation/check', fn(Request $request): Response => $setupController->checkAutomation($request));
        $router->post('/setup/{step}/saved', fn(Request $request): Response => $setupController->markSaved($request));
        $router->post('/setup/automation/save', fn(Request $request): Response => $setupController->saveAutomation($request));
        $router->get('/setup/automation/webhooks', fn(Request $request): Response => $setupController->automationWebhooks($request));
        $router->get('/setup/automation/adds', fn(Request $request): Response => $setupController->automationAdds($request));
    }
}
