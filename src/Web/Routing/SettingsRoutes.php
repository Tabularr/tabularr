<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\LibraryStatsController;
use App\Web\Controllers\SettingsBackupController;
use App\Web\Controllers\SettingsController;
use App\Web\Controllers\SettingsDirectoryController;
use App\Web\Controllers\SettingsSaveController;
use App\Web\Controllers\SettingsStatusController;
use App\Web\Controllers\SettingsToolsController;
use App\Web\Controllers\TitleTagController;
use App\Web\Controllers\TitleTagEditorController;
use App\Web\Controllers\TitleTagPageController;
use App\Web\Controllers\TitleTagSyncController;
use App\Web\Controllers\VersionTagSettingsController;
use App\Web\Http\Request;
use App\Web\Http\Response;

final class SettingsRoutes
{
    public static function register(
        Router $router,
        LibraryStatsController $libraryStatsController,
        SettingsController $settingsController,
        SettingsSaveController $settingsSaveController,
        SettingsToolsController $settingsToolsController,
        SettingsDirectoryController $settingsDirectoryController,
        SettingsStatusController $settingsStatusController,
        VersionTagSettingsController $versionTagSettingsController,
        SettingsBackupController $settingsBackupController,
        \App\Web\Controllers\ConnectionPathMappingController $pathMappingController,
        \App\Web\Controllers\ScheduleController $scheduleController,
        \App\Web\Controllers\TaskPresetPageController $taskPresetPageController,
        \App\Web\Controllers\TriggerController $triggerController,
        \App\Web\Controllers\SettingsSearchController $settingsSearchController,
        \App\Web\Controllers\SettingsKeyboardController $settingsKeyboardController,
        TitleTagController $titleTagController,
        TitleTagPageController $titleTagPageController,
        TitleTagSyncController $titleTagSyncController,
        TitleTagEditorController $titleTagEditorController,
        \App\Web\Controllers\MetadataSettingsController $metadataSettingsController,
        \App\Web\Controllers\TitleTagStarterController $titleTagStarterController,
        \App\Web\Controllers\TitleTagSetController $titleTagSetController,
    ): void {
        $router->get('/settings', static fn(Request $request): Response => Response::redirect('/settings/general', 302));
        // The global settings search. It reads and never writes, so it is a GET with no
        // token, and it answers with the popover's result list alone.
        $router->get('/settings/search', fn(Request $request): Response => $settingsSearchController->search($request));
        $router->get('/settings/tags', fn(Request $request): Response => $titleTagPageController->index($request));
        $router->get('/partials/tags/apps', fn(Request $request): Response => $titleTagPageController->apps($request));
        $router->get('/partials/tags/nav', fn(Request $request): Response => $titleTagPageController->nav($request));
        $router->get('/partials/tags/view', fn(Request $request): Response => $titleTagPageController->view($request));
        $router->post('/ui/tags/sync/{connectionId}/mode', fn(Request $request): Response => $titleTagSyncController->setMode($request));
        $router->get('/partials/tags/sync/{connectionId}', fn(Request $request): Response => $titleTagSyncController->dialog($request));
        $router->post('/partials/tags/sync/{connectionId}/live', fn(Request $request): Response => $titleTagSyncController->liveSummary($request));
        $router->post('/ui/tags/sync/{connectionId}', fn(Request $request): Response => $titleTagSyncController->save($request));
        $router->post('/ui/tags/sync/{connectionId}/preview', fn(Request $request): Response => $titleTagSyncController->preview($request));
        $router->post('/ui/tags/sync/{connectionId}/read', fn(Request $request): Response => $titleTagSyncController->readTags($request));
        $router->post('/ui/tags/sync/{connectionId}/confirm', fn(Request $request): Response => $titleTagSyncController->confirm($request));
        $router->post('/ui/tags/sync/{connectionId}/run', fn(Request $request): Response => $titleTagPageController->runSync($request));
        $router->get('/ui/tags/unlink-preview', fn(Request $request): Response => $titleTagPageController->unlinkPreview($request));
        $router->post('/ui/tags/links/unlink', fn(Request $request): Response => $titleTagPageController->unlink($request));
        $router->get('/partials/tags/review/link', fn(Request $request): Response => $titleTagPageController->reviewLinkDialog($request));
        $router->post('/ui/tags/review', fn(Request $request): Response => $titleTagPageController->review($request));
        $router->post('/ui/tags/skips/restore', fn(Request $request): Response => $titleTagPageController->restoreSkip($request));
        $router->post('/ui/tags/skips/unblock', fn(Request $request): Response => $titleTagPageController->unblockSkip($request));
        $router->get('/partials/tags/editor', fn(Request $request): Response => $titleTagEditorController->editor($request));
        $router->get('/partials/tags/titles', fn(Request $request): Response => $titleTagEditorController->titlesDialog($request));
        $router->post('/ui/tags/editor/save', fn(Request $request): Response => $titleTagEditorController->save($request));
        $router->post('/ui/tags/editor/{id}/archive', fn(Request $request): Response => $titleTagEditorController->archive($request));
        $router->get('/partials/tags/editor/{id}/merge', fn(Request $request): Response => $titleTagEditorController->mergeStep($request));
        $router->post('/ui/tags/editor/{id}/merge', fn(Request $request): Response => $titleTagEditorController->merge($request));
        $router->get('/partials/tags/editor/{id}/links', fn(Request $request): Response => $titleTagEditorController->links($request));
        $router->post('/ui/tags/editor/{id}/links', fn(Request $request): Response => $titleTagEditorController->saveLink($request));
        $router->post('/ui/tags/editor/{id}/links/keep', fn(Request $request): Response => $titleTagEditorController->keepLink($request));
        $router->post('/ui/tags/editor/{id}/unlink', fn(Request $request): Response => $titleTagEditorController->unlink($request));
        $router->get('/partials/tags/group-editor', fn(Request $request): Response => $titleTagEditorController->groupEditor($request));
        $router->post('/ui/tags/groups/back', fn(Request $request): Response => $titleTagEditorController->backToTag($request));
        $router->post('/ui/tags/groups/save', fn(Request $request): Response => $titleTagEditorController->saveGroup($request));
        $router->post('/ui/tags/groups/delete', fn(Request $request): Response => $titleTagEditorController->deleteGroup($request));
        $router->post('/ui/tags/groups/assign', fn(Request $request): Response => $titleTagPageController->assignGroup($request));
        $router->get('/partials/tags/appearance', fn(Request $request): Response => $titleTagPageController->appearanceDialog($request));
        $router->post('/ui/tags/appearance', fn(Request $request): Response => $titleTagPageController->setAppearance($request));
        $router->post('/ui/tags/links/direction-many', fn(Request $request): Response => $titleTagPageController->setLinkDirections($request));
        $router->post('/ui/tags/archive-many', fn(Request $request): Response => $titleTagPageController->setArchived($request));
        $router->post('/ui/tags/panel-visibility', fn(Request $request): Response => $titleTagPageController->setPanelVisibility($request));
        $router->post('/ui/tags/save', fn(Request $request): Response => $titleTagController->save($request));
        $router->get('/ui/tags/options', fn(Request $request): Response => $titleTagController->options($request));
        $router->get('/ui/tags/delete-preview', fn(Request $request): Response => $titleTagController->deletePreview($request));
        $router->post('/ui/tags/delete', fn(Request $request): Response => $titleTagController->delete($request));
        $router->post('/ui/tags/workspace/save', fn(Request $request): Response => $titleTagController->saveWorkspace($request));
        $router->post('/ui/tags/workspace/delete', fn(Request $request): Response => $titleTagController->deleteWorkspace($request));
        $router->get('/partials/tags/rules/starters', fn(Request $request): Response => $titleTagStarterController->list($request));
        $router->post('/ui/tags/rules/starters/add', fn(Request $request): Response => $titleTagStarterController->add($request));
        $router->post('/ui/tags/rules/starters/fields', fn(Request $request): Response => $titleTagStarterController->fields($request));
        $router->post('/ui/tags/sets/preview', fn(Request $request): Response => $titleTagSetController->preview($request));
        $router->post('/ui/tags/sets/import', fn(Request $request): Response => $titleTagSetController->import($request));
        $router->get('/ui/tags/sets/export', fn(Request $request): Response => $titleTagSetController->export($request));
        $router->get('/ui/tags/sets/rules', fn(Request $request): Response => $titleTagSetController->rules($request));
        $router->get('/partials/tags/rules/sends', fn(Request $request): Response => $titleTagController->ruleSends($request));
        $router->post('/ui/tags/rules/save', fn(Request $request): Response => $titleTagController->saveRule($request));
        $router->post('/ui/tags/rules/preview', fn(Request $request): Response => $titleTagController->previewRule($request));
        $router->get('/partials/tags/rules/preview', fn(Request $request): Response => $titleTagController->previewRuleDialog($request));
        $router->post('/ui/tags/rules/run', fn(Request $request): Response => $titleTagController->runRule($request));
        $router->post('/ui/tags/rules/delete', fn(Request $request): Response => $titleTagController->deleteRule($request));
        $router->get('/ui/tags/rules/enable-summary', fn(Request $request): Response => $titleTagController->enableAllSummary($request));
        $router->post('/ui/tags/rules/enabled', fn(Request $request): Response => $titleTagController->setAllRulesEnabled($request));
        $router->post('/ui/tags/rules/{id}/enabled', fn(Request $request): Response => $titleTagController->setRuleEnabled($request));
        $router->post('/ui/tags/policies/save', fn(Request $request): Response => $titleTagController->savePolicy($request));
        $router->post('/ui/tags/policies/delete', fn(Request $request): Response => $titleTagController->deletePolicy($request));
        $router->post('/ui/tags/policies/{id}/enabled', fn(Request $request): Response => $titleTagController->setPolicyEnabled($request));
        $router->get('/ui/tags/export', fn(Request $request): Response => $titleTagController->export($request));
        $router->post('/ui/tags/import', fn(Request $request): Response => $titleTagController->import($request));
        $router->get('/partials/title/{id}/tags', fn(Request $request): Response => $titleTagController->titleTags($request));
        $router->post('/ui/title/{id}/tags/save', fn(Request $request): Response => $titleTagController->saveTitleTags($request));
        $router->post('/ui/title/{id}/tags/exclude-rule', fn(Request $request): Response => $titleTagController->excludeRuleForTitle($request));
        $router->post('/ui/title/{id}/tags/hide', fn(Request $request): Response => $titleTagController->hideAppTagForTitle($request));
        $router->post('/ui/title/{id}/tags/show', fn(Request $request): Response => $titleTagController->showAppTagForTitle($request));
        $router->get('/settings/desktop', fn(Request $request): Response => $settingsController->desktopSettings($request));
        $router->get('/settings/keyboard', fn(Request $request): Response => $settingsKeyboardController->index($request));
        $router->get('/settings/keyboard/check', fn(Request $request): Response => $settingsKeyboardController->check($request));
        $router->post('/settings/keyboard/bindings', fn(Request $request): Response => $settingsKeyboardController->save($request));
        $router->get('/partials/shortcut-help', fn(Request $request): Response => $settingsKeyboardController->help($request));
        $router->get('/settings/developer', fn(Request $request): Response => $settingsController->developerSettings($request));
        $router->get('/settings/general', fn(Request $request): Response => $settingsController->generalSettings($request));
        $router->get('/settings/media-table', fn(Request $request): Response => $settingsController->mediaTableSettings($request));
        $router->get('/settings/scanning', fn(Request $request): Response => $settingsController->scanning($request));
        $router->get('/settings/tasks', fn(Request $request): Response => $settingsController->taskConfigSettings($request));
        $router->get('/settings/subtitles', fn(Request $request): Response => $settingsController->subtitlesSettings($request));
        $router->get('/settings/file-naming', fn(Request $request): Response => $settingsController->fileNamingSettings($request));
        $router->get('/settings/tools', fn(Request $request): Response => $settingsToolsController->toolsSettings($request));
        $router->get('/settings/database', fn(Request $request): Response => $settingsController->databaseSettings($request));
        $router->get('/settings/backups', fn(Request $request): Response => $settingsController->backupsSettings($request));
        // There is no `/settings/extension-groups` page. The section lives on the Scanning
        // settings page, next to the exclusion rules that consume it. Its `/partials/` and
        // `/ui/settings/extension-groups*` routes below are unchanged, because the CRUD
        // moved host rather than shape.
        $router->get('/settings/metadata', fn(Request $request): Response => $metadataSettingsController->index($request));
        $router->get('/settings/path-mappings', fn(Request $request): Response => $pathMappingController->index($request));
        $router->get('/settings/connections/path-mappings', fn(Request $request): Response => $pathMappingController->data($request));
        $router->get('/settings/connections/path-mappings/folders', fn(Request $request): Response => $pathMappingController->folders($request));
        $router->get('/settings/connections/path-mappings/report', fn(Request $request): Response => $pathMappingController->report($request));
        $router->post('/settings/connections/path-mappings/save', fn(Request $request): Response => $pathMappingController->save($request));
        $router->get('/settings/task-presets', fn(Request $request): Response => $taskPresetPageController->index($request));
        $router->get('/settings/task-presets/list', fn(Request $request): Response => $taskPresetPageController->listPartial($request));
        $router->post('/settings/task-presets/import/preview', fn(Request $request): Response => $taskPresetPageController->importPreview($request));
        $router->post('/settings/task-presets/import', fn(Request $request): Response => $taskPresetPageController->import($request));
        $router->get('/settings/triggers', fn(Request $request): Response => $triggerController->index($request));
        $router->get('/settings/triggers/list', fn(Request $request): Response => $triggerController->listPartial($request));
        $router->get('/settings/triggers/{id}/activity', fn(Request $request): Response => $triggerController->activity($request));
        $router->post('/ui/settings/triggers', fn(Request $request): Response => $triggerController->create($request));
        $router->post('/ui/settings/triggers/{id}', fn(Request $request): Response => $triggerController->update($request));
        $router->post('/ui/settings/triggers/{id}/enabled', fn(Request $request): Response => $triggerController->setEnabled($request));
        $router->post('/ui/settings/triggers/{id}/subtitle-manager-webhook', fn(Request $request): Response => $triggerController->writeSubtitleManagerWebhook($request));
        $router->post('/ui/settings/triggers/{id}/app-webhook/check', fn(Request $request): Response => $triggerController->checkAppWebhook($request));
        $router->post('/ui/settings/triggers/{id}/app-webhook', fn(Request $request): Response => $triggerController->addAppWebhook($request));
        $router->post('/ui/settings/triggers/{id}/delete', fn(Request $request): Response => $triggerController->delete($request));
        $router->post('/ui/settings/triggers/{id}/url-copied', fn(Request $request): Response => $triggerController->urlCopied($request));
        $router->get('/settings/schedules', fn(Request $request): Response => $scheduleController->index($request));
        $router->get('/settings/schedules/list', fn(Request $request): Response => $scheduleController->listPartial($request));
        $router->get('/settings/system-schedules', fn(Request $request): Response => $scheduleController->systemIndex($request));
        $router->get('/settings/system-schedules/list', fn(Request $request): Response => $scheduleController->systemListPartial($request));
        $router->get('/settings/schedules/backup-card', fn(Request $request): Response => $scheduleController->backupScheduleCard($request));
        $router->post('/settings/schedules/backup-card-save', fn(Request $request): Response => $scheduleController->saveBackupSchedule($request));
        $router->post('/settings/schedules/upsert', fn(Request $request): Response => $scheduleController->upsert($request));
        $router->post('/settings/schedules/toggle', fn(Request $request): Response => $scheduleController->toggle($request));
        $router->post('/settings/schedules/delete', fn(Request $request): Response => $scheduleController->delete($request));
        $router->post('/settings/schedules/run-now', fn(Request $request): Response => $scheduleController->runNow($request));
        $router->get('/ui/settings', fn(Request $request): Response => $settingsController->developerSettings($request));
        $router->post('/settings/save', fn(Request $request): Response => $settingsSaveController->save($request));
        $router->post('/settings/general/save', fn(Request $request): Response => $settingsSaveController->saveGeneralPage($request));
        $router->post('/settings/path-translation/save', fn(Request $request): Response => $settingsSaveController->savePathTranslation($request));
        $router->post('/settings/validate-directory', fn(Request $request): Response => $settingsDirectoryController->validateDirectory($request));
        $router->post('/settings/validate-tool', fn(Request $request): Response => $settingsToolsController->validateTool($request));
        // The "install them for me" card in the same section, and the button that queues it.
        $router->get('/partials/settings/managed-tools', fn(Request $request): Response => $settingsToolsController->managedToolsPartial($request));
        $router->post('/partials/settings/install-tool', fn(Request $request): Response => $settingsToolsController->installToolPartial($request));
        $router->post('/settings/library-stats/recalculate', fn(Request $request): Response => $libraryStatsController->libraryStatsRecalculate($request));
        $router->post('/settings/create-directory', fn(Request $request): Response => $settingsDirectoryController->createDirectory($request));
        $router->post('/settings/media-table/save', fn(Request $request): Response => $settingsSaveController->saveMediaTablePage($request));
        $router->post('/settings/task-config/save', fn(Request $request): Response => $settingsSaveController->saveTaskConfigPage($request));
        $router->post('/settings/subtitles/save', fn(Request $request): Response => $settingsSaveController->saveSubtitlesPage($request));
        $router->post('/settings/subtitles/add-string', fn(Request $request): Response => $settingsSaveController->addSubtitleString($request));
        $router->post('/settings/file-naming/save', fn(Request $request): Response => $settingsSaveController->saveFileNamingPage($request));
        $router->post('/settings/tools/save', fn(Request $request): Response => $settingsSaveController->saveToolsPage($request));
        $router->post('/settings/task-config/measure-folder-sizes', fn(Request $request): Response => $settingsStatusController->measureFolderSizes($request));
        $router->post('/settings/task-config/version-tag-preview', fn(Request $request): Response => $versionTagSettingsController->preview($request));
        $router->post('/settings/task-config/create-version-tag-formats', fn(Request $request): Response => $versionTagSettingsController->pushCustomFormats($request));
        $router->post('/settings/task-config/pull-filename-layout', fn(Request $request): Response => $versionTagSettingsController->pullLayout($request));
        $router->post('/settings/scanning/save', fn(Request $request): Response => $settingsSaveController->saveScanningPage($request));
        $router->post('/settings/database/save', fn(Request $request): Response => $settingsSaveController->saveDatabasePage($request));
        $router->post('/settings/backups/save', fn(Request $request): Response => $settingsSaveController->saveBackupsPage($request));
        $router->post('/settings/events/save', fn(Request $request): Response => $settingsSaveController->saveEventsPage($request));
        $router->post('/settings/trash/save', fn(Request $request): Response => $settingsSaveController->saveTrashPage($request));
        $router->post('/settings/logs/save', fn(Request $request): Response => $settingsSaveController->saveLogsPage($request));
        $router->post('/settings/metadata/save', fn(Request $request): Response => $settingsSaveController->saveMetadataPage($request));
        $router->get('/ui/settings/export', fn(Request $request): Response => $settingsBackupController->export($request));
        $router->post('/ui/settings/export', fn(Request $request): Response => $settingsBackupController->exportSealed($request));
        $router->post('/ui/settings/import', fn(Request $request): Response => $settingsBackupController->import($request));
        $router->post('/ui/settings/import/contents', fn(Request $request): Response => $settingsBackupController->importContents($request));
        $router->get('/ui/system/backups', fn(Request $request): Response => $settingsBackupController->backupList($request));
        $router->post('/ui/system/backups/create', fn(Request $request): Response => $settingsBackupController->backupCreate($request));
        $router->post('/ui/system/backups/restore', fn(Request $request): Response => $settingsBackupController->backupRestore($request));
        $router->post('/ui/system/backups/{id}/download', fn(Request $request): Response => $settingsBackupController->backupDownloadTicket($request));
        $router->get('/ui/system/backups/{id}/download', fn(Request $request): Response => $settingsBackupController->backupDownload($request));
        $router->post('/ui/system/support-exports/{file}/download', fn(Request $request): Response => $settingsBackupController->supportExportDownloadTicket($request));
        $router->get('/ui/system/support-exports/{file}/download', fn(Request $request): Response => $settingsBackupController->supportExportDownload($request));
    }
}
