<?php

declare(strict_types=1);

/**
 * Removes retired task source files after an installation receives their replacements.
 * Runs before application boot and needs neither the autoloader nor the database.
 *
 *     php bin/clean-retired-task-files.php [--empty] [<program folder>]
 *
 * With `--empty` it leaves each file in its place with nothing in it, so the server finds no task
 * there and rpm still finds the file it is about to remove.
 */

$arguments = array_slice($argv ?? [], 1);
$onlyEmpty = in_array('--empty', $arguments, true);
$appRoot = realpath(array_values(array_diff($arguments, ['--empty']))[0] ?? dirname(__DIR__));
if ($appRoot === false) {
    fwrite(STDERR, "Task cleanup: Tabularr's program folder does not exist.\n");
    exit(1);
}
$appRoot = str_replace('\\', '/', $appRoot);
foreach (['User', 'System'] as $folder) {
    $taskRoot = $appRoot . '/src/Tasks/' . $folder;
    if (str_replace('\\', '/', (string) realpath($taskRoot)) !== $taskRoot) {
        fwrite(STDERR, "Task cleanup: the task folder is missing or resolves outside Tabularr's program folder.\n");
        exit(1);
    }
}

// Each retired file names its replacement in the same folder of src/Tasks. An incomplete
// upgrade leaves every file intact.
$replacements = [
    'Fix/FixAudioDelay.php' => 'Audio/FixAudioDelay.php',
    'Fix/FixIncompatibleAac.php' => 'Audio/FixIncompatibleAac.php',
    'Fix/FixCorrupt.php' => 'Fix/RepairUnreadableContainers.php',
    'Fix/FixTruncated.php' => 'Fix/RepairDurationMismatch.php',
    'Fix/FixStreamSize.php' => 'Fix/RebuildTrackSizeMetadata.php',
    'Fix/FixFrameCount.php' => 'Fix/RebuildFrameCountMetadata.php',
    'Find/FindForeignSubtitles.php' => 'Check/CheckSubtitleLanguages.php',
    'Find/FindMislabeledSubtitleLanguages.php' => 'Check/CheckSubtitleLanguages.php',
    'Find/FindTruncated.php' => 'Check/CheckVideoTruncation.php',
    'Fix/CheckVideoIntegrity.php' => 'Check/CheckVideoIntegrity.php',
    'Find/FindAudioWithMinimumTimestamp.php' => 'Find/FindAudioStartOffsets.php',
    'Find/FindVideoWithMinimumTimestamp.php' => 'Find/FindVideoStartOffsets.php',
    'Rename/RenameTba.php' => 'Rename/RenameTemporaryEpisodeNames.php',
    'Rename/RenameTitleDirectory.php' => 'Rename/SyncTitleFolderName.php',
    'Subtitles/CleanVideoSubtitles.php' => 'Subtitles/CleanEmbeddedSubtitles.php',
    'Subtitles/CleanSubtitles.php' => 'Subtitles/CleanSubtitleFiles.php',
    'Subtitles/FixVideoSubtitles.php' => 'Subtitles/FixEmbeddedSubtitles.php',
    'Subtitles/FixSubtitles.php' => 'Subtitles/FixSubtitleFiles.php',
    'Subtitles/ConvertAssSubtitles.php' => 'Subtitles/ConvertAssToSrt.php',
    'Subtitles/ConvertVttSubtitles.php' => 'Subtitles/ConvertVttToSrt.php',
    'Subtitles/ConvertAssTracksToSrt.php' => 'Subtitles/ConvertAssToSrt.php',
    'Subtitles/ConvertVttTracksToSrt.php' => 'Subtitles/ConvertVttToSrt.php',
    'Subtitles/TrimSubtitlesMkv.php' => 'Subtitles/TrimSubtitlesToVideoDuration.php',
    'Check/CheckPlexWebSkips.php' => 'Check/CheckBrowserStreamSkips.php',
    'Manage/ExportArtwork.php' => 'Metadata/ExportArtwork.php',
    'Manage/RescanInMediaManager.php' => 'Manage/AskConnectionsToRescan.php',
    'Manage/RescanInMediaServers.php' => 'Manage/AskConnectionsToRescan.php',
    'Manage/AcceptStaged.php' => 'Manage/AcceptStagedOutput.php',
    'Manage/RenamePaths.php' => 'Manage/RenameFiles.php',
    'Find/FindAbnormalEpisodeTime.php' => 'Find/FindAbnormalEpisodeDuration.php',
    'Metadata/LockMetadata.php' => 'Metadata/LockMetadataInPlex.php',
    'Metadata/UnlockMetadata.php' => 'Metadata/UnlockMetadataInPlex.php',
    'Rename/RenameMediaManagerFiles.php' => 'Rename/RenameFilesInMediaManager.php',
    'Manage/AddLockingTags.php' => 'Manage/AddReleaseGroupTags.php',
    'Export/ExportArtwork.php' => 'Metadata/ExportArtwork.php',
    'Fix/FixAssSubtitlePlayback.php' => 'Subtitles/FixAssSubtitlePlayback.php',
    'Subtitles/CleanTrackTitles.php' => 'Convert/CleanTrackTitles.php',
];
$systemReplacements = [
    'MaintenanceSystemTask.php' => 'PruneHistoryAndLogsSystemTask.php',
    'RebuildCanonicalMetadataSystemTask.php' => 'RebuildTitleMetadataSystemTask.php',
    'MediaServerReadFollowUpSystemTask.php' => 'FinishMediaServerReadsSystemTask.php',
    'MediaServerReadFollowUpDuty.php' => 'FinishMediaServerReadsDuty.php',
    'RestoreCompletionSystemTask.php' => 'FinishRestoresSystemTask.php',
    'RestoreCompletionLauncher.php' => 'FinishRestoresLauncher.php',
    'UpgradeReplacementCleanupSystemTask.php' => 'CleanUpAfterUpgradesSystemTask.php',
    'UpgradeReplacementCleanupLauncher.php' => 'CleanUpAfterUpgradesLauncher.php',
    'MeasureDirectoriesSystemTask.php' => 'MeasureFolderSizesSystemTask.php',
    'TrashVolumesSystemTask.php' => 'FindTrashFoldersSystemTask.php',
    'TrashVolumesLauncher.php' => 'FindTrashFoldersLauncher.php',
    'LibraryStatsSystemTask.php' => 'UpdateLibraryStatisticsSystemTask.php',
    'LibraryStatsTaskLauncher.php' => 'UpdateLibraryStatisticsTaskLauncher.php',
    'DatabaseBackupSystemTask.php' => 'BackUpDatabaseSystemTask.php',
    'SupportExportSystemTask.php' => 'CreateSupportExportSystemTask.php',
    'ToolInstallSystemTask.php' => 'InstallExternalToolsSystemTask.php',
    'UpdateApplySystemTask.php' => 'InstallUpdateSystemTask.php',
    'BackfillReleaseFactsSystemTask.php' => 'RereadReleaseFactsSystemTask.php',
    'MediaInfoRefreshSystemTask.php' => 'RereadMediaInfoSystemTask.php',
    'MediaManagerUpgradeSystemTask.php' => 'CleanUpAfterUpgradesSystemTask.php',
    'MediaManagerUpgradeLauncher.php' => 'CleanUpAfterUpgradesLauncher.php',
    'MetadataMergeSystemTask.php' => 'RebuildTitleMetadataSystemTask.php',
    'TitleTagReconcileSystemTask.php' => 'SyncTitleTagsSystemTask.php',
    // Keep as One Title is gone, because a library scan merges a title whose folder moved.
    'MovedTitleFoldSystemTask.php' => 'LibraryScanSystemTask.php',
    'MovedTitleFoldLauncher.php' => 'LibraryScanSystemTask.php',
    'KeepAsOneTitleSystemTask.php' => 'LibraryScanSystemTask.php',
    'KeepAsOneTitleLauncher.php' => 'LibraryScanSystemTask.php',
];

// Each task retired for a filter template names the template that replaces it, which lies
// under web/assets/templates/filter.
$templateReplacements = [
    'Find/Find.php' => 'high-frame-rate.json',
    'Find/FindAacSbrAudio.php' => 'aac-sbr-audio.json',
    'Find/FindCabacVideo.php' => 'cabac-at-level-4-1.json',
    'Find/FindHighBitrate.php' => 'high-bitrate.json',
    'Find/FindHighFps.php' => 'high-frame-rate.json',
    'Find/FindLargeAudio.php' => 'large-audio-tracks.json',
    'Find/FindLowVideoBitrate.php' => 'low-video-bitrate.json',
    'Find/FindMissingEnglishSubtitles.php' => 'no-english-audio-or-subtitles.json',
    'Find/FindMultipleAudio.php' => 'multiple-audio-tracks.json',
    'Find/FindMultipleAudioTracks.php' => 'multiple-audio-tracks.json',
];

$pairs = [];
foreach (['User' => $replacements, 'System' => $systemReplacements] as $folder => $folderReplacements) {
    foreach ($folderReplacements as $retired => $replacement) {
        $pairs[] = [$folder . '/' . $retired, $appRoot . '/src/Tasks/' . $folder . '/' . $retired, $appRoot . '/src/Tasks/' . $folder . '/' . $replacement];
    }
}
foreach ($templateReplacements as $retired => $template) {
    $pairs[] = ['User/' . $retired, $appRoot . '/src/Tasks/User/' . $retired, $appRoot . '/web/assets/templates/filter/' . $template];
}

$retiredFiles = [];
foreach ($pairs as [$name, $path, $replacementPath]) {
    if (!file_exists($path) && !is_link($path)) {
        continue;
    }
    if (!is_file($path)
        || str_replace('\\', '/', (string) realpath($path)) !== $path
        || is_link($path)
        || !is_file($replacementPath)
        || str_replace('\\', '/', (string) realpath($replacementPath)) !== $replacementPath
        || is_link($replacementPath)
    ) {
        fwrite(STDERR, "Tabularr's program folder was changed by hand, so the upgrade stopped: {$name} cannot be replaced. No files were removed. Reinstall the package to repair the folder.\n");
        exit(1);
    }
    $retiredFiles[] = $path;
}

foreach ($retiredFiles as $path) {
    if ($onlyEmpty) {
        if (@file_put_contents($path, '') === false) {
            fwrite(STDERR, "Task cleanup: cannot empty {$path}.\n");
            exit(1);
        }
        continue;
    }
    if (!@unlink($path)) {
        fwrite(STDERR, "Task cleanup: cannot remove {$path}.\n");
        exit(1);
    }
    fwrite(STDOUT, "Task cleanup: removed {$path}.\n");
}
exit(0);
