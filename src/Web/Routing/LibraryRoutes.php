<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\ConnectionAutofillController;
use App\Web\Controllers\ConnectionDataController;
use App\Web\Controllers\ConnectionsController;
use App\Web\Controllers\LibraryController;
use App\Web\Controllers\LibraryMaintenanceController;
use App\Web\Controllers\LibraryPathMetadataController;
use App\Web\Controllers\MediaLocationController;
use App\Web\Controllers\NoticeController;
use App\Web\Controllers\WorkFolderController;
use App\Web\Http\Request;
use App\Web\Http\Response;

final class LibraryRoutes
{
    public static function register(
        Router $router,
        LibraryController $libraryController,
        ConnectionsController $connectionsController,
        LibraryMaintenanceController $libraryMaintenanceController,
        WorkFolderController $workFolderController,
        NoticeController $noticeController,
        MediaLocationController $mediaLocationController,
        ConnectionAutofillController $connectionAutofillController,
        ConnectionDataController $connectionDataController,
        LibraryPathMetadataController $libraryPathMetadataController,
    ): void {
        $router->get('/settings/libraries', fn(Request $request): Response => $libraryController->index($request));
        $router->get('/settings/connections', fn(Request $request): Response => $connectionsController->connections($request));
        $router->get('/ui/libraries', fn(Request $request): Response => $libraryController->index($request));
        $router->post('/ui/libraries/verify-path', fn(Request $request): Response => $libraryController->verifyPath($request));
        $router->post('/ui/libraries/scan-all', fn(Request $request): Response => $libraryMaintenanceController->scanAll($request));
        $router->post('/ui/libraries/scan-library', fn(Request $request): Response => $libraryMaintenanceController->scanLibrary($request));
        $router->post('/ui/libraries/scan-folders', fn(Request $request): Response => $libraryMaintenanceController->scanFolders($request));
        $router->post('/ui/libraries/refresh-mediainfo', fn(Request $request): Response => $libraryMaintenanceController->refreshMediaInfo($request));
        $router->post('/ui/libraries/force-servarr', fn(Request $request): Response => $libraryMaintenanceController->forceServarr($request));
        $router->post('/ui/libraries/force-media-server/{type}', fn(Request $request): Response => $libraryMaintenanceController->forceMediaServer($request));
        $router->post('/ui/libraries/reread-names', fn(Request $request): Response => $libraryMaintenanceController->rereadNames($request));
        $router->post('/ui/libraries/purge', fn(Request $request): Response => $libraryMaintenanceController->purgeData($request));
        $router->post('/ui/libraries/purge-orphaned', fn(Request $request): Response => $libraryMaintenanceController->purgeOrphaned($request));
        $router->get('/ui/libraries/purge-orphaned/preview', fn(Request $request): Response => $libraryMaintenanceController->purgeOrphanedPreview());
        $router->post('/ui/libraries/purge-emptied-titles', fn(Request $request): Response => $libraryMaintenanceController->purgeTitlesEmptiedByMoves($request));
        $router->get('/ui/libraries/purge-emptied-titles/preview', fn(Request $request): Response => $libraryMaintenanceController->purgeTitlesEmptiedByMovesPreview());
        $router->post('/ui/libraries/purge-albums-without-media', fn(Request $request): Response => $libraryMaintenanceController->purgeAlbumsWithoutMedia($request));
        $router->get('/ui/libraries/purge-albums-without-media/preview', fn(Request $request): Response => $libraryMaintenanceController->albumsWithoutMediaPreview());
        $router->post('/settings/connections/upsert', fn(Request $request): Response => $connectionsController->upsertConnection($request));
        $router->post('/settings/connections/reveal-key', fn(Request $request): Response => $connectionsController->revealConnectionKey($request));
        $router->get('/settings/connections/details-rows', fn(Request $request): Response => $connectionsController->detailsRows($request));
        $router->get('/settings/connections/data', fn(Request $request): Response => $connectionDataController->data($request));
        $router->get('/settings/connections/list', fn(Request $request): Response => $connectionsController->list($request));
        $router->post('/settings/connections/clear-data', fn(Request $request): Response => $connectionDataController->clear($request));
        $router->post('/settings/connections/keep-data', fn(Request $request): Response => $connectionDataController->keep($request));
        $router->get('/settings/connections/earlier-servers', fn(Request $request): Response => $connectionDataController->earlierServers($request));
        $router->post('/settings/connections/forget-server', fn(Request $request): Response => $connectionDataController->forgetServer($request));
        $router->post('/settings/connections/delete', fn(Request $request): Response => $connectionsController->deleteConnection($request));
        $router->post('/settings/connections/test', fn(Request $request): Response => $connectionsController->testConnection($request));
        $router->post('/settings/connections/rescan', fn(Request $request): Response => $connectionsController->rescanConnection($request));
        $router->post('/settings/connections/validate-web-url', fn(Request $request): Response => $connectionsController->validateWebUrl($request));
        $router->post('/settings/connections/library-paths', fn(Request $request): Response => $connectionsController->libraryPaths($request));
        $router->post('/settings/connections/library-paths/add', fn(Request $request): Response => $connectionsController->addToLibraryPaths($request));
        $router->post('/settings/connections/detect', fn(Request $request): Response => $connectionAutofillController->detect($request));
        $router->post('/settings/connections/sign-in/start', fn(Request $request): Response => $connectionAutofillController->start($request));
        $router->post('/settings/connections/sign-in/finish', fn(Request $request): Response => $connectionAutofillController->finish($request));
        $router->post('/settings/connections/sign-in/password', fn(Request $request): Response => $connectionAutofillController->password($request));
        $router->post('/settings/connections/sign-in/cancel', fn(Request $request): Response => $connectionAutofillController->cancel($request));
        $router->get(ConnectionAutofillController::RETURN_PATH, fn(Request $request): Response => $connectionAutofillController->returned($request));
        $router->post('/settings/libraries/upsert', fn(Request $request): Response => $libraryController->upsertLibrary($request));
        $router->post('/settings/libraries/delete', fn(Request $request): Response => $libraryController->deleteLibrary($request));
        $router->post('/settings/libraries/validate-path', fn(Request $request): Response => $libraryController->validatePath($request));
        $router->post('/settings/libraries/media-server-folders', fn(Request $request): Response => $libraryController->mediaServerFolders($request));
        $router->post('/settings/libraries/path/title-folders', fn(Request $request): Response => $libraryController->titleFolders($request));
        $router->post('/settings/libraries/path/metadata', fn(Request $request): Response => $libraryPathMetadataController->panel($request));
        $router->post('/settings/libraries/path/metadata/changes', fn(Request $request): Response => $libraryPathMetadataController->changes($request));
        $router->post('/settings/libraries/path/metadata/summary', fn(Request $request): Response => $libraryPathMetadataController->summary($request));
        $router->post('/settings/libraries/reachability', fn(Request $request): Response => $libraryController->pathReachability($request));
        $router->post('/settings/libraries/path/upsert', fn(Request $request): Response => $libraryController->upsertPath($request));
        $router->post('/settings/libraries/path/delete', fn(Request $request): Response => $libraryController->deletePath($request));
        $router->post('/settings/libraries/path/move', fn(Request $request): Response => $libraryController->movePath($request));
        $router->get('/settings/libraries/work-folders', fn(Request $request): Response => Response::html($workFolderController->sectionHtml()));
        $router->post('/settings/libraries/work-folders/remove', fn(Request $request): Response => $workFolderController->remove($request));
        $router->post('/settings/libraries/media-location/preview', fn(Request $request): Response => $mediaLocationController->preview($request));
        $router->post('/settings/libraries/media-location/move', fn(Request $request): Response => $mediaLocationController->move($request));
        $router->post('/settings/libraries/media-location/files-left-behind', fn(Request $request): Response => $mediaLocationController->filesLeftBehind($request));
        $router->get('/libraries/first-scan-notice', fn(Request $request): Response => $noticeController->firstScanNotice($request));
        $router->get('/settings/libraries/owed-refreshes', fn(Request $request): Response => $noticeController->owedRefreshes($request));
        $router->get('/settings/libraries/mediainfo-waiting', fn(Request $request): Response => $noticeController->mediaInfoWaiting($request));
        $router->post('/notices/dismiss', fn(Request $request): Response => $noticeController->dismiss($request));
        $router->post('/notices/reset-help', fn(Request $request): Response => $noticeController->resetHelp($request));
        $router->get('/ui/work-folders/check', fn(Request $request): Response => $workFolderController->check($request));
    }
}
