<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\ApiTokenController;
use App\Web\Controllers\ConnectionsController;
use App\Web\Controllers\ExtensionGroupsController;
use App\Web\Controllers\FileActionsController;
use App\Web\Controllers\FileDialogController;
use App\Web\Controllers\FileMediaInfoController;
use App\Web\Controllers\FileServeController;
use App\Web\Controllers\FileStreamController;
use App\Web\Controllers\FileSubtitleController;
use App\Web\Controllers\FolderPickerController;
use App\Web\Controllers\ImportController;
use App\Web\Controllers\LibraryController;
use App\Web\Controllers\LibraryMaintenanceController;
use App\Web\Controllers\LibraryStatsController;
use App\Web\Controllers\MediaDetailController;
use App\Web\Controllers\MediaTableController;
use App\Web\Controllers\MediaTablePresetController;
use App\Web\Controllers\MediaTreeController;
use App\Web\Controllers\PathActionController;
use App\Web\Controllers\PathListController;
use App\Web\Controllers\PathNavController;
use App\Web\Controllers\ReceivedSubtitleController;
use App\Web\Controllers\ReleaseInfoController;
use App\Web\Controllers\SelectionTrashController;
use App\Web\Controllers\SettingsBackupController;
use App\Web\Controllers\SettingsController;
use App\Web\Controllers\SettingsDirectoryController;
use App\Web\Controllers\SettingsSaveController;
use App\Web\Controllers\SettingsToolsController;
use App\Web\Controllers\SystemMemoryController;
use App\Web\Controllers\TaskPartialsController;
use App\Web\Controllers\TasksController;
use App\Web\Controllers\TitleActionController;
use App\Web\Controllers\TitleTagController;
use App\Web\Controllers\UploadController;
use App\Web\Controllers\VersionTagSettingsController;
use App\Web\Controllers\WatchHistoryController;

final class RouteTable
{
    /** Dynamic routes retain their registration order across area files. */
    public static function register(
        Router                       $router,
        MediaTableController       $controller,
        MediaDetailController        $mediaDetailController,
        MediaTreeController          $mediaTreeController,
        MediaTablePresetController $presetController,
        LibraryController            $libraryController,
        ConnectionsController        $connectionsController,
        LibraryStatsController       $libraryStatsController,
        LibraryMaintenanceController $libraryMaintenanceController,
        ImportController             $importController,
        UploadController             $uploadController,
        ReceivedSubtitleController   $receivedSubtitleController,
        SettingsController           $settingsController,
        SettingsSaveController       $settingsSaveController,
        SettingsToolsController      $settingsToolsController,
        SettingsDirectoryController  $settingsDirectoryController,
        VersionTagSettingsController $versionTagSettingsController,
        SettingsBackupController     $settingsBackupController,
        ExtensionGroupsController    $extensionGroupsController,
        \App\Web\Controllers\OpeningRulesController $openingRulesController,
        WatchHistoryController $watchHistoryController,
        TasksController              $tasksController,
        TaskPartialsController      $taskPartialsController,
        \App\Web\Controllers\MediaArtworkController $mediaArtworkController,
        \App\Web\Controllers\PersonPhotoController $personPhotoController,
        \App\Web\Controllers\IconProxyController $iconProxyController,
        \App\Web\Controllers\ConnectionPathMappingController $pathMappingController,
        FileActionsController        $actionsController,
        FileServeController          $serveController,
        FileStreamController         $streamController,
        FileSubtitleController       $subtitleController,
        \App\Web\Controllers\FileCompareController $compareController,
        FileMediaInfoController      $mediainfoController,
        FileDialogController         $dialogController,
        SelectionTrashController     $selectionTrashController,
        FolderPickerController       $folderPickerController,
        PathNavController            $pathNavController,
        PathListController           $pathListController,
        PathActionController         $pathActionController,
        TitleActionController        $titleActionController,
        \App\Web\Controllers\TriggerHookController $triggerHookController,
        ApiTokenController           $apiTokenController,
        \App\Web\Controllers\ScheduleController $scheduleController,
        \App\Web\Controllers\TaskPresetPageController $taskPresetPageController,
        \App\Web\Controllers\TriggerController $triggerController,
        \App\Web\Controllers\ScriptTaskController $scriptTaskController,
        \App\Web\Controllers\TrackEditorController $trackEditorController,
        \App\Web\Controllers\TrackPresetController $trackPresetController,
        ReleaseInfoController        $releaseInfoController,
        \App\Web\Controllers\SubtitleManagerController $subtitleManagerController,
        \App\Web\Controllers\AuthController $authController,
        \App\Web\Controllers\PowerController $powerController,
        \App\Web\Controllers\DesktopOpenController $desktopOpenController,
        \App\Web\Controllers\TrayActivityController $trayActivityController,
        \App\Web\Controllers\SecurityController $securityController,
        \App\Web\Controllers\SettingsLogsController $settingsLogsController,
        \App\Web\Controllers\SettingsEventsController $settingsEventsController,
        \App\Web\Controllers\SettingsTrashController $settingsTrashController,
        \App\Web\Controllers\SettingsStatusController $settingsStatusController,
        \App\Web\Controllers\SettingsSearchController $settingsSearchController,
        \App\Web\Controllers\SettingsKeyboardController $settingsKeyboardController,
        \App\Web\Controllers\SystemMemoryApiController $systemMemoryApiController,
        SystemMemoryController       $systemMemoryController,
        \App\Web\Controllers\PlayerPreferencesController $playerPreferencesController,
        TitleTagController             $titleTagController,
        \App\Web\Controllers\TitleTagPageController $titleTagPageController,
        \App\Web\Controllers\TitleTagSyncController $titleTagSyncController,
        \App\Web\Controllers\TitleTagEditorController $titleTagEditorController,
        \App\Web\Controllers\StagedFilesController $stagedFilesController,
        \App\Web\Controllers\StagedFilesPageController $stagedFilesPageController,
        \App\Web\Services\MigrationGate $migrationGate,
        \App\Web\Controllers\SubtitleApplyController $subtitleApplyController,
        \App\Web\Controllers\SubtitlePreviewController $subtitlePreviewController,
        \App\Web\Controllers\SubtitleWaveformController $subtitleWaveformController,
        \App\Web\Controllers\SubtitleCueImagesController $subtitleCueImagesController,
        \App\Web\Controllers\WorkFolderController $workFolderController,
        \App\Web\Controllers\ValueCatalogController $valueCatalogController,
        \App\Web\Controllers\StyleRangeController $styleRangeController,
        \App\Web\Controllers\TaskPinsController $taskPinsController,
        \App\Web\Controllers\MediaTitleFolderChoicesController $mediaTitleFolderChoicesController,
        \App\Web\Controllers\MatcherCalibrationController $matcherCalibrationController,
        \App\Web\Controllers\NoticeController $noticeController,
        \App\Web\Controllers\MediaLocationController $mediaLocationController,
        \App\Web\Api\V1\Controllers\SpecController $v1SpecController,
        \App\Web\Api\V1\Controllers\SystemController $v1SystemController,
        \App\Web\Api\V1\Controllers\TasksController $v1TasksController,
        \App\Web\Api\V1\Controllers\JobsController $v1JobsController,
        \App\Web\Api\V1\Controllers\TriggersController $v1TriggersController,
        \App\Web\Api\V1\Controllers\JobOutputController $v1JobOutputController,
        \App\Web\Api\V1\Controllers\LibraryController $v1LibraryController,
        \App\Web\Api\V1\Controllers\TitleController $v1TitleController,
        \App\Web\Api\V1\Controllers\VolumeController $v1VolumeController,
        \App\Web\Api\V1\Controllers\FileController $v1FileController,
        \App\Web\Api\V1\Controllers\TagController $v1TagController,
        \App\Web\Api\V1\Controllers\EventController $v1EventController,
        \App\Web\Api\V1\Controllers\ConnectionController $v1ConnectionController,
        \App\Web\Api\V1\Controllers\TaskPresetsController $v1TaskPresetsController,
        \App\Web\Api\V1\Controllers\FilterPresetController $v1FilterPresetController,
        \App\Web\Controllers\HelpController $helpController,
        \App\Web\Controllers\NotificationController $notificationController,
        \App\Web\Controllers\ProviderMatchController $providerMatchController,
        \App\Web\Controllers\EpisodeOrderController $episodeOrderController,
        \App\Web\Controllers\MetadataChoicesController $metadataChoicesController,
        \App\Web\Controllers\SetEpisodeOrderController $setEpisodeOrderController,
        \App\Web\Controllers\LibraryPathMetadataController $libraryPathMetadataController,
        \App\Web\Controllers\ClaimController $claimController,
        \App\Web\Controllers\ConnectionAutofillController $connectionAutofillController,
        \App\Web\Controllers\ConnectionDataController $connectionDataController,
        \App\Web\Controllers\SetupController $setupController,
        \App\Web\Controllers\SetupConnectionsController $setupConnectionsController,
        \App\Web\Controllers\SetupFirstScanController $setupFirstScanController,
        \App\Web\Controllers\SetupLibrariesController $setupLibrariesController,
        \App\Web\Controllers\FolderEventsController $folderEventsController,
        \App\Web\Controllers\TitleHistoryController $titleHistoryController,
        \App\Web\Controllers\OnlinePresetController $onlinePresetController,
        \App\Web\Controllers\PresetBrowserController $presetBrowserController,
        \App\Web\Controllers\PresetFlowController $presetFlowController,
        \App\Web\Controllers\ExclusionPreviewController $exclusionPreviewController,
        \App\Web\Controllers\NewSubtitlesSettingsController $newSubtitlesSettingsController,
        \App\Web\Controllers\MetadataLockController $metadataLockController,
        \App\Web\Controllers\PlexProviderController $plexProviderController,
        \App\Web\Controllers\PlexProviderSettingsController $plexProviderSettingsController,
        \App\Web\Controllers\PlexmatchController $plexmatchController,
        \App\Web\Controllers\MetadataSettingsController $metadataSettingsController,
        \App\Web\Controllers\TitleTagStarterController $titleTagStarterController,
        \App\Web\Controllers\TitleTagSetController $titleTagSetController,
        \App\Web\Setup\NewInstallLanding $newInstallLanding,
        \App\Web\Controllers\NewSubtitlesController $newSubtitlesController,
        \App\Web\Controllers\TopbarController $topbarController,
        \App\Web\Services\Files\CurrentFile $currentFile,
    ): void {
        PathNavigationRoutes::register($router, $pathNavController, $pathListController);
        MediaRoutes::register($router, $controller, $mediaDetailController, $mediaTreeController, $presetController, $libraryMaintenanceController, $selectionTrashController, $valueCatalogController, $styleRangeController, $folderEventsController, $titleHistoryController, $onlinePresetController, $presetBrowserController, $presetFlowController, $newInstallLanding, $currentFile);
        TaskRoutes::register($router, $tasksController, $taskPartialsController, $serveController, $mediainfoController, $stagedFilesController, $stagedFilesPageController, $taskPinsController, $mediaTitleFolderChoicesController, $matcherCalibrationController, $currentFile);
        LibraryRoutes::register($router, $libraryController, $connectionsController, $libraryMaintenanceController, $workFolderController, $noticeController, $mediaLocationController, $connectionAutofillController, $connectionDataController, $libraryPathMetadataController);
        SettingsRoutes::register($router, $libraryStatsController, $settingsController, $settingsSaveController, $settingsToolsController, $settingsDirectoryController, $settingsStatusController, $versionTagSettingsController, $settingsBackupController, $pathMappingController, $scheduleController, $taskPresetPageController, $triggerController, $settingsSearchController, $settingsKeyboardController, $titleTagController, $titleTagPageController, $titleTagSyncController, $titleTagEditorController, $metadataSettingsController, $titleTagStarterController, $titleTagSetController);
        ArtworkAndHealthRoutes::register($router, $mediaArtworkController, $personPhotoController, $iconProxyController, $migrationGate);
        HookRoutes::register($router, $triggerHookController);
        ScriptTaskRoutes::register($router, $scriptTaskController);
        \App\Web\Api\V1\V1Routes::register($router, $v1SpecController, $v1SystemController, $v1TasksController, $v1JobsController, $v1TriggersController, $v1JobOutputController, $v1TaskPresetsController);
        \App\Web\Api\V1\V1LibraryRoutes::register($router, $v1LibraryController, $v1TitleController, $v1VolumeController, $v1FileController, $v1TagController, $v1EventController, $v1ConnectionController, $v1FilterPresetController);
        AuthRoutes::register($router, $authController, $claimController);
        SystemRoutes::register($router, $systemMemoryController, $systemMemoryApiController, $apiTokenController, $powerController, $desktopOpenController, $trayActivityController, $securityController, $settingsLogsController, $settingsEventsController, $settingsTrashController, $settingsStatusController);
        DashboardPartialRoutes::register($router, $libraryStatsController, $systemMemoryController, $taskPartialsController, $topbarController);
        FileRoutes::register($router, $actionsController, $serveController, $streamController, $subtitleController, $mediainfoController, $playerPreferencesController, $subtitleApplyController, $compareController, $currentFile);
        FileActionRoutes::register($router, $importController, $uploadController, $receivedSubtitleController, $mediainfoController, $dialogController, $folderPickerController, $pathActionController, $titleActionController, $trackEditorController, $trackPresetController, $releaseInfoController, $currentFile);
        SettingsPartialRoutes::register($router, $settingsBackupController, $extensionGroupsController, $openingRulesController, $exclusionPreviewController, $watchHistoryController, $newSubtitlesSettingsController);
        SubtitleManagerRoutes::register($router, $subtitleManagerController);
        SubtitlePreviewRoutes::register($router, $subtitlePreviewController, $subtitleWaveformController, $subtitleCueImagesController);
        HelpRoutes::register($router, $helpController);
        NotificationRoutes::register($router, $notificationController);
        ProviderMatchRoutes::register($router, $providerMatchController, $episodeOrderController, $metadataChoicesController, $setEpisodeOrderController);
        PlexProviderRoutes::register($router, $plexProviderController, $plexProviderSettingsController);
        PlexmatchRoutes::register($router, $plexmatchController);
        MetadataLockRoutes::register($router, $metadataLockController);
        SetupRoutes::register($router, $setupController, $setupConnectionsController, $setupFirstScanController, $setupLibrariesController);
        NewSubtitlesRoutes::register($router, $newSubtitlesController);
    }
}
