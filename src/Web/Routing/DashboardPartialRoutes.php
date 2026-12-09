<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\LibraryStatsController;
use App\Web\Controllers\SystemMemoryController;
use App\Web\Controllers\TaskPartialsController;
use App\Web\Controllers\TopbarController;
use App\Web\Http\Request;
use App\Web\Http\Response;

final class DashboardPartialRoutes
{
    public static function register(
        Router $router,
        LibraryStatsController $libraryStatsController,
        SystemMemoryController $systemMemoryController,
        TaskPartialsController $taskPartialsController,
        TopbarController $topbarController,
    ): void {
        $router->get('/partials/library-panel', fn(Request $request): Response => $libraryStatsController->libraryPanel($request));
        $router->post('/partials/library-panel/compute', fn(Request $request): Response => $libraryStatsController->libraryPanelCompute($request));
        $router->get('/partials/library-stats/breakdown', fn(Request $request): Response => $libraryStatsController->libraryStatsBreakdown($request));

        $router->get('/partials/scan-activity', fn(Request $request): Response => $taskPartialsController->scanActivityPartial($request));
        $router->get('/partials/scan-button', fn(Request $request): Response => $taskPartialsController->scanButtonPartial($request));
        $router->get('/partials/topbar-alerts', fn(Request $request): Response => $topbarController->alerts($request));
        $router->get('/partials/topbar-task-count', fn(Request $request): Response => $taskPartialsController->topbarTaskCountPartial($request));
        $router->get('/partials/mem-widget-panel', fn(Request $request): Response => $systemMemoryController->memWidgetPanelPartial($request));
        $router->get('/partials/mem-summary', fn(Request $request): Response => $systemMemoryController->memSummaryPartial($request));
        $router->get('/partials/task-dashboard', fn(Request $request): Response => $taskPartialsController->taskDashboardPartial($request));
        $router->get('/partials/task-results-list', fn(Request $request): Response => $taskPartialsController->taskResultsListPartial($request));
        $router->get('/partials/task-paths/{id}', fn(Request $request): Response => $taskPartialsController->taskPathsPartial($request));

        // Task preset HTMX partials
        $router->get('/partials/task-picker-preset-bar', fn(Request $request): Response => $taskPartialsController->pickerPresetBarPartial($request));
        $router->get('/partials/task-log/{id}', fn(Request $request): Response => $taskPartialsController->taskLogPartial($request));
        $router->get('/partials/task-file-card/{id}', fn(Request $request): Response => $taskPartialsController->taskFileCardPartial($request));

        // Task monitor partials
        $router->get('/partials/task-monitor/{id}', fn(Request $request): Response => $taskPartialsController->taskMonitorPartial($request));
        $router->get('/partials/task-monitor/{id}/files', fn(Request $request): Response => $taskPartialsController->taskMonitorFilesPartial($request));
        $router->get('/partials/task-monitor/{jobId}/row/{mediaFileId}', fn(Request $request): Response => $taskPartialsController->taskMonitorRowPartial($request));
    }
}
