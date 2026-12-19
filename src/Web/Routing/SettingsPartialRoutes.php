<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\ExclusionPreviewController;
use App\Web\Controllers\ExtensionGroupsController;
use App\Web\Controllers\NewSubtitlesSettingsController;
use App\Web\Controllers\OpeningRulesController;
use App\Web\Controllers\SettingsBackupController;
use App\Web\Controllers\WatchHistoryController;
use App\Web\Http\Request;
use App\Web\Http\Response;

final class SettingsPartialRoutes
{
    public static function register(
        Router $router,
        SettingsBackupController $settingsBackupController,
        ExtensionGroupsController $extensionGroupsController,
        OpeningRulesController $openingRulesController,
        ExclusionPreviewController $exclusionPreviewController,
        WatchHistoryController $watchHistoryController,
        NewSubtitlesSettingsController $newSubtitlesSettingsController,
    ): void {
        // Settings HTMX partials
        $router->post('/partials/settings/import', fn(Request $request): Response => $settingsBackupController->importPartial($request));
        $router->post('/partials/settings/backup-create', fn(Request $request): Response => $settingsBackupController->backupCreatePartial($request));
        $router->post('/partials/settings/backup-restore-latest', fn(Request $request): Response => $settingsBackupController->backupRestoreLatestPartial($request));
        $router->post('/partials/settings/support-export', fn(Request $request): Response => $settingsBackupController->supportExportPartial($request));
        $router->post('/partials/settings/support-logs-export', fn(Request $request): Response => $settingsBackupController->supportLogsExportPartial($request));
        $router->get('/partials/settings/support-exports/{kind}', fn(Request $request): Response => $settingsBackupController->supportExportFilesPartial($request));
        $router->get('/partials/settings/backup-list', fn(Request $request): Response => $settingsBackupController->backupListPartial($request));
        $router->get('/partials/settings/set-aside-files', fn(Request $request): Response => $settingsBackupController->setAsideFilesPartial($request));
        $router->post('/ui/settings/set-aside-files/delete', fn(Request $request): Response => $settingsBackupController->setAsideFileDeletePartial($request));
        $router->post('/partials/settings/library-list-export', fn(Request $request): Response => $settingsBackupController->libraryListExportPartial($request));
        $router->get('/partials/settings/library-lists', fn(Request $request): Response => $settingsBackupController->libraryListTablePartial($request));
        $router->get('/ui/settings/library-lists/{folder}/{file}', fn(Request $request): Response => $settingsBackupController->libraryListDownload($request));
        $router->get('/partials/settings/watch-history', fn(Request $request): Response => $watchHistoryController->table($request));
        $router->get('/partials/settings/watch-history/save', fn(Request $request): Response => $watchHistoryController->saveDialog($request));
        $router->get('/partials/settings/watch-history/accounts', fn(Request $request): Response => $watchHistoryController->accounts($request));
        $router->get('/partials/settings/watch-history/{name}/restore', fn(Request $request): Response => $watchHistoryController->restoreDialog($request));
        $router->get('/partials/settings/watch-history/{name}/preview', fn(Request $request): Response => $watchHistoryController->preview($request));
        $router->post('/ui/settings/watch-history/save', fn(Request $request): Response => $watchHistoryController->save($request));
        $router->post('/ui/settings/watch-history/{name}/restore', fn(Request $request): Response => $watchHistoryController->restore($request));
        $router->post('/ui/settings/watch-history/{name}/delete', fn(Request $request): Response => $watchHistoryController->delete($request));
        $router->get('/partials/settings/database-size', fn(Request $request): Response => $settingsBackupController->databaseSizePartial($request));
        $router->post('/partials/settings/restore-report/dismiss', fn(Request $request): Response => $settingsBackupController->restoreReportDismissPartial($request));
        $router->post('/partials/settings/backup-restore/{id}', fn(Request $request): Response => $settingsBackupController->backupRestorePartial($request));
        $router->post('/partials/settings/database-optimize', fn(Request $request): Response => $settingsBackupController->databaseOptimizePartial($request));

        $router->post('/ui/settings/scanning/exclusion-preview', fn(Request $request): Response => $exclusionPreviewController->preview($request));
        $router->post('/ui/settings/scanning/extension-group-preview', fn(Request $request): Response => $exclusionPreviewController->previewGroup($request));
        $router->post('/ui/settings/scanning/extension-group-removal-preview', fn(Request $request): Response => $exclusionPreviewController->previewGroupRemoval($request));
        $router->post('/ui/settings/scanning/new-subtitles/list-existing', fn(Request $request): Response => $newSubtitlesSettingsController->listExisting($request));

        // Extension Groups settings
        $router->get('/partials/settings/extension-groups', fn(Request $request): Response => $extensionGroupsController->extensionGroupsPartial($request));
        $router->get('/partials/settings/extension-groups/{name}/edit', fn(Request $request): Response => $extensionGroupsController->extensionGroupsEditRow($request));
        $router->post('/ui/settings/extension-groups', fn(Request $request): Response => $extensionGroupsController->extensionGroupsCreate($request));
        $router->put('/ui/settings/extension-groups/{name}', fn(Request $request): Response => $extensionGroupsController->extensionGroupsUpdate($request));
        $router->delete('/ui/settings/extension-groups/{name}', fn(Request $request): Response => $extensionGroupsController->extensionGroupsDelete($request));

        // Default Apps (opening rules)
        $router->get('/partials/settings/opening-rules', fn(Request $request): Response => $openingRulesController->openingRulesPartial($request));
        $router->get('/ui/opening-rules', fn(Request $request): Response => $openingRulesController->resolved($request));
        $router->post('/ui/settings/opening-rules', fn(Request $request): Response => $openingRulesController->create($request));
        $router->put('/ui/settings/opening-rules/{id}', fn(Request $request): Response => $openingRulesController->update($request));
        $router->delete('/ui/settings/opening-rules/{id}', fn(Request $request): Response => $openingRulesController->delete($request));
        $router->post('/ui/settings/opening-rules/reorder', fn(Request $request): Response => $openingRulesController->reorder($request));
    }
}
