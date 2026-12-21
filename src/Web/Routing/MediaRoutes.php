<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\FolderEventsController;
use App\Web\Controllers\LibraryMaintenanceController;
use App\Web\Controllers\MediaDetailController;
use App\Web\Controllers\MediaTableController;
use App\Web\Controllers\MediaTablePresetController;
use App\Web\Controllers\MediaTreeController;
use App\Web\Controllers\OnlinePresetController;
use App\Web\Controllers\PresetBrowserController;
use App\Web\Controllers\PresetFlowController;
use App\Web\Controllers\SelectionTrashController;
use App\Web\Controllers\StyleRangeController;
use App\Web\Controllers\TitleHistoryController;
use App\Web\Controllers\ValueCatalogController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\Files\CurrentFile;
use App\Web\Setup\NewInstallLanding;

final class MediaRoutes
{
    public static function register(
        Router $router,
        MediaTableController $controller,
        MediaDetailController $mediaDetailController,
        MediaTreeController $mediaTreeController,
        MediaTablePresetController $presetController,
        LibraryMaintenanceController $libraryMaintenanceController,
        SelectionTrashController $selectionTrashController,
        ValueCatalogController $valueCatalogController,
        StyleRangeController $styleRangeController,
        FolderEventsController $folderEventsController,
        TitleHistoryController $titleHistoryController,
        OnlinePresetController $onlinePresetController,
        PresetBrowserController $presetBrowserController,
        PresetFlowController $presetFlowController,
        NewInstallLanding $newInstallLanding,
        CurrentFile $current,
    ): void {
        // A new install's home page is Setup's Welcome, and /media always opens the table.
        $router->get('/', fn(Request $request): Response => $newInstallLanding->redirect($request) ?? $controller->index($request));
        $router->get('/media', fn(Request $request): Response => $controller->index($request));
        $router->get('/media/table', fn(Request $request): Response => $controller->index($request));
        // The name segment is for people reading the link, and the route reads the id alone.
        foreach (['/media/title/{id}', '/media/title/{id}/{name}'] as $titlePage) {
            $router->get($titlePage, fn(Request $request): Response => $controller->titlePage($request));
        }
        $router->get('/ui/media/tree/rows', fn(Request $request): Response => $mediaTreeController->treeRows($request));
        $router->get('/ui/media/tree/expand', fn(Request $request): Response => $mediaTreeController->treeExpand($request));
        $router->get('/media/search', fn(Request $request): Response => $controller->searchSuggestions($request));
        $router->get('/media/{id}/detail', fn(Request $request): Response => $mediaDetailController->titleDetailFromMediaFileId($request));
        $router->get('/partials/history/file/{id}', fn(Request $request): Response => $mediaDetailController->fileHistory($request));
        $router->get('/partials/history/file/{id}/tasks', fn(Request $request): Response => $mediaDetailController->fileHistoryTasks($request));
        $router->get('/partials/history/folder', fn(Request $request): Response => $mediaDetailController->folderHistory($request));
        $router->get('/partials/history/folder/events', fn(Request $request): Response => $folderEventsController->events($request));
        $router->get('/partials/history/folder/events/files', fn(Request $request): Response => $folderEventsController->files($request));
        $router->get('/partials/history/title', fn(Request $request): Response => $titleHistoryController->titleAt($request));
        $router->get('/partials/history/title/{id}', fn(Request $request): Response => $titleHistoryController->title($request));
        $router->post('/ui/title/{id}/split-apart', fn(Request $request): Response => $titleHistoryController->splitApart($request));
        $router->post('/ui/title/{id}/merge-again', fn(Request $request): Response => $titleHistoryController->mergeAgain($request));
        $router->post('/ui/media/scan-path', fn(Request $request): Response => $libraryMaintenanceController->scanPath($request));
        $router->post('/ui/media/ask-connections-to-rescan', fn(Request $request): Response => $libraryMaintenanceController->askConnectionsToRescan($request));
        $router->post('/ui/media/remembered-state', fn(Request $request): Response => $controller->rememberedState($request));
        $router->post('/ui/media/table-sort', fn(Request $request): Response => $controller->prepareTableSort($request));
        $router->post('/ui/media/table-sort/end', fn(Request $request): Response => $controller->endTableSort($request));
        $router->post('/ui/media/folder-values', fn(Request $request): Response => $controller->folderValues($request));
        $router->post('/ui/media/search-types', fn(Request $request): Response => $controller->rememberSearchTypes($request));
        $router->get('/title/{id}/detail', fn(Request $request): Response => $mediaDetailController->titleDetailFromTitleId($request));
        $router->get('/partials/title/{id}/details', fn(Request $request): Response => $mediaDetailController->titleDetailsPanel($request));
        $router->get('/partials/title/{id}/cast', fn(Request $request): Response => $mediaDetailController->titleCastPanel($request));
        $router->get('/partials/title/{id}/peek', fn(Request $request): Response => $mediaDetailController->titlePeekCard($request));
        $router->get('/partials/title/{id}/files', fn(Request $request): Response => $mediaDetailController->titleFilesPanel($request));
        $router->get('/partials/title/{id}/tag-groups', fn(Request $request): Response => $mediaDetailController->titleTagGroupsPanel($request));
        $router->get('/ui/title-by-path', fn(Request $request): Response => $mediaDetailController->titleByPath($request));
        $router->get('/partials/style-deco-preview', fn(Request $request): Response => $controller->styleDecoPreview($request));

        $router->get('/ui/media', fn(Request $request): Response => $controller->api($request));
        $router->get('/ui/media/task-definitions', fn(Request $request): Response => $controller->taskDefinitions($request));
        $router->get('/ui/media/ids', fn(Request $request): Response => $controller->allIds($request));
        $router->get('/ui/media/ids-in-range', fn(Request $request): Response => $controller->idsInRange($request));
        $router->post('/ui/media/selection/summary', fn(Request $request): Response => $controller->selectionSummary($request));
        $router->post('/ui/media/selection/task-files', fn(Request $request): Response => $controller->selectionTaskFiles($request));
        // The Delete dialog deletes the file that took the place of one a run replaced.
        $router->getWithPostedQuery('/partials/ctx-dialog/trash', fn(Request $request): Response => $selectionTrashController->dialog($current->selected($request, 'files')), '/partials/ctx-dialog/trash/open');
        $router->post('/partials/ctx-dialog/trash', fn(Request $request): Response => $selectionTrashController->submit($current->posted($request, 'files')));
        $router->post('/ui/media/selection/paths', fn(Request $request): Response => $controller->selectionPaths($request));
        $router->post('/ui/media/copy-values', fn(Request $request): Response => $mediaDetailController->copyValues($request));
        $router->post('/partials/media-selection/files', fn(Request $request): Response => $mediaDetailController->selectionFilesPanel($request));
        $router->get('/ui/media/table', fn(Request $request): Response => $controller->api($request));
        $router->get('/ui/media/rows', fn(Request $request): Response => $controller->rows($request));
        $router->get('/ui/media/folders', fn(Request $request): Response => $controller->folderOutline($request));
        $router->get('/ui/media/rows/{id}', fn(Request $request): Response => $controller->gridRow($request));
        $router->post('/ui/media/rows/selection', fn(Request $request): Response => $controller->selectionRows($request));
        $router->post('/ui/media/title-folders', fn(Request $request): Response => $controller->titleFolders($request));
        $router->post('/ui/media/disk-check', fn(Request $request): Response => $controller->diskCheck($request));
        $router->get('/ui/media/search', fn(Request $request): Response => $controller->searchSuggestions($request));
        $router->get('/ui/media/{id}/detail', fn(Request $request): Response => $mediaDetailController->titleDetailFromMediaFileId($request));
        $router->get('/ui/media/{id}/file-history', fn(Request $request): Response => $mediaDetailController->fileHistoryJson($request));
        $router->get('/ui/media/folder-history', fn(Request $request): Response => $mediaDetailController->folderHistoryJson($request));
        $router->post('/ui/media/column-presets/save', fn(Request $request): Response => $presetController->saveColumnPreset($request));
        $router->post('/ui/media/column-presets/duplicate', fn(Request $request): Response => $presetController->duplicateColumnPreset($request));
        $router->post('/ui/media/column-presets/delete', fn(Request $request): Response => $presetController->deleteColumnPreset($request));
        $router->post('/ui/media/column-presets/hidden', fn(Request $request): Response => $presetController->setColumnPresetHidden($request));
        $router->post('/ui/media/column-presets/export', fn(Request $request): Response => $presetController->exportColumnPreset($request));
        $router->post('/ui/media/filter-presets/save', fn(Request $request): Response => $presetController->saveFilterPreset($request));
        $router->post('/ui/media/filter-presets/duplicate', fn(Request $request): Response => $presetController->duplicateFilterPreset($request));
        $router->post('/ui/media/filter-presets/delete', fn(Request $request): Response => $presetController->deleteFilterPreset($request));
        $router->post('/ui/media/filter-presets/hidden', fn(Request $request): Response => $presetController->setFilterPresetHidden($request));
        $router->post('/ui/media/filter-presets/export', fn(Request $request): Response => $presetController->exportFilterPreset($request));
        $router->post('/ui/media/style-presets/save', fn(Request $request): Response => $presetController->saveStylePreset($request));
        $router->post('/ui/media/style-presets/duplicate', fn(Request $request): Response => $presetController->duplicateStylePreset($request));
        $router->post('/ui/media/style-presets/delete', fn(Request $request): Response => $presetController->deleteStylePreset($request));
        $router->post('/ui/media/style-presets/hidden', fn(Request $request): Response => $presetController->setStylePresetHidden($request));
        $router->post('/ui/media/style-presets/export', fn(Request $request): Response => $presetController->exportStylePreset($request));
        $router->post('/ui/media/rename-presets/save', fn(Request $request): Response => $presetController->saveRenamePreset($request));
        $router->post('/ui/media/rename-presets/delete', fn(Request $request): Response => $presetController->deleteRenamePreset($request));
        $router->post('/ui/media/presets/check', fn(Request $request): Response => $presetController->checkImportedPreset($request));
        $router->post('/ui/media/presets/share', fn(Request $request): Response => $presetFlowController->checkSharedPreset($request));
        $router->post('/ui/media/presets/online/list', fn(Request $request): Response => $onlinePresetController->list($request));
        $router->post('/ui/media/presets/online/preview', fn(Request $request): Response => $onlinePresetController->preview($request));
        $router->post('/ui/media/presets/online/saved', fn(Request $request): Response => $onlinePresetController->saved($request));
        $router->get('/ui/media/presets/browse', fn(Request $request): Response => $presetBrowserController->included($request));
        $router->post('/ui/media/presets/browse/details', fn(Request $request): Response => $presetBrowserController->details($request));
        $router->post('/ui/media/presets/browse/yours', fn(Request $request): Response => $presetBrowserController->yours($request));
        $router->post('/ui/media/presets/browse/yours/drop', fn(Request $request): Response => $presetBrowserController->dropYours($request));
        $router->post('/ui/media/presets/online/link', fn(Request $request): Response => $onlinePresetController->link($request));
        $router->post('/ui/media/presets/online/newer', fn(Request $request): Response => $onlinePresetController->newer($request));
        $router->post('/ui/media/presets/online/update', fn(Request $request): Response => $onlinePresetController->update($request));
        $router->post('/ui/media/presets/online/collection', fn(Request $request): Response => $onlinePresetController->collection($request));
        $router->get('/presets/import/{id}', fn(Request $request): Response => $onlinePresetController->received($request));
        $router->get('/presets/import/collection/{id}', fn(Request $request): Response => $onlinePresetController->receivedCollection($request));
        $router->post('/ui/media/presets/collection-check', fn(Request $request): Response => $presetFlowController->checkCollectionFile($request));
        $router->get('/ui/media/presets/templates', fn(Request $request): Response => $presetController->listPresetTemplates($request));
        $router->get('/ui/value-catalogs', fn(Request $request): Response => $valueCatalogController->catalogs($request));
        $router->get('/ui/media/style-range', fn(Request $request): Response => $styleRangeController->suggest($request));
        $router->get('/ui/media/filter/distinct-values', fn(Request $request): Response => $controller->filterDistinctValues($request));
        $router->get('/ui/media/condition-catalog', fn(Request $request): Response => $controller->conditionCatalog($request));
        $router->get('/ui/media/column-catalog', fn(Request $request): Response => $controller->columnCatalog($request));
        $router->get('/ui/media/field-population', fn(Request $request): Response => $controller->fieldPopulation($request));
    }
}
