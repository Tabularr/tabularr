<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Progress;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every progress line in `src/` that starts work which calls no listener for a while is written at
 * once, because a line given within the cadence of the line before waits for the next one, and the
 * run's card would keep saying what the run did before for as long as that work takes. The line is
 * found by the text it holds, and the statement right before it, comments left out, asks for the
 * write: `writeNextLine()` on a reporter or a scan's reporter, or `LineChange::before()` on a
 * listener. The behavior is tested where each kind of line is made: a system task's line in
 * `DatabaseOptimizeSystemTaskTest`, a service's note in `MetadataProviderTitleSyncTest`, a scan
 * step's opening in `ScanProgressReporterHeartbeatTest`, and the batch's finishing line in
 * `BatchTaskAdapterTest`. This list holds each place, so a place that loses its write is named.
 */
final class LinesBeforeSilentWorkAreWrittenAtOnceTest extends TestCase
{
    /** @return iterable<string, array{string, string}> the file and a text only the line holds */
    public static function places(): iterable
    {
        $places = [
            ['src/Tasks/System/DatabaseOptimizeSystemTask.php', "'Starting *Optimize Databases* (prune + vacuum).'"],
            ['src/Tasks/System/DatabaseOptimizeSystemTask.php', "'Optimized ' . \$cache['label'] . '.'"],
            ['src/Tasks/System/DatabaseOptimizeSystemTask.php', "'Deleted unlinked provider lookup rows.'"],
            ['src/Tasks/System/DatabaseOptimizeSystemTask.php', "'Compacted search indexes. The databases are next"],
            ['src/Tasks/System/DatabaseOptimizeSystemTask.php', "'Vacuumed ' . \$vacuum['label'] . '.'"],
            ['src/Tasks/System/SyncTitleTagsSystemTask.php', "'Sending queued tag changes.'"],
            ['src/Tasks/System/SyncTitleTagsSystemTask.php', "'Reading tags from the connected applications.'"],
            ['src/Tasks/System/SyncTitleTagsSystemTask.php', "'Recording the tags of each connection.'"],
            ['src/Tasks/System/SyncTitleTagsSystemTask.php', "'Comparing each connection with the tags here.'"],
            ['src/Tasks/System/SyncTitleTagsSystemTask.php', "'Pushing tag changes to the connected applications.'"],
            ['src/Tasks/System/PruneHistoryAndLogsSystemTask.php', "if (\$result->isFailure()) {\n                \$failures[] = \$step['label'] . ' failed: '"],
            ['src/Tasks/System/FileCleanupSystemTask.php', "if (\$result->isFailure()) {\n                \$failures[] = \$step['label'];"],
            ['src/Tasks/System/InstallUpdateSystemTask.php', "'Verified. Starting the installer - Tabularr will restart.'"],
            ['src/Tasks/System/InstallUpdateSystemTask.php', "'Waiting for a person signed in to Windows to allow the installer"],
            ['src/Tasks/System/InstallUpdateSystemTask.php', "\"Tabularr's updater is downloading and checking %s...\""],
            ['src/Tasks/System/ReadSpeechProfilesSystemTask.php', "'Waiting for the tracks of %s to be extracted.'"],
            ['src/Tasks/System/ReadNewSubtitlesSystemTask.php', "'Waiting for the tracks of %s to be extracted.'"],
            ['src/Tasks/System/ConnectionDataClearSystemTask.php', "'Merging the titles that lost a source.'"],
            ['src/Tasks/System/BackUpDatabaseSystemTask.php', "'Writing the library list.'"],
            ['src/Tasks/System/RereadMediaInfoSystemTask.php', "'Refreshing MediaInfo...'"],
            ['src/Tasks/Execution/BatchTaskAdapter.php', "BatchRunStages::FINALIZING_LINE"],
            ['src/Tasks/Execution/TaskWorkerService.php', "'Every folder answered. The task goes on.'"],
            ['src/Library/Scanner/ScanProgressReporter.php', "\$this->note('counting the new titles');"],
            ['src/Library/Scanner/ScanProgressReporter.php', "\$this->publish();\n    }\n\n    // What the walk found"],
            ['src/Library/Scanner/ScanEnrichmentRunner.php', "->note('finding the changed files the media servers did not list');"],
            ['src/Library/Scanner/ScanEnrichmentRunner.php', "->note('reading what the server says changed');"],
            ['src/Library/Scanner/ScanEnrichmentRunner.php', "->note('reconciling music tags');"],
            ['src/Library/Scanner/ScanEnrichmentRunner.php', "->note('reading the credits in music tags');"],
            ['src/Library/Scanner/ScanEnrichmentRunner.php', "->note('publishing updates');"],
            ['src/Library/Scanner/ScannedFilePipeline.php', "->note('building the index of the file names');"],
            ['src/Library/Scanner/ScannedFilePipeline.php', "->note('waiting for a network volume to settle');"],
            ['src/Library/Scanner/ScannedFilePipeline.php', "->note('cleaning up removed files');"],
            ['src/Library/Scanner/LibraryScanner.php', "->note('rechecking every NFO file');"],
            ['src/MetadataProvider/MetadataProviderTitleSync.php', "->note('reading the list of changes for '"],
            ['src/MetadataProvider/MetadataProviderTitleSync.php', "->note('fetching the titles that changed and the titles due to be fetched again');"],
            ['src/MetadataProvider/MetadataProviderTitleSync.php', "self::checkLine(\$progress, \$note, \$dayText, 0, \$total, \$kind);"],
            ['src/Connections/Plex/Services/PlexSyncService.php', "(\$ctx->sectionTitle, 'counting the episodes of each show')"],
            ['src/Connections/Plex/Services/PlexSyncService.php', "->note('reading full metadata for matched titles');"],
            ['src/Connections/Plex/Services/PlexSyncService.php', "->note('reading full metadata for matched episodes');"],
            ['src/Connections/Plex/Services/PlexSyncService.php', "'reading the tracks of %s by their Plex IDs'"],
            ['src/Connections/Plex/Services/PlexSyncService.php', "'reading the tracks of the artist folders')"],
            ['src/Connections/Jellyfin/Services/JellyfinFamilySyncService.php', "'counting items on the server')"],
            ['src/Connections/Jellyfin/Services/JellyfinFamilySyncService.php', "(\$ctx->libraryName, 'counting the episodes of each show')"],
            ['src/Connections/Jellyfin/Services/JellyfinFamilySyncService.php', "'looking up artists on the server')"],
            ['src/Connections/Servarr/Sync/LidarrSyncAdapter.php', "->note('loading Lidarr artists');"],
            ['src/Connections/Servarr/Resolution/LidarrArtistResolver.php', "'probing Lidarr artist locations: 0 of %s artists'"],
            ['src/MediaServer/Sync/MediaServerSyncPipeline.php', "->note('forgetting the items the server no longer lists');"],
            ['src/MediaServer/Sync/MediaServerSyncPipeline.php', "'forgetting the items no longer listed in %s'"],
        ];
        foreach ($places as [$file, $text]) {
            yield basename($file) . ' ' . trim(substr($text, 0, 60)) => [$file, $text];
        }
    }

    /**
     * A worker's wait for the run's folders writes lines, which spends the flush the start armed for
     * the task's own first line, so the line after the wait arms it again.
     */
    public function testTheWorkerArmsTheTasksFirstLineAgainAfterTheWait(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Tasks/Execution/TaskWorkerService.php');

        self::assertMatchesRegularExpression("/'Every folder answered\\. The task goes on\\.', \\\$jobPrimaryPath\\);\\s*(\\/\\/[^\\n]*\\s*)*\\\$taskProgressReporter->forceNextStageFlush\\(\\);/", $source);
    }

    #[DataProvider('places')]
    public function testTheLineIsWrittenAtOnce(string $file, string $text): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/' . $file);
        self::assertSame(1, substr_count($source, $text), $file . ' holds the line once: ' . $text);
        $at = strpos($source, $text);
        self::assertIsInt($at);
        // The statement the line is in, and the statement before it, comments and blank lines left out.
        $lineStart = (int) strrpos(substr($source, 0, $at), "\n");
        $before = array_values(array_filter(
            array_map('trim', explode("\n", substr($source, 0, $lineStart))),
            static fn(string $line): bool => $line !== '' && !str_starts_with($line, '//') && !str_starts_with($line, '*') && !str_starts_with($line, '/*'),
        ));
        $previous = (string) end($before);
        self::assertMatchesRegularExpression('/(writeNextLine\(\);|LineChange::before\(\$[\w>-]+\);)$/', $previous, $file . ': the line "' . $text . '" is not written at once, because the statement before it is: ' . $previous);
    }
}
