<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\FileDialogController;
use App\Web\Controllers\FileMediaInfoController;
use App\Web\Controllers\FolderPickerController;
use App\Web\Controllers\ImportController;
use App\Web\Controllers\PathActionController;
use App\Web\Controllers\ReceivedSubtitleController;
use App\Web\Controllers\ReleaseInfoController;
use App\Web\Controllers\TitleActionController;
use App\Web\Controllers\UploadController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\Files\CurrentFile;

final class FileActionRoutes
{
    public static function register(
        Router $router,
        ImportController $importController,
        UploadController $uploadController,
        ReceivedSubtitleController $receivedSubtitleController,
        FileMediaInfoController $mediainfoController,
        FileDialogController $dialogController,
        FolderPickerController $folderPickerController,
        PathActionController $pathActionController,
        TitleActionController $titleActionController,
        \App\Web\Controllers\TrackEditorController $trackEditorController,
        \App\Web\Controllers\TrackPresetController $trackPresetController,
        ReleaseInfoController $releaseInfoController,
        CurrentFile $current,
    ): void {
        // Import, which brings files from outside the library in through the desktop
        // shell's drag-in.
        // Preview first so the confirm dialog can name what will happen; both go through the
        // same builder so they cannot disagree.
        $router->post('/ui/import/preview', fn(Request $request): Response => $importController->preview($request));
        $router->post('/ui/import', fn(Request $request): Response => $importController->launch($request));

        // Upload, which sends files from a browser into a library folder in verified
        // chunks. The launch queues the task that receives them. See UploadController.
        $router->get('/partials/ctx-dialog/upload', fn(Request $request): Response => $uploadController->dialogPartial($request));
        $router->post('/ui/upload/conflicts', fn(Request $request): Response => $uploadController->conflicts($request));
        $router->post('/ui/upload', fn(Request $request): Response => $uploadController->launch($request));
        $router->put('/ui/upload/{id}/{index}', fn(Request $request): Response => $uploadController->chunk($request));
        $router->post('/ui/upload/{id}/cancel', fn(Request $request): Response => $uploadController->cancel($request));

        $router->post('/ui/subtitles/received', fn(Request $request): Response => $receivedSubtitleController->receive($request));
        $router->put('/ui/subtitles/received/{id}', fn(Request $request): Response => $receivedSubtitleController->chunk($request));
        $router->post('/ui/subtitles/received/{id}/analyze', fn(Request $request): Response => $receivedSubtitleController->analyze($request));
        $router->delete('/ui/subtitles/received/{id}', fn(Request $request): Response => $receivedSubtitleController->discard($request));
        $router->post('/ui/subtitles/received/discard', fn(Request $request): Response => $receivedSubtitleController->discardSelected($request));

        // The ctx-dialog HTMX partials for move, copy and rename, over files, a folder or
        // a mix of both. Each dialog that takes a selection also opens from a POST to its
        // `/open` address, which carries a selection too long for an address in its body. A
        // dialog and what it starts act on the file that took the place of one a run replaced.
        $router->getWithPostedQuery('/partials/ctx-dialog/move', fn(Request $request): Response => $pathActionController->moveDialogPartial($current->selected($request)), '/partials/ctx-dialog/move/open');
        $router->post('/partials/ctx-dialog/move', fn(Request $request): Response => $pathActionController->moveDialogPost($current->posted($request)));
        $router->getWithPostedQuery('/partials/ctx-dialog/copy', fn(Request $request): Response => $pathActionController->copyDialogPartial($current->selected($request)), '/partials/ctx-dialog/copy/open');
        $router->post('/partials/ctx-dialog/copy', fn(Request $request): Response => $pathActionController->copyDialogPost($current->posted($request)));
        $router->post('/partials/ctx-dialog/path-operation/fitted-name', fn(Request $request): Response => $pathActionController->fittedDestinationName($request));
        $router->get('/partials/ctx-dialog/rename', fn(Request $request): Response => $pathActionController->renameDialogPartial($current->named($request)));
        $router->post('/partials/ctx-dialog/rename', fn(Request $request): Response => $pathActionController->renameDialogPost($current->named($request)));
        // Edit Title from the detail panel's kebab menu. Move Title, Delete Title and Run Task
        // on Title reuse the selection dialogs and the task picker.
        $router->get('/partials/title/{id}/edit', fn(Request $request): Response => $titleActionController->editDialogPartial($request));
        $router->post('/ui/title/{id}/edit', fn(Request $request): Response => $titleActionController->editDialogPost($request));

        // The ctx-dialog HTMX partials for bulk rename, which the rule engine drives and
        // which is separate from the plain rename above.
        $router->getWithPostedQuery('/partials/ctx-dialog/bulk-rename', fn(Request $request): Response => $dialogController->bulkRenameDialogPartial($current->selected($request)), '/partials/ctx-dialog/bulk-rename/open');
        $router->post('/partials/ctx-dialog/bulk-rename', fn(Request $request): Response => $dialogController->bulkRenameDialogPost($current->posted($current->posted($request), 'ordered_file_ids')));
        $router->get('/partials/ctx-dialog/bulk-rename/folder-count', fn(Request $request): Response => $dialogController->folderFileCount($request));
        $router->post('/partials/ctx-dialog/bulk-rename/fitted-names', fn(Request $request): Response => $dialogController->bulkRenameFittedNames($request));
        $router->post('/partials/ctx-dialog/bulk-rename/field-values', fn(Request $request): Response => $dialogController->bulkRenameFieldValues($request));

        // The ctx-dialog HTMX partial and JSON endpoints for Edit Tracks, which authors a
        // track-edit plan by hand.
        $router->getWithPostedQuery('/partials/ctx-dialog/edit-tracks', fn(Request $request): Response => $trackEditorController->editTracksDialogPartial($current->selected($request)), '/partials/ctx-dialog/edit-tracks/open');
        $router->post('/partials/ctx-dialog/edit-tracks/preview', fn(Request $request): Response => $trackEditorController->editTracksPreview($request));
        $router->post('/partials/ctx-dialog/edit-tracks/read-detailed', fn(Request $request): Response => $trackEditorController->readDetailed($request));
        $router->post('/partials/ctx-dialog/edit-tracks/analyze', fn(Request $request): Response => $trackEditorController->editTracksIssues($request, true));
        $router->post('/partials/ctx-dialog/edit-tracks/issues', fn(Request $request): Response => $trackEditorController->editTracksIssues($request));
        $router->post('/partials/ctx-dialog/edit-tracks/title-formats', fn(Request $request): Response => $trackEditorController->saveTitleFormat($request));
        $router->delete('/partials/ctx-dialog/edit-tracks/title-formats/{id}', fn(Request $request): Response => $trackEditorController->deleteTitleFormat($request));
        $router->post('/partials/ctx-dialog/edit-tracks', fn(Request $request): Response => $trackEditorController->editTracksLaunch($request));
        $router->get('/partials/ctx-dialog/edit-tracks/preset-builder', fn(Request $request): Response => $trackPresetController->builder($request));
        // Edit Tracks posts its file ids and hand edits, which can outgrow an address.
        $router->post('/partials/ctx-dialog/edit-tracks/preset-builder', fn(Request $request): Response => $trackPresetController->builder($request));
        $router->post('/partials/ctx-dialog/edit-tracks/preset-builder/form', fn(Request $request): Response => $trackPresetController->form($request));
        $router->get('/partials/ctx-dialog/edit-tracks/preset-builder/sample-files', fn(Request $request): Response => $trackPresetController->sampleFiles($request));
        $router->post('/partials/ctx-dialog/edit-tracks/preset-builder/recipe', fn(Request $request): Response => $trackPresetController->recipe($request));
        $router->post('/partials/ctx-dialog/edit-tracks/preset-builder/reopen', fn(Request $request): Response => $trackPresetController->reopen($request));
        $router->post('/partials/ctx-dialog/edit-tracks/preset-builder/import', fn(Request $request): Response => $trackPresetController->import($request));
        $router->get('/partials/ctx-dialog/edit-tracks/preset-builder/templates', fn(Request $request): Response => $trackPresetController->templates($request));
        $router->post('/partials/ctx-dialog/edit-tracks/preset-templates', fn(Request $request): Response => $trackPresetController->importTemplate($request));
        $router->post('/partials/ctx-dialog/edit-tracks/presets', fn(Request $request): Response => $trackPresetController->create($request));
        $router->post('/partials/ctx-dialog/edit-tracks/presets/{id}', fn(Request $request): Response => $trackPresetController->update($request));
        $router->post('/partials/ctx-dialog/edit-tracks/presets/{id}/rename', fn(Request $request): Response => $trackPresetController->rename($request));
        $router->delete('/partials/ctx-dialog/edit-tracks/presets/{id}', fn(Request $request): Response => $trackPresetController->delete($request));
        $router->post('/partials/ctx-dialog/edit-tracks/presets/{id}/duplicate', fn(Request $request): Response => $trackPresetController->duplicate($request));

        $router->getWithPostedQuery('/partials/ctx-dialog/release-info', fn(Request $request): Response => $releaseInfoController->dialogPartial($current->selected($request)), '/partials/ctx-dialog/release-info/open');
        $router->post('/partials/ctx-dialog/release-info', fn(Request $request): Response => $releaseInfoController->dialogPost($current->posted($request)));

        // Reusable folder-selection screen with server-owned filesystem scopes.
        $router->get('/partials/folder-picker', fn(Request $request): Response => $folderPickerController->shellPartial($request));
        $router->get('/partials/folder-picker/children', fn(Request $request): Response => $folderPickerController->childrenPartial($request));

        // CLI viewer HTMX partials for MediaInfo, mkvmerge, and FFprobe
        $router->get('/partials/cli-viewer/{mediaFileId}', fn(Request $request): Response => $mediainfoController->cliViewerPartial($current->routed($request)));

        // Internal XML viewer partial
        $router->get('/partials/internal-xml/{mediaFileId}', fn(Request $request): Response => $mediainfoController->internalXmlPartial($current->routed($request)));
    }
}
