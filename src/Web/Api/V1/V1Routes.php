<?php

declare(strict_types=1);

namespace App\Web\Api\V1;

use App\Web\Api\V1\Controllers\JobOutputController;
use App\Web\Api\V1\Controllers\JobsController;
use App\Web\Api\V1\Controllers\SpecController;
use App\Web\Api\V1\Controllers\SystemController;
use App\Web\Api\V1\Controllers\TaskPresetsController;
use App\Web\Api\V1\Controllers\TasksController;
use App\Web\Api\V1\Controllers\TriggersController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Routing\Router;

/**
 * Every route of the public API. `api/openapi.yaml` describes each one, and
 * `OpenApiRouteInventoryTest` fails when a route and the description disagree.
 */
final class V1Routes
{
    public static function register(
        Router $router,
        SpecController $specController,
        SystemController $systemController,
        TasksController $tasksController,
        JobsController $jobsController,
        TriggersController $triggersController,
        JobOutputController $jobOutputController,
        TaskPresetsController $taskPresetsController,
    ): void {
        $router->get('/api/v1/openapi.json', fn(Request $r): Response => $specController->openapi($r));
        $router->get('/api/v1/system/status', fn(Request $r): Response => $systemController->status($r));
        $router->get('/api/v1/system/health', fn(Request $r): Response => $systemController->health($r));
        $router->get('/api/v1/system/summary', fn(Request $r): Response => $systemController->summary($r));

        $router->get('/api/v1/tasks', fn(Request $r): Response => $tasksController->list($r));
        $router->get('/api/v1/tasks/{key}', fn(Request $r): Response => $tasksController->get($r));

        $router->get('/api/v1/jobs', fn(Request $r): Response => $jobsController->list($r));
        $router->post('/api/v1/jobs', fn(Request $r): Response => $jobsController->launch($r));
        $router->get('/api/v1/jobs/{id}', fn(Request $r): Response => $jobsController->get($r));
        $router->get('/api/v1/jobs/{id}/files', fn(Request $r): Response => $jobOutputController->files($r));
        $router->get('/api/v1/jobs/{id}/log', fn(Request $r): Response => $jobOutputController->log($r));
        $router->post('/api/v1/jobs/{id}/cancel', fn(Request $r): Response => $jobsController->cancel($r));
        $router->post('/api/v1/jobs/{id}/retry', fn(Request $r): Response => $jobsController->retry($r));

        $router->get('/api/v1/task-presets', fn(Request $r): Response => $taskPresetsController->list($r));
        $router->post('/api/v1/task-presets', fn(Request $r): Response => $taskPresetsController->create($r));
        $router->get('/api/v1/task-presets/{uid}', fn(Request $r): Response => $taskPresetsController->get($r));
        $router->patch('/api/v1/task-presets/{uid}', fn(Request $r): Response => $taskPresetsController->update($r));
        $router->delete('/api/v1/task-presets/{uid}', fn(Request $r): Response => $taskPresetsController->delete($r));

        $router->get('/api/v1/triggers', fn(Request $r): Response => $triggersController->list($r));
        $router->post('/api/v1/triggers', fn(Request $r): Response => $triggersController->create($r));
        $router->get('/api/v1/triggers/{uid}', fn(Request $r): Response => $triggersController->get($r));
        $router->patch('/api/v1/triggers/{uid}', fn(Request $r): Response => $triggersController->update($r));
        $router->delete('/api/v1/triggers/{uid}', fn(Request $r): Response => $triggersController->delete($r));
    }
}
