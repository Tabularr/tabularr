<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Library\ValueObjects\ScanGates;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\BackUpDatabaseSystemTask;
use App\Tasks\System\CreateSupportExportSystemTask;
use App\Tasks\System\DatabaseOptimizeSystemTask;
use App\Tasks\System\FileCleanupSystemTask;
use App\Tasks\System\FileRestoreSystemTask;
use App\Tasks\System\FinishMediaServerReadsSystemTask;
use App\Tasks\System\FinishRestoresSystemTask;
use App\Tasks\System\InstallExternalToolsSystemTask;
use App\Tasks\System\InstallUpdateSystemTask;
use App\Tasks\System\LibraryListExportSystemTask;
use App\Tasks\System\LibraryScanSystemTask;
use App\Tasks\System\MeasureFolderSizesSystemTask;
use App\Tasks\System\MediaInfoSyncSystemTask;
use App\Tasks\System\PruneHistoryAndLogsSystemTask;
use App\Tasks\System\RebuildMusicCreditsSystemTask;
use App\Tasks\System\RebuildTitleMetadataSystemTask;
use App\Tasks\System\RereadMediaInfoSystemTask;
use App\Tasks\System\RereadReleaseFactsSystemTask;
use App\Tasks\System\SupportLogsExportSystemTask;
use App\Tasks\System\SyncTitleTagsSystemTask;
use App\Tasks\System\UpdateCheckSystemTask;
use App\Tasks\System\UpdateLibraryStatisticsSystemTask;
use App\Tasks\User\Audio\AddAc3TrackFromDtsOrTrueHd;
use App\Tasks\User\Audio\AddStereoAacTrack;
use App\Tasks\User\Audio\ExtractAudio;
use App\Tasks\User\Audio\MarkCommentaryTracks;
use App\Tasks\User\Audio\RemoveNonEnglishAudio;
use App\Tasks\User\Audio\SetUndeterminedAudioLanguages;
use App\Tasks\User\Check\CheckBrowserStreamSkips;
use App\Tasks\User\Check\CheckKeyframeGaps;
use App\Tasks\User\Check\CheckSubtitleLanguages;
use App\Tasks\User\Check\CheckVideoTruncation;
use App\Tasks\User\Convert\ConvertDolbyVisionProfile7To81;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Convert\ConvertToMp4;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Convert\ExtractVideo;
use App\Tasks\User\Convert\Remux;
use App\Tasks\User\Find\FindAbnormalEpisodeBitrate;
use App\Tasks\User\Find\FindAbnormalEpisodeDuration;
use App\Tasks\User\Find\FindAbnormalEpisodeSize;
use App\Tasks\User\Find\FindAudioStartOffsets;
use App\Tasks\User\Find\FindDuplicateEpisodeFiles;
use App\Tasks\User\Find\FindDuplicateMovieFiles;
use App\Tasks\User\Find\FindInterlacedVideos;
use App\Tasks\User\Find\FindLowBitrateForResolution;
use App\Tasks\User\Find\FindMixedAudioLanguage;
use App\Tasks\User\Find\FindMixedReleaseGroups;
use App\Tasks\User\Find\FindMixedResolution;
use App\Tasks\User\Find\FindMixedVideoQuality;
use App\Tasks\User\Find\FindTracksLongerThanVideo;
use App\Tasks\User\Find\FindUntrackedEpisodeFiles;
use App\Tasks\User\Find\FindUpgradableFormatScore;
use App\Tasks\User\Find\FindVideoStartOffsets;
use App\Tasks\User\Find\ShowCustomFormatScore;
use App\Tasks\User\Manage\AcceptStagedOutput;
use App\Tasks\User\Manage\AddReleaseGroupTags;
use App\Tasks\User\Manage\AddStreamingServiceTags;
use App\Tasks\User\Manage\AddToMediaManager;
use App\Tasks\User\Manage\AskConnectionsToRescan;
use App\Tasks\User\Manage\CopyFiles;
use App\Tasks\User\Manage\DeleteTitle;
use App\Tasks\User\Manage\ImportFiles;
use App\Tasks\User\Manage\JoinVideoParts;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Manage\MoveToTrash;
use App\Tasks\User\Manage\RenameFiles;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Tasks\User\Manage\UpdateMediaManagerFileLanguages;
use App\Tasks\User\Manage\UploadFiles;
use App\Tasks\User\Rename\RenameFilesInMediaManager;
use App\Tasks\User\Rename\RenameFromMediaInfo;
use App\Tasks\User\Rename\RenameFromTemplate;
use App\Tasks\User\Rename\RenameTemporaryEpisodeNames;
use App\Tasks\User\Rename\ShortenFilenames;
use App\Tasks\User\Rename\StripSpecialCharacters;
use App\Tasks\User\Rename\SyncTitleFolderName;
use App\Tasks\User\Subtitles\AddSrtFilesFromImageBasedSubtitles;
use App\Tasks\User\Subtitles\AddSrtTrackFromAssOrVtt;
use App\Tasks\User\Subtitles\AddSrtTrackFromImageBasedSubtitles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\ConvertAssToSrt;
use App\Tasks\User\Subtitles\ConvertImageBasedSubtitlesToSrtFiles;
use App\Tasks\User\Subtitles\ConvertImageBasedSubtitlesToSrtTracks;
use App\Tasks\User\Subtitles\ConvertSubtitles;
use App\Tasks\User\Subtitles\ConvertVttToSrt;
use App\Tasks\User\Subtitles\CoverBurnedInSubtitles;
use App\Tasks\User\Subtitles\EditSubtitleFiles;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use App\Tasks\User\Subtitles\FixAssSubtitlePlayback;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use App\Tasks\User\Subtitles\RenameSubtitles;
use App\Tasks\User\Subtitles\SyncEmbeddedSubtitles;
use App\Tasks\User\Subtitles\SyncSubtitleFiles;
use App\Tasks\User\Subtitles\UploadSubtitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * Pins the task catalog that 13 other tests lean on but none exercises:
 * every hardcoded system task is registered under its id, auto-discovered user
 * tasks join the same map, unknown slugs resolve to null, and mutatingTaskKeys()
 * never surfaces a system task (system tasks are always file-safe).
 */
final class TaskRegistryTest extends TestCase
{
    /**
     * A renamed task keeps its key, so a schedule, a preset, or a trigger that names the key
     * still starts it, and its new name and handle are what a person reads and types.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function renamedTasks(): iterable
    {
        yield 'Fix Audio Sync Delay' => ['0add3a7e', 'Fix Audio Sync Delay', 'fix-audio-sync-delay'];
        yield 'Check Actual Subtitle Language' => ['1a61c5be', 'Check Actual Subtitle Language', 'check-actual-subtitle-language'];
        yield 'Export Table View as CSV' => ['09d9afa7', 'Export Table View as CSV', 'export-table-view-as-csv'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('renamedTasks')]
    public function testARenamedTaskKeepsItsKeyUnderItsNewName(string $key, string $label, string $handle): void
    {
        $registry = new TaskRegistry();

        self::assertSame($label, $registry->get($key)?->getLabel());
        self::assertSame($key, $registry->forHandle($handle)?->getKey());
    }

    /**
     * Export Table View as CSV takes the whole table view whatever row or folder Run Task was
     * opened from, so it says so before it starts, because a person who right-clicked one folder
     * expects that folder alone.
     */
    public function testExportTableViewAsCsvSaysItExportsTheWholeViewBeforeItStarts(): void
    {
        $notice = (new TaskRegistry())->get('09d9afa7')?->toArray()['notice'] ?? null;

        self::assertIsArray($notice);
        self::assertSame('info', $notice['type'] ?? null);
        self::assertStringContainsString('every row of the table view', Cast::toString($notice['message'] ?? ''));
        self::assertStringContainsString('not only the folder or the files you clicked', Cast::toString($notice['message'] ?? ''));
    }

    public function testSystemTasksKeepTheirExecutionAndOptionContracts(): void
    {
        $scanIds = [
            TaskKeys::scan('scan'), TaskKeys::scan('scan-and-update'), TaskKeys::scan('deep-scan-and-update'),
            TaskKeys::scan('force-populate-servarr'), TaskKeys::scan('force-read-nfo'), TaskKeys::scan('force-absolute-numbers'), TaskKeys::scan('force-populate-plex'),
            TaskKeys::scan('force-populate-jellyfin'), TaskKeys::scan('force-populate-emby'),
            TaskKeys::scan('force-populate-thetvdb'), TaskKeys::scan('force-populate-themoviedb'), TaskKeys::scan('refresh-metadata-providers'),
        ];
        $extraTypes = [
            TaskKeys::of(RebuildMusicCreditsSystemTask::class) => ['all_music' => 'checkbox'],
            TaskKeys::of(UpdateLibraryStatisticsSystemTask::class) => ['library_id' => 'number'],
            TaskKeys::of(SyncTitleTagsSystemTask::class) => ['dry_run' => 'checkbox', 'refresh_remote' => 'checkbox', 'connection_ids' => 'tag-input'],
            TaskKeys::of(RereadMediaInfoSystemTask::class) => ['target_paths' => 'tag-input'],
            TaskKeys::of(\App\Tasks\System\ReadDetailedMediaInfoSystemTask::class) => ['target_paths' => 'tag-input'],
            TaskKeys::sync('plex') => ['check_files' => 'checkbox', 'enrich_leaves' => 'checkbox'],
            TaskKeys::of(InstallExternalToolsSystemTask::class) => ['package' => 'text'],
            TaskKeys::of(FinishRestoresSystemTask::class) => ['restored_media_file_id' => 'number'],
            TaskKeys::of(FileRestoreSystemTask::class) => ['restore_media_file_id' => 'number'],
            TaskKeys::of(\App\Tasks\System\PurgeScannedDataSystemTask::class) => ['purge_library_id' => 'number', 'purge_path' => 'text', 'purge_orphaned_files' => 'checkbox', 'purge_titles' => 'select', 'purge_title_ids' => 'text', 'then_remove' => 'select', 'remove_key' => 'text'],
            TaskKeys::of(\App\Tasks\System\MarkNewSubtitlesCheckedSystemTask::class) => ['filter' => 'text'],
            TaskKeys::of(\App\Tasks\System\AskSubtitleManagerSystemTask::class) => ['requests' => 'text'],
            TaskKeys::of(\App\Tasks\System\BackupCopyRestoreSystemTask::class) => ['restore_copy_id' => 'number'],
            TaskKeys::of(LibraryListExportSystemTask::class) => ['date' => 'text', 'removed_only' => 'checkbox'],
            TaskKeys::of(\App\Tasks\System\WatchHistorySaveSystemTask::class) => ['connection_ids' => 'tag-input', 'accounts' => 'tag-input', 'keep' => 'number'],
            TaskKeys::of(\App\Tasks\System\WatchHistoryRestoreSystemTask::class) => ['save' => 'text', 'accounts' => 'tag-input', 'title_ids' => 'tag-input', 'clear' => 'checkbox', 'dry_run' => 'checkbox'],
            TaskKeys::of(\App\Tasks\System\SetEpisodeOrderSystemTask::class) => ['connection_ids' => 'tag-input', 'series' => 'tag-input', 'save_first' => 'checkbox', 'put_back' => 'checkbox', 'preserve' => 'tag-input', 'dry_run' => 'checkbox'],
            TaskKeys::of(\App\Tasks\System\LookForNewOrdersSystemTask::class) => ['connection_ids' => 'tag-input', 'series' => 'tag-input'],
            TaskKeys::of(\App\Tasks\System\ExportAsCsvSystemTask::class) => ['view' => 'text', 'view_summary' => 'text'],
            TaskKeys::of(\App\Tasks\System\FindUnrecordedTrashSystemTask::class) => ['found_files' => 'select'],
            TaskKeys::of(\App\Tasks\System\TrashEmptySystemTask::class) => ['trash_search' => 'text', 'trash_source' => 'text', 'trash_task' => 'text', 'trash_selection' => 'text'],
            TaskKeys::of(\App\Tasks\System\CleanUpAfterUpgradesSystemTask::class) => ['upgrades_json' => 'text'],
            TaskKeys::of(\App\Tasks\System\ChangeMediaLocationSystemTask::class) => ['old_prefix' => 'text', 'new_prefix' => 'text', 'library_id' => 'number'],
            TaskKeys::of(RebuildTitleMetadataSystemTask::class) => ['owed_only' => 'checkbox'],
            TaskKeys::of(\App\Tasks\System\RecentChangesSyncSystemTask::class) => ['only_connection' => 'text'],
            TaskKeys::of(\App\Tasks\System\MatcherCalibrationSystemTask::class) => ['level' => 'text', 'name_styles' => 'tag-input', 'scope' => 'text', 'sample_size' => 'number', 'seed' => 'text', 'provider' => 'text', 'rescore_run' => 'number'],
        ];
        $all = $this->registry->all();
        foreach (self::expectedSystemKeys() as $key) {
            $definition = $all[$key];
            self::assertSame(in_array($key, [TaskKeys::of(\App\Tasks\System\CleanUpAfterUpgradesSystemTask::class), TaskKeys::of(FileRestoreSystemTask::class), TaskKeys::of(\App\Tasks\System\BackupCopyRestoreSystemTask::class)], true), $definition->writesFiles(), $key);
            self::assertFalse($definition->canRunParallel(), $key);
            self::assertFalse($definition->allowDuplicateWhileRunning(), $key);
            self::assertSame(1, $definition->getParallelLimit(), $key);
            self::assertTrue($definition->supportsMultiSelect(), $key);
            self::assertSame(in_array($key, [TaskKeys::of(FileCleanupSystemTask::class), TaskKeys::of(MeasureFolderSizesSystemTask::class), TaskKeys::of(\App\Tasks\System\TrashEmptySystemTask::class), TaskKeys::of(\App\Tasks\System\FindTrashFoldersSystemTask::class), TaskKeys::of(\App\Tasks\System\FindUnrecordedTrashSystemTask::class)], true), $definition->readsTrash(), $key);
            $schema = $definition->getOptionsSchema();
            $fields = [];
            foreach ($schema as $field) {
                self::assertIsArray($field);
                self::assertArrayHasKey('key', $field);
                self::assertIsString($field['key']);
                $fields[$field['key']] = $field;
            }
            $types = in_array($key, $scanIds, true)
                ? ['run_all' => 'checkbox', 'library_ids' => 'tag-input', 'memory_limit_mb' => 'number']
                : ($extraTypes[$key] ?? []);
            $types['run_time_limit_seconds'] = 'number';
            self::assertSame(array_keys($types), array_keys($fields), $key);
            foreach ($types as $key => $type) {
                self::assertSame($type, $fields[$key]['type'], $key . ':' . $key);
            }
            self::assertSame(0, $fields['run_time_limit_seconds']['min'], $key);
            self::assertSame('seconds', $fields['run_time_limit_seconds']['unit'], $key);
            if (in_array($key, $scanIds, true)) {
                self::assertFalse($fields['run_all']['showInTaskPicker']);
                self::assertFalse($fields['library_ids']['showInTaskPicker']);
                self::assertSame([
                    'run_all' => false, 'library_ids' => [],
                    'memory_limit_mb' => \App\Config\SettingsRegistry::SYSTEM_SCAN_MEMORY_LIMIT_MB,
                    'run_time_limit_seconds' => \App\Config\SettingsRegistry::SYSTEM_SCAN_RUN_TIME_LIMIT_SECONDS,
                ], $definition->getDefaultOptions(), $key);
            }
        }
        self::assertSame([
            'dry_run' => false, 'refresh_remote' => true, 'connection_ids' => [],
            'run_time_limit_seconds' => \App\Config\SettingsRegistry::SYNC_TITLE_TAGS_RUN_TIME_LIMIT_SECONDS,
        ], $all[TaskKeys::of(SyncTitleTagsSystemTask::class)]->getDefaultOptions());
        self::assertSame([
            'check_files' => false, 'enrich_leaves' => false,
            'run_time_limit_seconds' => \App\Config\SettingsRegistry::SYSTEM_MEDIA_SERVER_SYNC_RUN_TIME_LIMIT_SECONDS,
        ], $all[TaskKeys::sync('plex')]->getDefaultOptions());
        self::assertSame([
            'target_paths' => [],
            'run_time_limit_seconds' => \App\Config\SettingsRegistry::SYSTEM_REREAD_MEDIAINFO_RUN_TIME_LIMIT_SECONDS,
        ], $all[TaskKeys::of(RereadMediaInfoSystemTask::class)]->getDefaultOptions());
    }

    /**
     * Each shipped media server's Update from and Sync tasks read as they did before the
     * catalog built them, with the same id, runner, label, description and options, and each
     * shows the icon its connection type names, which no other task shares.
     *
     * @return iterable<string, array{string, string, string, string, string}>
     */
    public static function shippedMediaServerTasks(): iterable
    {
        yield 'update from plex' => [TaskKeys::scan('force-populate-plex'), \App\Tasks\System\LibraryScanSystemTask::class, 'Get Latest from Plex', 'Plex data is read again in full for every Plex library in scope that overlaps a Tabularr library. No file discovery or MediaInfo runs. Nothing runs when no Plex connection is enabled.', 'fa-server'];
        yield 'update from jellyfin' => [TaskKeys::scan('force-populate-jellyfin'), \App\Tasks\System\LibraryScanSystemTask::class, 'Get Latest from Jellyfin', 'Jellyfin data is read again for every library in scope that overlaps a Tabularr library. No file discovery, MediaInfo, Plex, or Emby work runs.', 'fa-house-signal'];
        yield 'update from emby' => [TaskKeys::scan('force-populate-emby'), \App\Tasks\System\LibraryScanSystemTask::class, 'Get Latest from Emby', 'Emby data is read again for every library in scope that overlaps a Tabularr library. No file discovery, MediaInfo, Plex, or Jellyfin work runs.', 'fa-network-wired'];
        yield 'sync plex' => [TaskKeys::sync('plex'), \App\Tasks\System\MediaServerSyncSystemTask::class, 'Get Latest from All Plex Libraries', 'Metadata is pulled from every enabled Plex connection, and the metadata priority order is reapplied to the titles it covers. No file discovery runs.', 'fa-video'];
        yield 'sync jellyfin' => [TaskKeys::sync('jellyfin'), \App\Tasks\System\MediaServerSyncSystemTask::class, 'Get Latest from All Jellyfin Libraries', 'Metadata is pulled from every enabled Jellyfin connection, and the metadata priority order is reapplied to the titles it covers. No file discovery runs.', 'fa-couch'];
        yield 'sync emby' => [TaskKeys::sync('emby'), \App\Tasks\System\MediaServerSyncSystemTask::class, 'Get Latest from All Emby Libraries', 'Metadata is pulled from every enabled Emby connection, and the metadata priority order is reapplied to the titles it covers. No file discovery runs.', 'fa-ticket'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('shippedMediaServerTasks')]
    public function testEachShippedMediaServerTaskReadsAsItDid(string $key, string $class, string $label, string $description, string $icon): void
    {
        $definition = (new TaskRegistry())->get($key);

        self::assertNotNull($definition);
        self::assertSame(
            [$class, $label, $description, $icon, 'system', TaskDefinition::SCOPE_SYSTEM],
            [$definition->getClassName(), $definition->getLabel(), $definition->getDescription(), $definition->getIcon(), $definition->getCategory(), $definition->getScope()],
        );
    }

    /** Plex's Sync task alone offers the file checks and the episode details, before its time limit. */
    public function testOnlyThePlexSyncOffersItsTwoOptions(): void
    {
        $limit = ['key' => 'run_time_limit_seconds', 'type' => 'number', 'label' => 'Time Limit Per Run', 'description' => 'The task stops after this long. 0 means no limit.', 'min' => 0, 'unit' => 'seconds', 'zero_label' => 'No Limit'];
        $registry = new TaskRegistry();

        $plex = $registry->get(TaskKeys::sync('plex'));
        self::assertNotNull($plex);
        self::assertSame([
            ['key' => 'check_files', 'type' => 'checkbox', 'label' => 'Check Files on Disk', 'description' => 'Plex checks the file of each item on disk, which fills the File Exists and File Accessible columns of its ' . NameMark::of('File') . ' group. This takes longer.'],
            ['key' => 'enrich_leaves', 'type' => 'checkbox', 'label' => 'Fetch Episode Details', 'description' => 'Tabularr asks for the full details of every matched episode or track, which fills the Has Intro Marker and Has Credits Marker columns and checks the file of each. This takes much longer, with one request for every 50 episodes.'],
            $limit,
        ], $plex->getOptionsSchema());
        self::assertSame(['check_files' => false, 'enrich_leaves' => false, 'run_time_limit_seconds' => 7200], $plex->getDefaultOptions());
        foreach ([TaskKeys::sync('jellyfin'), TaskKeys::sync('emby')] as $key) {
            $definition = $registry->get($key);
            self::assertNotNull($definition, $key);
            self::assertSame([$limit], $definition->getOptionsSchema(), $key);
            self::assertSame(['run_time_limit_seconds' => 7200], $definition->getDefaultOptions(), $key);
        }
    }

    public function testMutatingIdsIncludeEveryMutatingDefinitionInCatalogOrder(): void
    {
        $expected = [];
        foreach ($this->registry->all() as $key => $definition) {
            if ($definition->mutatesFiles()) {
                $expected[] = $key;
            }
        }
        self::assertGreaterThan(10, count($expected));
        self::assertSame($expected, $this->registry->mutatingTaskKeys());
    }

    /**
 * The hardcoded system task ids the registry must always publish. Asserted as an
 * exact SET, not a subset. A system task that is registered but missing here fails
 * the build, which is the only thing that forces the picker-eligibility decision
 * below to be made deliberately rather than inherited from the attribute default.
 *
 * @return list<string>
 */
    private static function expectedSystemKeys(): array
    {
        return [
            TaskKeys::of(MediaInfoSyncSystemTask::class),
            TaskKeys::scan('scan'),
            TaskKeys::scan('scan-and-update'),
            TaskKeys::scan('deep-scan-and-update'),
            TaskKeys::scan('force-populate-servarr'),
            TaskKeys::scan('force-read-nfo'),
            TaskKeys::scan('force-absolute-numbers'),
            TaskKeys::of(RereadReleaseFactsSystemTask::class),
            TaskKeys::of(RebuildMusicCreditsSystemTask::class),
            TaskKeys::scan('force-populate-plex'),
            TaskKeys::scan('force-populate-jellyfin'),
            TaskKeys::scan('force-populate-emby'),
            TaskKeys::scan('force-populate-thetvdb'),
            TaskKeys::scan('force-populate-themoviedb'),
            TaskKeys::scan('refresh-metadata-providers'),
            TaskKeys::of(UpdateLibraryStatisticsSystemTask::class),
            TaskKeys::of(RebuildTitleMetadataSystemTask::class),
            TaskKeys::of(\App\Tasks\System\RebuildFileAddedDatesSystemTask::class),
            TaskKeys::of(SyncTitleTagsSystemTask::class),
            TaskKeys::of(RereadMediaInfoSystemTask::class),
            TaskKeys::of(\App\Tasks\System\ReadDetailedMediaInfoSystemTask::class),
            TaskKeys::of(DatabaseOptimizeSystemTask::class),
            TaskKeys::of(PruneHistoryAndLogsSystemTask::class),
            // The filesystem sibling of Prune History and Logs. Out of pickerSystemKeys() for the
            // same reason maintenance is: it is a scheduled chore with no options worth
            // authoring per run, and it is the one that deletes files.
            TaskKeys::of(FileCleanupSystemTask::class),
            // The measuring step of Clean Up Tabularr Data, on its own, behind the "Measure now"
            // button in the Trash section of Settings to Tasks. Out of pickerSystemKeys(): it
            // takes no options, it is not a thing to browse for, and it already has the one
            // button that means it. Offering it from a list would be a second way to start
            // an identical optionless run.
            TaskKeys::of(MeasureFolderSizesSystemTask::class),
            TaskKeys::of(\App\Tasks\System\MatcherCalibrationSystemTask::class),
            TaskKeys::sync('plex'),
            TaskKeys::sync('jellyfin'),
            TaskKeys::sync('emby'),
            TaskKeys::of(FinishMediaServerReadsSystemTask::class),
            // Out of pickerSystemKeys(): its schedule runs it every 15 minutes, and Run Now
            // on Settings, Schedules is the way to start it by hand.
            TaskKeys::of(\App\Tasks\System\RecentChangesSyncSystemTask::class),
            TaskKeys::of(\App\Tasks\System\CleanUpAfterUpgradesSystemTask::class),
            TaskKeys::of(FinishRestoresSystemTask::class),
            // Purge Scanned Data, which Settings, Libraries and Settings, Database start once a
            // person confirms a purge. Out of pickerSystemKeys(): its scope is the library, the
            // path, or the orphaned files the page names.
            TaskKeys::of(\App\Tasks\System\PurgeScannedDataSystemTask::class),
            // Mark as Checked on New Subtitles for a selection too large for the request. Out of
            // pickerSystemKeys(): its option is the page's filters, which only that page can author.
            TaskKeys::of(\App\Tasks\System\MarkNewSubtitlesCheckedSystemTask::class),
            // Read New Subtitles, which the background runner starts once a subtitle is listed.
            // Out of pickerSystemKeys(): a person never needs to start it.
            TaskKeys::of(\App\Tasks\System\ReadNewSubtitlesSystemTask::class),
            // Read Audio for Subtitle Checks, which the background runner starts while a subtitle sync asks
            // for a video's speech. Out of pickerSystemKeys(): a person never needs to start it.
            TaskKeys::of(\App\Tasks\System\ReadSpeechProfilesSystemTask::class),
            // Save Posters, which the background runner starts after a scan that fetched a title whose
            // poster is not saved. Out of pickerSystemKeys(): a person never needs to start it.
            TaskKeys::of(\App\Tasks\System\SavePostersSystemTask::class),
            TaskKeys::of(\App\Tasks\System\AskSubtitleManagerSystemTask::class),
            TaskKeys::of(FileRestoreSystemTask::class),
            TaskKeys::of(\App\Tasks\System\BackupCopyRestoreSystemTask::class),
            // The Delete button on Settings to Trash. Out of pickerSystemKeys(): its options are
            // the page's own filters and selection, which only that page can author.
            TaskKeys::of(\App\Tasks\System\TrashEmptySystemTask::class),
            // Queued at the first start after an upgrade. Out of pickerSystemKeys(): the app starts it when a copy needs it.
            TaskKeys::of(\App\Tasks\System\FindTrashFoldersSystemTask::class),
            TaskKeys::of(BackUpDatabaseSystemTask::class),
            TaskKeys::of(\App\Tasks\System\CompressUpdateBackupsSystemTask::class),
            // The backup's shareable counterpart. The same copy with every credential
            // removed. Out of pickerSystemKeys() for the reason the backup is: it is launched
            // from the button on Settings to Database that explains what it strips and where
            // it lands, and an export offered from a browsable list of things to try would
            // arrive with neither piece of that context.
            TaskKeys::of(CreateSupportExportSystemTask::class),
            // A small sibling for the common case where support needs recent application and
            // startup output, not either database. The Sharing card supplies its scope.
            TaskKeys::of(SupportLogsExportSystemTask::class),
            // Launched by Export Library List on Settings to Backups and after a backup when
            // the setting asks. Out of the picker because its dialog says where the files go
            // and the Library Lists table is where they are downloaded.
            TaskKeys::of(LibraryListExportSystemTask::class),
            TaskKeys::of(\App\Tasks\System\WatchHistorySaveSystemTask::class),
            // The dialog of a save on Settings to Backups, which shows a dry run first. Out of
            // pickerSystemKeys(): only that dialog can name a save, its accounts, and its titles.
            TaskKeys::of(\App\Tasks\System\WatchHistoryRestoreSystemTask::class),
            // Its dialogs, which list what every episode becomes first.
            TaskKeys::of(\App\Tasks\System\SetEpisodeOrderSystemTask::class),
            // The background runner, after a rename to an episode order. Out of pickerSystemKeys(): it
            // has work only while such a run owes watch history.
            TaskKeys::of(\App\Tasks\System\WatchPutBackSystemTask::class),
            // Look for New Orders in the Set Episode Order dialog. Out of pickerSystemKeys(): only that
            // dialog names the connection and the series it looks at.
            TaskKeys::of(\App\Tasks\System\LookForNewOrdersSystemTask::class),
            // Run Task, once after an update, so a library scanned before every series held every
            // episode order catches up.
            TaskKeys::of(\App\Tasks\System\FetchOtherOrdersSystemTask::class),
            // The background runner, after an update that changed how Tabularr matches files to
            // episodes. Out of pickerSystemKeys(): it has work only while a series waits for it.
            TaskKeys::of(\App\Tasks\System\RebuildEpisodeMatchesSystemTask::class),
            // The background runner, after a run that moved files to the trash ended before it
            // recorded them. Out of pickerSystemKeys(): it has work only while such a move is owed.
            TaskKeys::of(\App\Tasks\System\RecordTrashMovesSystemTask::class),
            // The background runner, after a run ended in the middle of a rename. Out of
            // pickerSystemKeys(): it has work only while such a rename is owed.
            TaskKeys::of(\App\Tasks\System\FinishStoppedRenamesSystemTask::class),
            // Run Task, which lists by default and records or deletes when its option asks.
            TaskKeys::of(\App\Tasks\System\FindUnrecordedTrashSystemTask::class),
            // Run Task on the Media page, with the table's view as its target.
            TaskKeys::of(\App\Tasks\System\ExportAsCsvSystemTask::class),
            // Launched only by the Install buttons on Settings to General (and, at setup time,
            // by bin/install-tool.php outside the engine entirely). Deliberately NOT in
            // pickerSystemKeys(): the Run Task modal cannot author its `package` option, so it
            // would offer a run that always means "all three".
            TaskKeys::of(InstallExternalToolsSystemTask::class),
            // Reads the release feed and records what it found. Scheduled daily and behind
            // "Check now" on Settings to Status. Out of the picker because it takes no options
            // and there is already a schedule row and a button for it. A third way to start
            // the same optionless run is surface area, not capability.
            TaskKeys::of(UpdateCheckSystemTask::class),
            // Ends by launching an installer that stops the service it runs in. Never
            // scheduled, and emphatically NOT in the picker: the Run Task modal is a list of
            // things to try, and "restart this server onto a different version" does not
            // belong on a list you browse. The only route to it is the Update button, behind
            // an hx-confirm that names the version.
            TaskKeys::of(InstallUpdateSystemTask::class),
            // Rewrites every stored path under one location. Not in the picker, because it
            // runs from Settings → Libraries, where the preview says what it would change.
            // Deleting a connection or clearing its data starts it.
            TaskKeys::of(\App\Tasks\System\ConnectionDataClearSystemTask::class),
            // Saving a connection's Details to Keep as Standard starts it. Not in the picker,
            // because the connection dialog says how many rows go before it starts.
            TaskKeys::of(\App\Tasks\System\DeleteProviderDetailsSystemTask::class),
            TaskKeys::of(\App\Tasks\System\ChangeMediaLocationSystemTask::class),
        ];
    }

    /**
 * Task class to declared `changeVerb` for every task using the Metadata result
 * profile. See testMetadataProfileTasksAreDeclaredWithTheirVerb().
 */
    private const array METADATA_TASK_VERBS = [
        \App\Tasks\User\Check\RecordFileChecksums::class => 'recorded',
        AddReleaseGroupTags::class                    => 'tagged',
        AddStreamingServiceTags::class                => 'tagged',
        AddToMediaManager::class                 => 'added',
        \App\Tasks\User\Manage\LockTitlesToReleases::class => 'locked',
        \App\Tasks\User\Metadata\ExportArtwork::class => 'updated',
        UpdateMediaManagerFileLanguages::class => 'updated',
        \App\Tasks\User\Metadata\LockMetadataInPlex::class => 'locked',
        \App\Tasks\User\Metadata\RemovePlexmatchFiles::class => 'removed',
        \App\Tasks\User\Metadata\UnlockMetadataInPlex::class => 'unlocked',
        \App\Tasks\User\Metadata\WriteNfoFiles::class => 'written',
        \App\Tasks\User\Metadata\WritePlexmatchFiles::class => 'written',
    ];

    /**
 * Mutation tasks whose generic "modified" would mislead, by class. A new
 * copy/move/rename/convert that keeps the default fails this fence. Tasks that
 * really do modify the file (fix, clean, edit) stay off the list on purpose.
 */
    private const array MUTATION_TASK_VERBS = [
        AcceptStagedOutput::class              => 'accepted',
        AddSrtTrackFromAssOrVtt::class       => 'edited',
        AddSrtTrackFromImageBasedSubtitles::class => 'edited',
        CleanSubtitleFiles::class            => 'cleaned',
        ConvertAssToSrt::class      => 'converted',
        ConvertImageBasedSubtitlesToSrtFiles::class => 'converted',
        ConvertImageBasedSubtitlesToSrtTracks::class => 'converted',
        AddSrtFilesFromImageBasedSubtitles::class => 'converted',
        ConvertSubtitles::class          => 'converted',
        ConvertToMkv::class             => 'converted',
        ConvertToMp4::class             => 'converted',
        ConvertDolbyVisionProfile7To81::class => 'converted',
        ConvertVttToSrt::class      => 'converted',
        CoverBurnedInSubtitles::class => 'covered',
        CopyFiles::class                 => 'copied',
        DeleteTitle::class               => 'deleted',
        EditSubtitleFiles::class         => 'edited',
        \App\Tasks\User\Subtitles\EditEmbeddedSubtitles::class => 'edited',
        \App\Tasks\User\Subtitles\EditSubtitleTracksInStagedFiles::class => 'edited',
        EditTracks::class                => 'edited',
        EmbedSubtitles::class            => 'embedded',
        AddAc3TrackFromDtsOrTrueHd::class => 'edited',
        AddStereoAacTrack::class         => 'edited',
        ExtractAudio::class              => 'extracted',
        MarkCommentaryTracks::class      => 'marked',
        ExtractSubtitles::class          => 'extracted',
        ExtractVideo::class              => 'extracted',
        FixAssSubtitlePlayback::class    => 'remuxed',
        ImportFiles::class              => 'imported',
        JoinVideoParts::class           => 'joined',
        \App\Tasks\User\Manage\MoveEpisodesIntoSeasonFolders::class => 'moved',
        MoveFiles::class                 => 'moved',
        \App\Tasks\User\Manage\RemoveEmptyTitleFolders::class => 'removed',
        \App\Tasks\User\Manage\RemoveReleaseLeftoverFiles::class => 'trashed',
        MoveToTrash::class              => 'trashed',
        \App\Tasks\User\Audio\RemoveAudioTracks::class => 'edited',
        \App\Tasks\User\Convert\RemoveImageTracks::class => 'edited',
        \App\Tasks\User\Subtitles\RemoveSubtitleTracks::class => 'edited',
        RemoveNonEnglishAudio::class     => 'edited',
        SetUndeterminedAudioLanguages::class => 'tagged',
        RemoveNonEnglishSubtitles::class => 'edited',
        Remux::class                 => 'remuxed',
        RenameFromMediaInfo::class      => 'renamed',
        RenameFromTemplate::class       => 'renamed',
        RenameFilesInMediaManager::class => 'renamed',
        RenameFiles::class               => 'renamed',
        RenameSubtitles::class           => 'renamed',
        \App\Tasks\User\Subtitles\SetLanguagesOfUndeterminedSubtitleFiles::class => 'renamed',
        RenameTemporaryEpisodeNames::class                 => 'renamed',
        \App\Tasks\User\Rename\RenameToEpisodeOrder::class  => 'renamed',
        ShortenFilenames::class          => 'renamed',
        SplitMultiEpisodeFile::class   => 'split',
        StripSpecialCharacters::class   => 'renamed',
        SyncEmbeddedSubtitles::class   => 'synced',
        SyncSubtitleFiles::class       => 'synced',
        SyncTitleFolderName::class     => 'renamed',
        \App\Tasks\User\Rename\RenameTitleFoldersFromTemplate::class => 'renamed',
        UploadFiles::class               => 'uploaded',
        UploadSubtitles::class           => 'uploaded',
    ];


    /**
 * Manual system operations the Run Task modal can fully configure.
 *
 * `showInTaskPicker` defaults to true, so a system task that says nothing lands in
 * the modal by default. That is the wrong way round for unattended work, and it is
 * exactly how Sync Title Tags reached the modal unnoticed: it was added
 * after this fence and, because the fence walked expectedSystemKeys() instead of the
 * registry, neither list saw it. Both checks now read the registry itself.
 *
 * @return list<string>
 */
    private static function pickerSystemKeys(): array
    {
        return [
            TaskKeys::scan('scan'),
            TaskKeys::scan('scan-and-update'),
            TaskKeys::scan('deep-scan-and-update'),
            TaskKeys::scan('force-populate-servarr'),
            TaskKeys::scan('force-read-nfo'),
            TaskKeys::scan('force-absolute-numbers'),
            TaskKeys::of(RereadReleaseFactsSystemTask::class),
            TaskKeys::of(RebuildMusicCreditsSystemTask::class),
            TaskKeys::scan('force-populate-plex'),
            TaskKeys::scan('force-populate-jellyfin'),
            TaskKeys::scan('force-populate-emby'),
            TaskKeys::scan('force-populate-thetvdb'),
            TaskKeys::scan('force-populate-themoviedb'),
            TaskKeys::scan('refresh-metadata-providers'),
            // Reordering the metadata priority queues this automatically, but a manual re-run
            // is the recovery path when a merge failed or was skipped as already-active.
            TaskKeys::of(RebuildTitleMetadataSystemTask::class),
            TaskKeys::of(\App\Tasks\System\RebuildFileAddedDatesSystemTask::class),
            // The reconcile task has no dedicated launch surface. A schedule or this modal
            // are the only ways to run it. And it is declared safe to run at any time.
            TaskKeys::of(SyncTitleTagsSystemTask::class),
            TaskKeys::of(RereadMediaInfoSystemTask::class),
            TaskKeys::of(\App\Tasks\System\ReadDetailedMediaInfoSystemTask::class),
            // An update queues it, and this modal is how a person compresses a backup whose run
            // they stopped, before the next update does.
            TaskKeys::of(\App\Tasks\System\CompressUpdateBackupsSystemTask::class),
            // It only reads the media servers, and its options are all there is to choose.
            TaskKeys::of(\App\Tasks\System\WatchHistorySaveSystemTask::class),
            // Its only launch surface: a person runs it once after an update, and a scan fetches
            // the orders of each series it finds.
            TaskKeys::of(\App\Tasks\System\FetchOtherOrdersSystemTask::class),
            // Its only launch surface until Settings, Trash has a button for it. It lists unless
            // a person picks Record in Trash or Delete.
            TaskKeys::of(\App\Tasks\System\FindUnrecordedTrashSystemTask::class),
            // Its target is the media table's view, which only this modal on the Media page
            // can name, so it has no other launch surface.
            TaskKeys::of(\App\Tasks\System\ExportAsCsvSystemTask::class),
        ];
    }

    private TaskRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new TaskRegistry();
    }

    public function testUnlimitedSystemLimitsExplainTheirLibraryGrowth(): void
    {
        $class = new \ReflectionClass(\App\Config\SettingsRegistry::class);
        foreach (['SYSTEM_SCAN_RUN_TIME_LIMIT_SECONDS', 'SYSTEM_MEDIAINFO_SYNC_RUN_TIME_LIMIT_SECONDS', 'SYSTEM_REREAD_MEDIAINFO_RUN_TIME_LIMIT_SECONDS'] as $name) {
            $constant = $class->getReflectionConstant($name);
            self::assertNotFalse($constant);
            self::assertSame(0, $constant->getValue());
            $comment = $constant->getDocComment();
            self::assertIsString($comment);
            self::assertStringContainsString('Run time grows with the library.', $comment);
        }
    }

    /** Read Detailed MediaInfo is the one task that takes no place under Max Parallel Workers. */
    /**
     * Only the three background reads, Rebuild Episode Matches, which Tabularr starts by itself
     * after an update, and Save Posters, which it starts after a scan, run beside every task, so none
     * takes a worker a person's task waits for.
     */
    public function testOnlyTheBackgroundReadsRunBesideEveryTask(): void
    {
        self::assertSame(
            ['344efb6d', TaskKeys::of(\App\Tasks\System\ReadNewSubtitlesSystemTask::class), TaskKeys::of(\App\Tasks\System\ReadSpeechProfilesSystemTask::class), TaskKeys::of(\App\Tasks\System\RebuildEpisodeMatchesSystemTask::class), TaskKeys::of(\App\Tasks\System\SavePostersSystemTask::class)],
            $this->registry->keysBesideEveryTask(),
        );
    }

    /** Ask Connections to Rescan is the one task that runs its deferred titles again itself, in the run that waits for them. */
    public function testOnlyAskConnectionsToRescanRetriesItsDeferredFilesItself(): void
    {
        self::assertSame([TaskKeys::of(AskConnectionsToRescan::class)], $this->registry->keysThatRetryDeferredFiles());
    }

    public function testAllReturnsMapKeyedByKey(): void
    {
        $all = $this->registry->all();

        self::assertNotEmpty($all);
        foreach ($all as $key => $definition) {
            self::assertInstanceOf(TaskDefinition::class, $definition);
            self::assertSame($key, $definition->getKey());
        }
    }

    public function testAllSystemTasksAreRegistered(): void
    {
        $all = $this->registry->all();

        foreach (self::expectedSystemKeys() as $key) {
            self::assertArrayHasKey($key, $all, "Missing system task '$key'");
            self::assertTrue($all[$key]->isSystemTask(), "'$key' should be system-scoped");
        }

        // Set equality, not containment: a newly registered system task that nobody
        // listed here must fail, because the next test derives the modal's system
        // catalog from this same registry and a silent addition defaults to visible.
        self::assertSame(
            self::expectedSystemKeys(),
            $this->registeredSystemKeys(),
            'A system task was added or removed. Update expectedSystemKeys(), and decide'
            . ' explicitly whether it belongs in the Run Task modal (pickerSystemKeys()).',
        );
    }

    /**
 * The Metadata profile exists because a task whose change lands on Servarr or a
 * sidecar reported as an Inspection. "1 file processed" for a run that pinned
 * two tags (job #283). The fence is set equality in both directions:
 *
 * - a task that starts recording metadata facts but keeps Inspection stays
 * invisible on the dashboard, which is the original bug returning;
 * - a task that declares Metadata without a real `changeVerb` gets the generic
 * "updated", which is the wording decision nobody made.
 *
 * Derived from the registry itself, never from a hand-kept copy of it.
 */
    public function testMetadataProfileTasksAreDeclaredWithTheirVerb(): void
    {
        $actual = [];
        foreach ($this->registry->all() as $definition) {
            if ($definition->getResultProfile() === TaskResultProfile::Metadata) {
                $actual[$definition->getClassName()] = $definition->getChangeVerb();
            }
        }
        ksort($actual);
        $expected = self::METADATA_TASK_VERBS;
        ksort($expected);

        self::assertSame(
            $expected,
            $actual,
            'A task adopted or dropped the Metadata result profile. Update'
            . ' METADATA_TASK_VERBS, and give a new one a verb that says what it did'
            . ' ("tagged", "written") rather than the generic default.',
        );
    }

    /**
 * Mutation tasks whose change is not a content rewrite must declare a verb.
 * Derived from the registry: anything whose resolved changeVerb is not
 * "modified" has to be listed here, so a new copy-like task cannot ship
 * saying "modified" and a listed task cannot silently drop its override.
 */
    public function testMutationProfileTasksDeclareASpecificVerbWhenModifiedWouldMislead(): void
    {
        $actual = [];
        foreach ($this->registry->all() as $definition) {
            if ($definition->getResultProfile() !== TaskResultProfile::Mutation) {
                continue;
            }
            $verb = $definition->getChangeVerb();
            if ($verb !== 'modified') {
                $actual[$definition->getClassName()] = $verb;
            }
        }
        ksort($actual);
        $expected = self::MUTATION_TASK_VERBS;
        ksort($expected);

        self::assertSame(
            $expected,
            $actual,
            'A Mutation task overrode (or dropped) its changeVerb. Update'
            . ' MUTATION_TASK_VERBS. Copy/move/rename/convert should say what they'
            . ' did; a task that really modifies the file should keep "modified".',
        );
    }

    /**
 * processedVerb stays "processed" unless a task deliberately overrides it.
 * An accidental override would make a running job claim work it has not done
 * ("12 of 100 copied" while still copying).
 */
    public function testProcessedVerbOverridesAreExplicit(): void
    {
        $actual = [];
        foreach ($this->registry->all() as $key => $definition) {
            if ($definition->getProcessedVerb() !== TaskResultWording::forProfile($definition->getResultProfile())->processed) {
                $actual[$key] = $definition->getProcessedVerb();
            }
        }

        self::assertSame(
            // List Library File History settles each file as it lists it, so "listed" is true mid-run.
            ['f40cb90c' => 'listed'],
            $actual,
            'A task overrode processedVerb. Add it here so that wording is a decision,'
            . ' and do not use the accomplishment verb — active progress would lie.',
        );
    }

    /**
 * Inspection means STRICTLY read-only. These are the remaining honest inspections. The
 * two rescans write nothing themselves and only ask another application to look again.
 * If one of them ever starts writing, it belongs in the list above, and this assertion is
 * what makes that a build failure rather than a silent under-report.
 */
    public function testInspectionProfileStaysReadOnly(): void
    {
        $actual = [];
        foreach ($this->registry->all() as $definition) {
            if ($definition->getResultProfile() === TaskResultProfile::Inspection) {
                $actual[] = $definition->getClassName();
            }
        }
        sort($actual);

        self::assertSame(
            [ShowCustomFormatScore::class, AskConnectionsToRescan::class],
            $actual,
            'Inspection is for tasks that only read. A task that writes anything —'
            . ' a tag, a field, a sidecar — reports its work through the Metadata'
            . ' profile instead.',
        );
    }


    /**
 * Every system task is registered as strictly serial. Not parallel, no duplicate
 * while running, a parallel limit of one. And until this test existed nothing held
 * that. The registry hand-writes the three positional flags for all
 * {@see expectedSystemKeys()} of them, so each was ~70 identical one-character edits
 * away from admitting a second concurrent copy of itself, with the whole suite green.
 *
 * The consequence is not a style problem. These tasks are the ones that rewrite
 * shared state rather than one file: two Optimize Databases runs are two VACUUMs on
 * one SQLite file, two Library Scan runs are two reconcilers racing the same tables,
 * and two Install Update runs are two installers on
 * one tree. The launch gates read exactly these three values
 * ({@see \App\Tasks\Execution\QueuedJobGate}). There is no second guard behind them.
 *
 * A new system task that genuinely can run beside itself is welcome to say so, but it
 * has to say so HERE first, deliberately, rather than by editing one `false`.
 */
    public function testEverySystemTaskIsRegisteredStrictlySerial(): void
    {
        $definitions = (new TaskRegistry())->all();

        foreach (self::expectedSystemKeys() as $key) {
            $definition = $definitions[$key] ?? null;
            self::assertNotNull($definition, $key . ' is not registered');

            self::assertFalse(
                $definition->canRunParallel(),
                $key . ' must not run in parallel with itself — system tasks rewrite shared state.',
            );
            self::assertFalse(
                $definition->allowDuplicateWhileRunning(),
                $key . ' must not admit a second copy while one is running.',
            );
            self::assertSame(
                1,
                $definition->getParallelLimit(),
                $key . ' must cap its concurrency at one.',
            );
        }
    }

    /**
 * No system task offers Undo. `offersUndo` says the task monitor undoes a run, as it
 * does a rename's, and there is nothing to undo here: a scan, a VACUUM, a backup and
 * an update apply record no move list. An Undo on one of them would either do nothing
 * or do something nobody can predict.
 */
    public function testNoSystemTaskOffersAnUndo(): void
    {
        $definitions = (new TaskRegistry())->all();

        foreach (self::expectedSystemKeys() as $key) {
            $definition = $definitions[$key] ?? null;
            self::assertNotNull($definition, $key . ' is not registered');
            self::assertFalse($definition->offersUndo(), $key . ' has nothing to restore.');
        }
    }

    /** Each system task declares a run limit. Library-sized work defaults to unlimited. */
    public function testEverySystemTaskDeclaresItsOwnRunTimeLimit(): void
    {
        $definitions = (new TaskRegistry())->all();

        foreach (self::expectedSystemKeys() as $key) {
            $definition = $definitions[$key] ?? null;
            self::assertNotNull($definition, $key . ' is not registered');

            $schemaKeys = [];
            foreach ($definition->getOptionsSchema() as $field) {
                $schemaKeys[] = is_array($field) ? Cast::toString($field['key'] ?? '') : '';
            }

            self::assertContains('run_time_limit_seconds', $schemaKeys, $key . ' does not offer a run time limit.');

            $defaults = $definition->getDefaultOptions();
            self::assertArrayHasKey('run_time_limit_seconds', $defaults, $key . ' offers a run time limit with no default.');
            $unlimited = in_array($key, [TaskKeys::of(\App\Tasks\System\ConnectionDataClearSystemTask::class), TaskKeys::of(\App\Tasks\System\DeleteProviderDetailsSystemTask::class), TaskKeys::scan('scan'), TaskKeys::scan('scan-and-update'), TaskKeys::scan('deep-scan-and-update'), TaskKeys::scan('force-populate-servarr'), TaskKeys::scan('force-read-nfo'), TaskKeys::scan('force-absolute-numbers'), TaskKeys::scan('force-populate-plex'), TaskKeys::scan('force-populate-jellyfin'), TaskKeys::scan('force-populate-emby'), TaskKeys::scan('force-populate-thetvdb'), TaskKeys::scan('force-populate-themoviedb'), TaskKeys::scan('refresh-metadata-providers'), TaskKeys::of(MediaInfoSyncSystemTask::class), TaskKeys::of(RereadMediaInfoSystemTask::class), TaskKeys::of(\App\Tasks\System\ReadDetailedMediaInfoSystemTask::class), TaskKeys::of(\App\Tasks\System\ChangeMediaLocationSystemTask::class), TaskKeys::of(FileRestoreSystemTask::class), TaskKeys::of(\App\Tasks\System\MarkNewSubtitlesCheckedSystemTask::class), TaskKeys::of(\App\Tasks\System\ReadNewSubtitlesSystemTask::class), TaskKeys::of(\App\Tasks\System\ReadSpeechProfilesSystemTask::class), TaskKeys::of(\App\Tasks\System\SavePostersSystemTask::class), TaskKeys::of(\App\Tasks\System\AskSubtitleManagerSystemTask::class), TaskKeys::of(\App\Tasks\System\BackupCopyRestoreSystemTask::class), TaskKeys::of(\App\Tasks\System\TrashEmptySystemTask::class), TaskKeys::of(\App\Tasks\System\FindTrashFoldersSystemTask::class), TaskKeys::of(\App\Tasks\System\CompressUpdateBackupsSystemTask::class), TaskKeys::of(\App\Tasks\System\MatcherCalibrationSystemTask::class), TaskKeys::of(\App\Tasks\System\PurgeScannedDataSystemTask::class), TaskKeys::of(\App\Tasks\System\FinishStoppedRenamesSystemTask::class), TaskKeys::of(\App\Tasks\System\InstallExternalToolsSystemTask::class), TaskKeys::of(\App\Tasks\System\InstallUpdateSystemTask::class)], true);
            self::assertSame($unlimited, Cast::toInt($defaults['run_time_limit_seconds']) === 0, $key);
            self::assertGreaterThanOrEqual(0, Cast::toInt($defaults['run_time_limit_seconds']));
        }
    }

    /**
     * Optimize Databases vacuums every database, and no other process can write one while it
     * does. On 2026-11-27 Get Recent Changes from Managers and Servers started six minutes into a vacuum and never moved
     * again, and the scans behind it waited. Every other task now waits while Optimize Databases
     * runs, and Optimize Databases waits for the tasks that run when it is due.
     */
    public function testOptimizeDatabasesConflictsWithEveryOtherTask(): void
    {
        $all = $this->registry->all();
        $optimize = TaskKeys::of(\App\Tasks\System\DatabaseOptimizeSystemTask::class);
        self::assertContains(TaskKeys::of(\App\Tasks\System\RecentChangesSyncSystemTask::class), array_keys($all));

        foreach ($all as $key => $definition) {
            if ($key === $optimize) {
                continue;
            }
            self::assertContains($key, $this->registry->conflictingTaskKeys($all[$optimize]), $definition->getLabel());
            self::assertContains($optimize, $this->registry->conflictingTaskKeys($definition), $definition->getLabel());
        }
        self::assertNotContains($optimize, $this->registry->conflictingTaskKeys($all[$optimize]));
    }

    public function testOnlyManuallyUsefulSystemTasksArePickerEligible(): void
    {
        $all = $this->registry->all();
        $actual = [];
        foreach ($this->registeredSystemKeys() as $key) {
            if ($all[$key]->isTaskPickerEligible()) {
                $actual[] = $key;
            }
        }

        self::assertSame(
            self::pickerSystemKeys(),
            $actual,
            'The Run Task modal\'s system-task catalog changed. showInTaskPicker'
            . ' defaults to true, so an unlisted task here is usually one that was never'
            . ' asked the question — see docs/TASK_ENGINE.md "Run Task modal eligibility".',
        );
        self::assertFalse($all[TaskKeys::of(PruneHistoryAndLogsSystemTask::class)]->isTaskPickerEligible());
        self::assertFalse($all[TaskKeys::of(DatabaseOptimizeSystemTask::class)]->isTaskPickerEligible());
    }

    /**
 * The system ids the registry actually publishes, in registration order.
 *
 * @return list<string>
 */
    private function registeredSystemKeys(): array
    {
        $keys = [];
        foreach ($this->registry->all() as $key => $definition) {
            if ($definition->isSystemTask()) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * A Run Task system task that reads no file or folder its launch names declares what it
     * covers, so Run Task asks for no folders, and one that reads its targets declares nothing.
     * A task whose target is the table's view has its own flag.
     */
    public function testEveryPickerSystemTaskThatReadsNoTargetDeclaresWhatItCovers(): void
    {
        foreach ($this->registry->all() as $key => $definition) {
            if (!$definition->isSystemTask() || !$definition->isTaskPickerEligible() || $definition->targetsTableView()) {
                continue;
            }
            $class = $definition->getClassName();
            self::assertTrue(class_exists($class), $class);
            $file = (new \ReflectionClass($class))->getFileName();
            self::assertIsString($file);
            // Every scan runs as LibraryScanSystemTask, which reads its targets, but the scan of Get
            // Recent Changes from Metadata Providers runs only the providers' Refresh pass, which
            // reads each change feed and asks for no title at the run's folders.
            $readsTargets = preg_match('/->(getTargetPaths|getPrimaryPath|getMediaFileId|getPlan)\(/', (string) file_get_contents($file)) === 1
                && $definition->getScanPreset() !== ScanGates::REFRESH_METADATA_PROVIDERS;
            self::assertSame(
                !$readsTargets,
                $definition->fixedTarget() !== '',
                $definition->getLabel() . ' (' . $key . ') ' . ($readsTargets ? 'reads its targets, so it declares no fixedTarget.' : 'reads no target, so it declares the fixedTarget Run Task names.'),
            );
        }
    }

    public function testPlanDrivenFileOperationsAreNotPickerEligible(): void
    {
        $all = $this->registry->all();

        // `import-files` belongs here for a reason the other three do not have: its plan
        // carries the move-or-copy choice, and the generic modal has no control for it. A
        // task-picker-eligible import would offer a launch with no answer to "does this
        // delete my originals?". See ImportPlan on why that question has no default.
        foreach ([TaskKeys::of(MoveFiles::class), TaskKeys::of(CopyFiles::class), TaskKeys::of(RenameFiles::class), TaskKeys::of(ImportFiles::class), TaskKeys::of(UploadFiles::class)] as $key) {
            self::assertArrayHasKey($key, $all);
            self::assertTrue($all[$key]->requiresPlan());
            self::assertFalse($all[$key]->isTaskPickerEligible());
        }
    }

    public function testFindersWithComputedResultsOrAdditionalInspectionStayInThePicker(): void
    {
        foreach ([
            TaskKeys::of(FindAbnormalEpisodeSize::class), TaskKeys::of(FindAbnormalEpisodeBitrate::class),
            TaskKeys::of(FindAbnormalEpisodeDuration::class), TaskKeys::of(FindMixedAudioLanguage::class),
            TaskKeys::of(FindMixedReleaseGroups::class), TaskKeys::of(FindMixedResolution::class), TaskKeys::of(FindMixedVideoQuality::class),
            TaskKeys::of(FindTracksLongerThanVideo::class), TaskKeys::of(CheckSubtitleLanguages::class),
            TaskKeys::of(FindAudioStartOffsets::class), TaskKeys::of(FindVideoStartOffsets::class), TaskKeys::of(CheckVideoTruncation::class), TaskKeys::of(CheckKeyframeGaps::class),
            TaskKeys::of(CheckBrowserStreamSkips::class),
            TaskKeys::of(FindUntrackedEpisodeFiles::class), TaskKeys::of(FindUpgradableFormatScore::class),
            TaskKeys::of(FindLowBitrateForResolution::class), TaskKeys::of(FindInterlacedVideos::class),
            TaskKeys::of(FindDuplicateEpisodeFiles::class), TaskKeys::of(FindDuplicateMovieFiles::class),
        ] as $key) {
            $definition = $this->registry->get($key);
            self::assertNotNull($definition);
            self::assertTrue($definition->isTaskPickerEligible(), $key);
        }
    }

    public function testUserTasksAreDiscoveredAlongsideSystemTasks(): void
    {
        $all = $this->registry->all();

        $userIds = array_filter(
            array_keys($all),
            static fn(string $key): bool => !$all[$key]->isSystemTask(),
        );

        // The src/Tasks/User directory holds dozens of #[Task] classes; the scanner
        // must fold them into the same catalog, so user tasks outnumber system.
        self::assertGreaterThan(count(self::expectedSystemKeys()), count($userIds));
    }

    public function testGetReturnsSameDefinitionAsAll(): void
    {
        $definition = $this->registry->get(TaskKeys::scan('scan'));

        self::assertNotNull($definition);
        self::assertSame(TaskKeys::scan('scan'), $definition->getKey());
        // all() rebuilds definitions per call, so compare by value, not identity.
        self::assertEquals($this->registry->all()[TaskKeys::scan('scan')], $definition);
    }

    /**
     * A stored row of a retired task shows a readable name that says the task is retired, and
     * starts nothing, whether it is launched by its key, by the handle its key was issued to, or
     * by the handle of its readable name.
     */
    public function testFindMultipleAudioTracksIsRetiredAndSaysSoWhereverItIsNamed(): void
    {
        self::assertTrue($this->registry->isRetired('8b06341c'));
        self::assertSame('Find Multiple Audio Tracks (Retired)', $this->registry->nameOf('8b06341c'));
        self::assertSame('Find Multiple Audio Tracks is no longer a task.', $this->registry->retiredRefusal('8b06341c'));
        self::assertSame('Find Multiple Audio Tracks is no longer a task.', $this->registry->retiredRefusal('find-multiple-audio-tracks'));
    }

    public function testARetiredKeyShowsAReadableRetiredNameAndRefusesALaunch(): void
    {
        foreach (TaskRegistry::RETIRED_KEYS as $key => $issued) {
            $name = $this->registry->retiredName($key);
            self::assertNull($this->registry->get($key), $key);
            self::assertTrue($this->registry->isRetired($key), $key);
            self::assertMatchesRegularExpression('/^[A-Z][A-Za-z]*(?: [A-Za-z]+)*$/', $name, 'a retired task has a readable name, not a handle');
            self::assertDoesNotMatchRegularExpression('/\bRescan\s+in\b/', $name, 'ScanActionNamesTest refuses that spelling');
            self::assertSame($name . ' (Retired)', $this->registry->labelFor($key));
            self::assertSame($name . ' (Retired)', $this->registry->nameOf($key));
            self::assertSame($name . ' is no longer a task.', $this->registry->retiredRefusal($key));
            self::assertSame($name . ' is no longer a task.', $this->registry->retiredRefusal(TaskDefinition::handleOf($issued)));
            self::assertSame($name . ' is no longer a task.', $this->registry->retiredRefusal(TaskDefinition::handleOf($name)));
        }
        self::assertSame('Ask Media Servers to Rescan (Retired)', $this->registry->nameOf('3cde026f'));
        self::assertSame('', $this->registry->retiredName('ffffffff'));
        $current = $this->registry->forClass(FindTracksLongerThanVideo::class);
        self::assertNotNull($current);
        self::assertFalse($this->registry->isRetired($current->getKey()));
        self::assertNull($this->registry->retiredRefusal($current->getKey()));
        self::assertNull($this->registry->retiredRefusal($current->handle()));
        self::assertSame($current->getLabel(), $this->registry->nameOf($current->getKey()));
        self::assertSame('ffffffff', $this->registry->nameOf('ffffffff'), 'a key no task ever had is its own name');
        self::assertSame('', $this->registry->labelFor('ffffffff'));
        self::assertNull($this->registry->retiredRefusal('ffffffff'));
    }

    public function testGetFindsTheTaskThatDeclaresTheKey(): void
    {
        foreach ($this->registry->all() as $key => $definition) {
            self::assertSame($key, $this->registry->get($definition->getKey())?->getKey());
        }
        self::assertNull($this->registry->get('ffffffff'));
        self::assertNull($this->registry->get(''));
    }

    public function testForClassFindsTheOneTaskAClassRuns(): void
    {
        $find = $this->registry->forClass(FindTracksLongerThanVideo::class);
        self::assertNotNull($find);
        self::assertSame(FindTracksLongerThanVideo::class, $find->getClassName());
        self::assertSame($find->getKey(), $this->registry->keyFor(FindTracksLongerThanVideo::class));
        self::assertNull($this->registry->forClass(LibraryScanSystemTask::class), 'the scan family runs one class under several keys');
        self::assertSame('', $this->registry->keyFor(LibraryScanSystemTask::class));
        self::assertNull($this->registry->forClass(self::class));
    }

    public function testForClassRefusesAClassThatRunsSeveralTasks(): void
    {
        self::assertNull($this->registry->forClass(\App\Tasks\System\LibraryScanSystemTask::class));
        self::assertNull($this->registry->forClass(\App\Tasks\System\MediaServerSyncSystemTask::class));
    }

    public function testNoTwoLabelsShareAHandle(): void
    {
        $owners = [];
        foreach ($this->registry->all() as $key => $definition) {
            $owners[$definition->handle()][] = $key;
        }

        self::assertSame([], array_filter($owners, static fn(array $keys): bool => count($keys) > 1));
    }

    public function testForHandleFindsTheTaskByItsLabel(): void
    {
        self::assertSame(TaskKeys::scan('scan-and-update'), $this->registry->forHandle('scan-update')?->getKey());
        self::assertNull($this->registry->forHandle('Scan & Update'));
    }

    public function testGetUnknownSlugReturnsNull(): void
    {
        self::assertNull($this->registry->get('no-such-task-slug'));
        self::assertNull($this->registry->get(''));
    }

    public function testMutatingTaskKeysExcludeEverySystemTask(): void
    {
        $mutating = $this->registry->mutatingTaskKeys();

        foreach (self::expectedSystemKeys() as $key) {
            self::assertNotContains($key, $mutating, "System task '$key' must never gate on per-file locks");
        }
    }

    public function testMutatingTaskKeysAreNonEmptyAndAllMutate(): void
    {
        $mutating = $this->registry->mutatingTaskKeys();
        $all = $this->registry->all();

        self::assertNotEmpty($mutating);
        foreach ($mutating as $key) {
            self::assertTrue($all[$key]->mutatesFiles(), "'$key' is listed as mutating but does not mutate");
        }
    }

    /**
     * The media manager deletes the file by the name it knew before the task renamed it and
     * writes its upgrade under a name of its own, which WebhookUpgradeCleanup requires to differ
     * from the renamed file, so the description must not say the upgrade takes the earlier name.
     */
    public function testCleanUpAfterUpgradesSaysTheMediaManagerDeletesTheEarlierName(): void
    {
        $definition = (new TaskRegistry())->get('82dce7a0');
        self::assertNotNull($definition);
        self::assertStringNotContainsString('writes the upgrade under', $definition->getDescription());
        self::assertStringContainsString('deletes the file only by the name it had before the task renamed it', $definition->getDescription());
    }

    /**
     * Finish Restores asks the media managers and the media servers to scan, through
     * LibraryChangeBroadcaster::afterCopy(), and runs no scan of Tabularr's own.
     */
    public function testFinishRestoresNamesTheServicesItAsksToScan(): void
    {
        $definition = (new TaskRegistry())->get('8e1ef84d');
        self::assertNotNull($definition);
        self::assertSame(FinishRestoresSystemTask::class, $definition->getClassName());
        self::assertStringStartsWith('Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby are asked to scan each restored file again', $definition->getDescription());
    }
}
