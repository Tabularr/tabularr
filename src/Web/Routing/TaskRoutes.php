<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\FileMediaInfoController;
use App\Web\Controllers\FileServeController;
use App\Web\Controllers\MatcherCalibrationController;
use App\Web\Controllers\MediaTitleFolderChoicesController;
use App\Web\Controllers\TaskPartialsController;
use App\Web\Controllers\TaskPinsController;
use App\Web\Controllers\TasksController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\Files\CurrentFile;

final class TaskRoutes
{
    public static function register(
        Router $router,
        TasksController $tasksController,
        TaskPartialsController $taskPartialsController,
        FileServeController $serveController,
        FileMediaInfoController $mediainfoController,
        \App\Web\Controllers\StagedFilesController $stagedFilesController,
        \App\Web\Controllers\StagedFilesPageController $stagedFilesPageController,
        TaskPinsController $taskPinsController,
        MediaTitleFolderChoicesController $mediaTitleFolderChoicesController,
        MatcherCalibrationController $matcherCalibrationController,
        CurrentFile $current,
    ): void {
        // The Task Dashboard.
        $router->get('/tasks', fn(Request $request): Response => $tasksController->dashboard($request));

        // Task API endpoints. A run started on files a page names runs on the file that took the
        // place of one a run replaced.
        $launched = static fn(Request $request): Request => $current->named($current->posted($request, 'media_file_ids'), 'media_file_id');
        $router->post('/tasks/launch', fn(Request $request): Response => $tasksController->launch($launched($request)));
        $router->post('/ui/tasks/launch', fn(Request $request): Response => $tasksController->launch($launched($request)));
        $router->get('/ui/tasks', fn(Request $request): Response => $tasksController->list($request));
        $router->get('/ui/tasks/active-cards', fn(Request $request): Response => $taskPartialsController->activeCards($request));
        $router->get('/ui/tasks/scan-state', fn(Request $request): Response => $taskPartialsController->scanState($request));
        $router->getWithPostedQuery('/ui/tasks/target-notices', fn(Request $request): Response => $taskPartialsController->targetNotices($request), '/ui/tasks/target-notices');
        $router->get('/ui/tasks/{id}/log-tail', fn(Request $request): Response => $taskPartialsController->taskLogTail($request));
        $router->get('/ui/tasks/{id}/paths', fn(Request $request): Response => $tasksController->paths($request));
        $router->get('/ui/tasks/{id}', fn(Request $request): Response => $tasksController->getOne($request));
        $router->get('/ui/tasks/{id}/export', fn(Request $request): Response => $tasksController->exportDownload($request));
        $router->post('/ui/tasks/{id}/folder-totals', fn(Request $request): Response => $tasksController->folderTotals($request));
        $router->post('/ui/tasks/{id}/cancel', fn(Request $request): Response => $tasksController->cancel($request));
        $router->post('/ui/tasks/{id}/retry', fn(Request $request): Response => $tasksController->retry($request));
        $router->post('/ui/tasks/{id}/run-for-real', fn(Request $request): Response => $tasksController->runForReal($request));
        $router->post('/ui/tasks/{id}/found-files', fn(Request $request): Response => $tasksController->chooseFoundFile($request));
        $router->get('/ui/tasks/{id}/edit-options', fn(Request $request): Response => $tasksController->editOptions($request));
        $router->post('/ui/tasks/{id}/edit-options', fn(Request $request): Response => $tasksController->runEditedOptions($request));
        $router->get('/partials/task-picker-modal', fn(): Response => $tasksController->pickerModalPartial());
        $router->post('/ui/tasks/{id}/undo-rename', fn(Request $request): Response => $tasksController->undoRename($request));
        $router->post('/ui/tasks/{id}/allow-again', fn(Request $request): Response => $stagedFilesController->allowAgain($request));

        // Staged Files: Accept enqueues the install, Reject deletes the output.
        $router->post('/ui/staged/accept', fn(Request $request): Response => $stagedFilesController->accept($request));
        $router->post('/ui/staged/reject', fn(Request $request): Response => $stagedFilesController->reject($request));
        $router->getWithPostedQuery('/ui/staged/rerun-options', fn(Request $request): Response => $stagedFilesController->rerunOptions($request), '/ui/staged/rerun-options');
        $router->post('/ui/staged/rerun', fn(Request $request): Response => $stagedFilesController->rerun($request));
        $router->get('/ui/timeline/staged/{id}', fn(Request $request): Response => $stagedFilesController->stagedTimeline($request));
        $router->post('/ui/timeline/staged/{id}', fn(Request $request): Response => $stagedFilesController->applyStagedTimeline($request));
        $router->get('/ui/timeline/offered', fn(Request $request): Response => $stagedFilesController->timelineOffered($request));
        $router->get('/ui/items/staged/{id}', fn(Request $request): Response => $stagedFilesController->stagedItems($request));
        $router->post('/ui/items/staged/{id}', fn(Request $request): Response => $stagedFilesController->applyStagedItems($request));
        $router->get('/ui/timeline/skipped', fn(Request $request): Response => $stagedFilesController->skippedTimeline($request));
        $router->post('/ui/timeline/skipped', fn(Request $request): Response => $stagedFilesController->applySkippedTimeline($request));
        $router->get('/ui/timeline/keyframes', fn(Request $request): Response => $stagedFilesController->timelineKeyframes($request));
        $router->getWithPostedQuery('/ui/staged/rejections', fn(Request $request): Response => $stagedFilesController->rejectionCount($request), '/ui/staged/rejections');
        $router->get('/staged', fn(Request $request): Response => $stagedFilesPageController->page($request));
        $router->get('/partials/staged', fn(Request $request): Response => $stagedFilesPageController->content($request));
        $router->get('/partials/staged/{id}/changes', fn(Request $request): Response => $stagedFilesPageController->changes($request));
        $router->get('/ui/staged/{id}/outputs/{index}/serve', fn(Request $request): Response => $serveController->serveStagedOutput($request));
        $router->get('/ui/staged/{id}/outputs/{index}/mediainfo', fn(Request $request): Response => $mediainfoController->stagedOutputMediaInfo($request));
        $router->post('/ui/tasks/bulk-status', fn(Request $request): Response => $tasksController->bulkSetStatus($request));
        $router->post('/ui/tasks/bulk-delete', fn(Request $request): Response => $tasksController->bulkDelete($request));
        $router->post('/ui/tasks/bulk-review', fn(Request $request): Response => $tasksController->bulkReview($request));

        $router->get('/ui/tasks/presets', fn(Request $request): Response => $tasksController->listPresets($request));
        $router->post('/ui/tasks/presets/create', fn(Request $request): Response => $tasksController->createPreset($request));
        $router->post('/ui/tasks/presets/rename', fn(Request $request): Response => $tasksController->renamePreset($request));
        $router->post('/ui/tasks/presets/duplicate', fn(Request $request): Response => $tasksController->duplicatePreset($request));
        $router->post('/ui/tasks/presets/save', fn(Request $request): Response => $tasksController->savePreset($request));
        $router->post('/ui/tasks/presets/delete', fn(Request $request): Response => $tasksController->deletePreset($request));
        $router->get('/ui/tasks/presets/export', fn(Request $request): Response => $tasksController->exportPreset($request));

        // The tasks pinned in the Run Task modal.
        $router->get('/ui/task-pins', fn(Request $request): Response => $taskPinsController->list($request));
        $router->post('/ui/task-pins/pin', fn(Request $request): Response => $taskPinsController->pin($request));
        $router->post('/ui/task-pins/unpin', fn(Request $request): Response => $taskPinsController->unpin($request));
        $router->post('/ui/task-pins/reorder', fn(Request $request): Response => $taskPinsController->reorder($request));
        $router->post('/ui/task-pins/sort-alphabetically', fn(Request $request): Response => $taskPinsController->sortAlphabetically($request));

        // A Find Renamed Title Folders's Keep Names and Stop Keeping, for the rows a user picks.
        $router->post('/ui/title-folder-choices/keep', fn(Request $request): Response => $mediaTitleFolderChoicesController->keep($request));
        $router->post('/ui/title-folder-choices/forget', fn(Request $request): Response => $mediaTitleFolderChoicesController->forget($request));
        // The developer-only Matcher Calibration results and its rescore. Both answer 404
        // unless development_mode is on.
        $router->get('/settings/developer/matcher-calibration', fn(Request $request): Response => $matcherCalibrationController->page($request));
        $router->post('/ui/developer/matcher-calibration/{id}/rescore', fn(Request $request): Response => $matcherCalibrationController->rescore($request));
    }
}
