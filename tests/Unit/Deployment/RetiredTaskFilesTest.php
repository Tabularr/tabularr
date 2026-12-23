<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Installation cleanup removes retired source files before task discovery. */
final class RetiredTaskFilesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testUpgradeRemovesOldSubtitleTasksAndKeepsApplicationData(): void
    {
        $root = $this->createTemporaryDirectory('retired-task-upgrade');
        $this->writeTask($root, 'Subtitles/FixVideoSubtitles.php', '<?php class FixVideoSubtitles {}');
        $this->writeTask($root, 'Subtitles/FixSubtitles.php', '<?php class FixSubtitles {}');
        $this->writeTask($root, 'Subtitles/FixEmbeddedSubtitles.php', '<?php class FixEmbeddedSubtitles {}');
        $this->writeTask($root, 'Subtitles/FixSubtitleFiles.php', '<?php class FixSubtitleFiles {}');
        $this->writeTask($root, 'Subtitles/KeepThisTask.php', '<?php class KeepThisTask {}');
        mkdir($root . '/data');
        file_put_contents($root . '/data/config.json', 'user configuration');
        file_put_contents($root . '/data/tabularr.db', 'user database');

        self::assertSame(0, $this->clean($root));
        self::assertFileDoesNotExist($root . '/src/Tasks/User/Subtitles/FixVideoSubtitles.php');
        self::assertFileDoesNotExist($root . '/src/Tasks/User/Subtitles/FixSubtitles.php');
        self::assertFileExists($root . '/src/Tasks/User/Subtitles/FixEmbeddedSubtitles.php');
        self::assertFileExists($root . '/src/Tasks/User/Subtitles/FixSubtitleFiles.php');
        self::assertFileExists($root . '/src/Tasks/User/Subtitles/KeepThisTask.php');
        self::assertSame('user configuration', file_get_contents($root . '/data/config.json'));
        self::assertSame('user database', file_get_contents($root . '/data/tabularr.db'));
        self::assertSame(0, $this->clean($root));
    }

    public function testIncompleteUpgradePreservesEveryRetiredFile(): void
    {
        $root = $this->createTemporaryDirectory('retired-task-incomplete');
        $this->writeTask($root, 'Subtitles/FixVideoSubtitles.php', 'old embedded task');
        $this->writeTask($root, 'Subtitles/FixEmbeddedSubtitles.php', 'new embedded task');
        $this->writeTask($root, 'Subtitles/FixSubtitles.php', 'old sidecar task');

        self::assertSame(1, $this->clean($root));
        self::assertSame('old embedded task', file_get_contents($root . '/src/Tasks/User/Subtitles/FixVideoSubtitles.php'));
        self::assertSame('old sidecar task', file_get_contents($root . '/src/Tasks/User/Subtitles/FixSubtitles.php'));
    }

    public function testMovedAudioTaskDoesNotRemainInBothCategories(): void
    {
        $root = $this->createTemporaryDirectory('retired-task-audio');
        $this->writeTask($root, 'Fix/FixAudioDelay.php', 'old location');
        $this->writeTask($root, 'Audio/FixAudioDelay.php', 'new location');

        self::assertSame(0, $this->clean($root));
        self::assertFileDoesNotExist($root . '/src/Tasks/User/Fix/FixAudioDelay.php');
        self::assertSame('new location', file_get_contents($root . '/src/Tasks/User/Audio/FixAudioDelay.php'));
    }

    public function testTheCheckTasksDoNotRemainUnderTheirFormerCategories(): void
    {
        $root = $this->createTemporaryDirectory('retired-task-check');
        foreach ([
            'Fix/CheckVideoIntegrity.php' => 'Check/CheckVideoIntegrity.php',
            'Find/FindTruncated.php' => 'Check/CheckVideoTruncation.php',
            'Find/FindMislabeledSubtitleLanguages.php' => 'Check/CheckSubtitleLanguages.php',
        ] as $retired => $replacement) {
            $this->writeTask($root, $retired, 'old location');
            $this->writeTask($root, $replacement, 'new location');
        }

        self::assertSame(0, $this->clean($root));
        self::assertFileDoesNotExist($root . '/src/Tasks/User/Fix/CheckVideoIntegrity.php');
        self::assertFileDoesNotExist($root . '/src/Tasks/User/Find/FindTruncated.php');
        self::assertFileDoesNotExist($root . '/src/Tasks/User/Find/FindMislabeledSubtitleLanguages.php');
        self::assertSame('new location', file_get_contents($root . '/src/Tasks/User/Check/CheckSubtitleLanguages.php'));
    }

    /**
     * The moves and renames since the task keys, each with the file that replaces it and the
     * folder of src/Tasks both are in.
     *
     * @return iterable<string, array{0: string, 1: string, 2?: string}>
     */
    public static function renamedTasks(): iterable
    {
        yield 'Accept Staged Output' => ['Manage/AcceptStaged.php', 'Manage/AcceptStagedOutput.php'];
        yield 'Ask Connections to Rescan, media managers' => ['Manage/RescanInMediaManager.php', 'Manage/AskConnectionsToRescan.php'];
        yield 'Ask Connections to Rescan, media servers' => ['Manage/RescanInMediaServers.php', 'Manage/AskConnectionsToRescan.php'];
        yield 'Check Browser Stream Skips' => ['Check/CheckPlexWebSkips.php', 'Check/CheckBrowserStreamSkips.php'];
        yield 'Write Artwork Files' => ['Manage/ExportArtwork.php', 'Metadata/ExportArtwork.php'];
        yield 'Find Abnormal Episode Duration' => ['Find/FindAbnormalEpisodeTime.php', 'Find/FindAbnormalEpisodeDuration.php'];
        yield 'Lock Titles and Summaries in Plex' => ['Metadata/LockMetadata.php', 'Metadata/LockMetadataInPlex.php'];
        yield 'Rename Files' => ['Manage/RenamePaths.php', 'Manage/RenameFiles.php'];
        yield 'Rename Files in Media Manager' => ['Rename/RenameMediaManagerFiles.php', 'Rename/RenameFilesInMediaManager.php'];
        yield 'Unlock Titles and Summaries in Plex' => ['Metadata/UnlockMetadata.php', 'Metadata/UnlockMetadataInPlex.php'];
        yield 'Add Release Group Tags' => ['Manage/AddLockingTags.php', 'Manage/AddReleaseGroupTags.php'];
        yield 'ExportArtwork in its category folder' => ['Export/ExportArtwork.php', 'Metadata/ExportArtwork.php'];
        yield 'FixAssSubtitlePlayback in its category folder' => ['Fix/FixAssSubtitlePlayback.php', 'Subtitles/FixAssSubtitlePlayback.php'];
        yield 'CleanTrackTitles in its category folder' => ['Subtitles/CleanTrackTitles.php', 'Convert/CleanTrackTitles.php'];
        yield 'Prune History and Logs' => ['MaintenanceSystemTask.php', 'PruneHistoryAndLogsSystemTask.php', 'System'];
        yield 'Rebuild Title Metadata' => ['RebuildCanonicalMetadataSystemTask.php', 'RebuildTitleMetadataSystemTask.php', 'System'];
        yield 'Finish Media Server Reads' => ['MediaServerReadFollowUpSystemTask.php', 'FinishMediaServerReadsSystemTask.php', 'System'];
        yield 'Finish Media Server Reads, its duty' => ['MediaServerReadFollowUpDuty.php', 'FinishMediaServerReadsDuty.php', 'System'];
        yield 'Finish Restores' => ['RestoreCompletionSystemTask.php', 'FinishRestoresSystemTask.php', 'System'];
        yield 'Finish Restores, its launcher' => ['RestoreCompletionLauncher.php', 'FinishRestoresLauncher.php', 'System'];
        yield 'Clean Up After Media Manager Upgrades' => ['UpgradeReplacementCleanupSystemTask.php', 'CleanUpAfterUpgradesSystemTask.php', 'System'];
        yield 'Clean Up After Media Manager Upgrades, its launcher' => ['UpgradeReplacementCleanupLauncher.php', 'CleanUpAfterUpgradesLauncher.php', 'System'];
        yield 'Measure Folder Sizes' => ['MeasureDirectoriesSystemTask.php', 'MeasureFolderSizesSystemTask.php', 'System'];
        yield 'Record Trash Drives' => ['TrashVolumesSystemTask.php', 'FindTrashFoldersSystemTask.php', 'System'];
        yield 'Record Trash Drives, its launcher' => ['TrashVolumesLauncher.php', 'FindTrashFoldersLauncher.php', 'System'];
        yield 'Update Library Statistics' => ['LibraryStatsSystemTask.php', 'UpdateLibraryStatisticsSystemTask.php', 'System'];
        yield 'Update Library Statistics, its launcher' => ['LibraryStatsTaskLauncher.php', 'UpdateLibraryStatisticsTaskLauncher.php', 'System'];
        yield 'Back Up Database' => ['DatabaseBackupSystemTask.php', 'BackUpDatabaseSystemTask.php', 'System'];
        yield 'Export Support Database' => ['SupportExportSystemTask.php', 'CreateSupportExportSystemTask.php', 'System'];
        yield 'Install External Tools' => ['ToolInstallSystemTask.php', 'InstallExternalToolsSystemTask.php', 'System'];
        yield 'Install Update' => ['UpdateApplySystemTask.php', 'InstallUpdateSystemTask.php', 'System'];
        yield 'Re-read Release Facts' => ['BackfillReleaseFactsSystemTask.php', 'RereadReleaseFactsSystemTask.php', 'System'];
        yield 'Re-read MediaInfo' => ['MediaInfoRefreshSystemTask.php', 'RereadMediaInfoSystemTask.php', 'System'];
        yield 'Clean Up After Upgrades, from its first name' => ['MediaManagerUpgradeSystemTask.php', 'CleanUpAfterUpgradesSystemTask.php', 'System'];
        yield 'Clean Up After Upgrades, its launcher from its first name' => ['MediaManagerUpgradeLauncher.php', 'CleanUpAfterUpgradesLauncher.php', 'System'];
        yield 'Rebuild Title Metadata, from its first name' => ['MetadataMergeSystemTask.php', 'RebuildTitleMetadataSystemTask.php', 'System'];
        yield 'Sync Title Tags' => ['TitleTagReconcileSystemTask.php', 'SyncTitleTagsSystemTask.php', 'System'];
        yield 'Keep as One Title, from its first name' => ['MovedTitleFoldSystemTask.php', 'LibraryScanSystemTask.php', 'System'];
        yield 'Keep as One Title, its launcher from its first name' => ['MovedTitleFoldLauncher.php', 'LibraryScanSystemTask.php', 'System'];
        yield 'Keep as One Title, which a library scan replaced' => ['KeepAsOneTitleSystemTask.php', 'LibraryScanSystemTask.php', 'System'];
        yield 'Keep as One Title, its launcher' => ['KeepAsOneTitleLauncher.php', 'LibraryScanSystemTask.php', 'System'];
    }

    /**
     * A file left from before a rename declares its task's key a second time, and the registry
     * refuses to start with two tasks on one key.
     */
    #[DataProvider('renamedTasks')]
    public function testARenamedTaskLeavesNoFileUnderItsFormerName(string $retired, string $replacement, string $folder = 'User'): void
    {
        $root = $this->createTemporaryDirectory('retired-task-renamed');
        $this->writeTask($root, $retired, 'old name', $folder);
        $this->writeTask($root, $replacement, 'new name', $folder);

        self::assertSame(0, $this->clean($root));
        self::assertFileDoesNotExist($root . '/src/Tasks/' . $folder . '/' . $retired);
        self::assertSame('new name', file_get_contents($root . '/src/Tasks/' . $folder . '/' . $replacement));
    }

    /** A replacement that moved again would make the cleanup refuse every install that kept the first file. */
    public function testEveryReplacementIsAFileThisVersionShips(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/bin/clean-retired-task-files.php');
        $count = 0;
        foreach (['replacements' => 'User', 'systemReplacements' => 'System'] as $list => $folder) {
            if (preg_match('~^\$' . $list . ' = \[\n(.*?)^\];$~ms', $source, $block) !== 1) {
                self::fail('bin/clean-retired-task-files.php has no $' . $list . ' list.');
            }
            preg_match_all("~^    '([^']+\.php)' => '([^']+\.php)',$~m", $block[1], $pairs, PREG_SET_ORDER);
            foreach ($pairs as [, $retired, $replacement]) {
                $count++;
                self::assertFileExists(dirname(__DIR__, 3) . '/src/Tasks/' . $folder . '/' . $replacement, $retired);
                self::assertFileDoesNotExist(dirname(__DIR__, 3) . '/src/Tasks/' . $folder . '/' . $retired);
            }
        }

        self::assertGreaterThan(50, $count);
    }

    /** @return iterable<string, array{string, string}> */
    public static function tasksRetiredForTemplates(): iterable
    {
        yield 'Find' => ['Find/Find.php', 'high-frame-rate.json'];
        yield 'Find AAC SBR Audio' => ['Find/FindAacSbrAudio.php', 'aac-sbr-audio.json'];
        yield 'Find CABAC Video' => ['Find/FindCabacVideo.php', 'cabac-at-level-4-1.json'];
        yield 'Find High Bitrate' => ['Find/FindHighBitrate.php', 'high-bitrate.json'];
        yield 'Find High FPS' => ['Find/FindHighFps.php', 'high-frame-rate.json'];
        yield 'Find Large Audio' => ['Find/FindLargeAudio.php', 'large-audio-tracks.json'];
        yield 'Find Low Video Bitrate' => ['Find/FindLowVideoBitrate.php', 'low-video-bitrate.json'];
        yield 'Find Missing English Subtitles' => ['Find/FindMissingEnglishSubtitles.php', 'no-english-audio-or-subtitles.json'];
        yield 'Find Multiple Audio Tracks' => ['Find/FindMultipleAudioTracks.php', 'multiple-audio-tracks.json'];
        yield 'Find Multiple Audio, its name before that' => ['Find/FindMultipleAudio.php', 'multiple-audio-tracks.json'];
    }

    /** A task file left from before its retirement would bring the task back on a retired key. */
    #[DataProvider('tasksRetiredForTemplates')]
    public function testATaskRetiredForATemplateLeavesOnceTheTemplateShips(string $retired, string $template): void
    {
        $root = $this->createTemporaryDirectory('retired-task-template');
        $this->writeTask($root, $retired, 'old task');

        self::assertSame(1, $this->clean($root), 'Without its template the upgrade is incomplete.');
        self::assertSame('old task', file_get_contents($root . '/src/Tasks/User/' . $retired));

        mkdir($root . '/web/assets/templates/filter', 0777, true);
        file_put_contents($root . '/web/assets/templates/filter/' . $template, '{}');
        self::assertSame(0, $this->clean($root));
        self::assertFileDoesNotExist($root . '/src/Tasks/User/' . $retired);
        self::assertFileExists(dirname(__DIR__, 3) . '/web/assets/templates/filter/' . $template);
        self::assertFileDoesNotExist(dirname(__DIR__, 3) . '/src/Tasks/User/' . $retired);
    }

    public function testMissingTaskDirectoryFailsWithoutChangingTheInstall(): void
    {
        $root = $this->createTemporaryDirectory('retired-task-missing');
        file_put_contents($root . '/config.json', 'keep');

        self::assertSame(1, $this->clean($root));
        self::assertSame('keep', file_get_contents($root . '/config.json'));
    }

    public function testSubtitleConversionUpgradeRemovesBothPreviousSourceNames(): void
    {
        $root = $this->createTemporaryDirectory('retired-subtitle-conversions');
        foreach (['Ass', 'Vtt'] as $format) {
            $this->writeTask($root, "Subtitles/Convert{$format}Subtitles.php", 'original source');
            $this->writeTask($root, "Subtitles/Convert{$format}TracksToSrt.php", 'previous source');
            $this->writeTask($root, "Subtitles/Convert{$format}ToSrt.php", 'current source');
        }

        self::assertSame(0, $this->clean($root));
        foreach (['Ass', 'Vtt'] as $format) {
            self::assertFileDoesNotExist($root . "/src/Tasks/User/Subtitles/Convert{$format}Subtitles.php");
            self::assertFileDoesNotExist($root . "/src/Tasks/User/Subtitles/Convert{$format}TracksToSrt.php");
            self::assertSame('current source', file_get_contents($root . "/src/Tasks/User/Subtitles/Convert{$format}ToSrt.php"));
        }
    }

    public function testCleanupRejectsADirectoryAtARetiredFilePath(): void
    {
        $root = $this->createTemporaryDirectory('retired-task-directory');
        $this->writeTask($root, 'Subtitles/FixEmbeddedSubtitles.php', 'replacement');
        mkdir($root . '/src/Tasks/User/Subtitles/FixVideoSubtitles.php');

        self::assertSame(1, $this->clean($root));
        self::assertDirectoryExists($root . '/src/Tasks/User/Subtitles/FixVideoSubtitles.php');
    }

    /**
     * rpm removes the old package's files after the new package's script has started the server, and
     * names each file it does not find. An emptied file stays for rpm, and the server finds no task in
     * it, where a retired task with its class would be loaded or share its key with the one that
     * replaced it, which stops the start.
     */
    public function testAnEmptiedFileStaysAndHoldsNoTask(): void
    {
        $root = $this->createTemporaryDirectory('retired-task-emptied');
        $this->writeTask($root, 'Rename/RenameTba.php', '<?php // the retired task');
        $this->writeTask($root, 'Rename/RenameTemporaryEpisodeNames.php', 'replacement');

        self::assertSame(0, $this->clean($root, '--empty'));
        self::assertSame('', file_get_contents($root . '/src/Tasks/User/Rename/RenameTba.php'));
        self::assertSame('replacement', file_get_contents($root . '/src/Tasks/User/Rename/RenameTemporaryEpisodeNames.php'));

        self::assertSame(0, $this->clean($root));
        self::assertFileDoesNotExist($root . '/src/Tasks/User/Rename/RenameTba.php');
    }

    /** The .rpm empties the files before it starts the server and deletes them once rpm has removed its own. */
    public function testTheRpmDeletesRetiredTaskFilesOnlyAfterRpmRemovedItsOwn(): void
    {
        $spec = (string) preg_replace('/^\s*#.*\n/m', '', (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/rpm/tabularr.spec'));
        $scriptlet = static fn(string $name): string => preg_match('/^%' . $name . '\n(.*?)(?=^%\w)/ms', $spec, $found) === 1 ? $found[1] : '';

        self::assertStringContainsString('clean-retired-task-files.php" --empty;', $scriptlet('post'));
        self::assertSame(1, substr_count($scriptlet('post'), 'clean-retired-task-files.php'));
        self::assertStringContainsString('clean-retired-task-files.php" || true', $scriptlet('posttrans'));
    }

    public function testInstallersCleanTaskSourcesBeforeProvisioning(): void
    {
        foreach (['deploy/debian/postinst', 'deploy/rpm/tabularr.spec', 'deploy/arch/tabularr.install', 'deploy/windows/installer/post-install.ps1'] as $path) {
            $source = (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
            $cleanup = strpos($source, 'clean-retired-task-files.php');
            preg_match('~php-cli "?(\$PROVISION|\$APP_DIR/bin/provision\.php|\$provision)~', $source, $found, PREG_OFFSET_CAPTURE);
            $provisioning = $found[0][1] ?? false;
            self::assertNotFalse($cleanup, $path);
            self::assertNotFalse($provisioning, $path);
            self::assertLessThan($provisioning, $cleanup, $path);
        }
    }

    /** Creates one source file in an installation fixture. */
    private function writeTask(string $root, string $relative, string $content, string $folder = 'User'): void
    {
        foreach (['User', 'System'] as $taskFolder) {
            if (!is_dir($root . '/src/Tasks/' . $taskFolder)) {
                mkdir($root . '/src/Tasks/' . $taskFolder, 0777, true);
            }
        }
        $path = $root . '/src/Tasks/' . $folder . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $content);
    }

    /** Runs cleanup without loading the application or opening a database. */
    private function clean(string $root, string ...$options): int
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/bin/clean-retired-task-files.php', ...array_values($options), $root],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($process);
    }
}
