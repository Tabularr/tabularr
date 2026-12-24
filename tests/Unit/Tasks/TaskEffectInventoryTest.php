<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskClassScanner;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Rename\RenameMoveList;
use PHPUnit\Framework\TestCase;

/**
 * Every user task's label in Run Task, held as a list so a change of label is a reviewed diff.
 *
 * The label is worked out from declarations, so a new flag on one task can move it without
 * anyone reading the result. See docs/TASK_ENGINE.md "Task labels".
 */
final class TaskEffectInventoryTest extends TestCase
{
    private const string USER_TASK_DIR = __DIR__ . '/../../../src/Tasks/User';

    /** The effect of each user task, keyed by its class's short name. */
    private const array EFFECTS = [
        'AcceptStagedOutput'                    => 'modifies',
        'AddBlankForcedSubtitleTracks'    => 'modifies',
        'AddSrtTrackFromAssOrVtt'         => 'modifies',
        'AddSrtTrackFromImageBasedSubtitles' => 'modifies',
        'AddReleaseGroupTags'                  => 'connected-apps',
        'AddStreamingServiceTags'         => 'connected-apps',
        'AddToMediaManager'               => 'connected-apps',
        'CheckBrowserStreamSkips'         => 'report-only',
        'CheckKeyframeGaps'               => 'report-only',
        'CheckSubtitleLanguages'          => 'report-only',
        'CheckFilesAgainstChecksums'      => 'report-only',
        'CheckVideoIntegrity'             => 'report-only',
        'CheckVideoTruncation'            => 'report-only',
        'CleanEmbeddedSubtitles'          => 'modifies',
        'CleanSubtitleFiles'              => 'modifies',
        'AddAc3TrackFromDtsOrTrueHd'      => 'modifies',
        'AddStereoAacTrack'               => 'modifies',
        'CleanTrackTitles'                => 'modifies',
        'MarkCommentaryTracks'            => 'modifies',
        'SetUndeterminedAudioLanguages'   => 'modifies',
        'ConvertAssToSrt'                 => 'modifies',
        'ConvertSubtitles'                => 'modifies',
        'ConvertToMkv'                    => 'modifies',
        'ConvertToMp4'                    => 'modifies',
        'ConvertDolbyVisionProfile7To81'  => 'modifies',
        'RemoveDolbyVisionLayer'          => 'modifies',
        'ConvertVttToSrt'                 => 'modifies',
        'CopyFiles'                       => 'adds-files',
        'AddSrtFilesFromImageBasedSubtitles' => 'adds-files',
        'ConvertImageBasedSubtitlesToSrtFiles' => 'modifies',
        'ConvertImageBasedSubtitlesToSrtTracks' => 'modifies',
        'CoverBurnedInSubtitles'          => 'modifies',
        'DeleteTitle'                     => 'modifies',
        'EditTracks'                      => 'modifies',
        'EmbedCoverArtInMusicFiles'       => 'modifies',
        'EmbedSubtitles'                  => 'modifies',
        'ExportArtwork'                   => 'adds-files',
        'ExtractAudio'                    => 'adds-files',
        'ExtractSubtitles'                => 'adds-files',
        'ExtractVideo'                    => 'adds-files',
        'FindAbnormalEpisodeBitrate'      => 'report-only',
        'FindAbnormalEpisodeSize'         => 'report-only',
        'FindAbnormalEpisodeDuration'         => 'report-only',
        'FindAudioStartOffsets'           => 'report-only',
        'FindDuplicateEpisodeFiles'       => 'report-only',
        'FindDuplicateMovieFiles'         => 'report-only',
        'FindInterlacedVideos'            => 'report-only',
        'FindLowBitrateForResolution'     => 'report-only',
        'FindMixedAudioLanguage'          => 'report-only',
        'FindMixedReleaseGroups'          => 'report-only',
        'FindMixedResolution'             => 'report-only',
        'FindMixedStreamingPlatforms'     => 'report-only',
        'FindMixedVideoQuality'           => 'report-only',
        'FindTracksLongerThanVideo'       => 'report-only',
        'FindUntrackedEpisodeFiles'       => 'report-only',
        'FindUpgradableFormatScore'       => 'report-only',
        'FindVideoStartOffsets'           => 'report-only',
        'FixAssSubtitlePlayback'          => 'modifies',
        'FixAudioDelay'                   => 'modifies',
        'FixEmbeddedSubtitles'            => 'modifies',
        'FixIncompatibleAac'              => 'modifies',
        'FixIsStreamable'                 => 'modifies',
        'FixSubtitleFiles'                => 'modifies',
        'EditEmbeddedSubtitles'           => 'modifies',
        'EditSubtitleFiles'               => 'modifies',
        'EditSubtitleTracksInStagedFiles' => 'modifies',
        'ImportFiles'                     => 'modifies',
        'JoinVideoParts'                  => 'modifies',
        'ListLibraryFiles'                => 'report-only',
        'LockMetadataInPlex'                    => 'connected-apps',
        'LockTitlesToReleases'            => 'connected-apps',
        'MoveEpisodesIntoSeasonFolders'   => 'modifies',
        'MoveFiles'                       => 'modifies',
        'MoveToTrash'                     => 'modifies',
        'NameTracksFromMediaInfo'         => 'modifies',
        'RebuildFrameCountMetadata'       => 'modifies',
        'RebuildTrackSizeMetadata'        => 'irreversible',
        'RecordFileChecksums'             => 'report-only',
        'RemoveAssTagsFromEmbeddedSrt'    => 'modifies',
        'RemoveAssTagsFromSrtFiles'       => 'modifies',
        'RemoveAudioTracks'               => 'modifies',
        'RemoveEmptyTitleFolders'         => 'modifies',
        'RemoveImageTracks'               => 'modifies',
        'RemoveNonEnglishAudio'           => 'modifies',
        'RemoveNonEnglishSubtitles'       => 'modifies',
        'RemovePlexmatchFiles'            => 'removes-files',
        'RemoveReleaseLeftoverFiles'      => 'modifies',
        'RemoveSubtitleTracks'            => 'modifies',
        'RenameFromMediaInfo'             => 'renames',
        'RenameFromTemplate'              => 'renames',
        'RenameFilesInMediaManager'         => 'renames',
        'RenameFiles'                     => 'renames',
        'RenameSubtitles'                 => 'renames',
        'SetFileTitlesFromMediaTitles'    => 'modifies',
        'SetLanguagesOfUndeterminedSubtitleFiles' => 'renames',
        'SetLanguagesOfUndeterminedSubtitleTracks' => 'modifies',
        'RenameTemporaryEpisodeNames'     => 'renames',
        'RenameTitleFoldersFromTemplate'  => 'renames',
        'RenameToEpisodeOrder'            => 'renames',
        'RepairDurationMismatch'          => 'modifies',
        'RepairUnreadableContainers'      => 'modifies',
        'Remux'                           => 'modifies',
        'AskConnectionsToRescan'            => 'connected-apps',
        'ShortenFilenames'                => 'renames',
        'ShowCustomFormatScore'           => 'report-only',
        'SplitMultiEpisodeFile'           => 'modifies',
        'StripSpecialCharacters'          => 'renames',
        'SyncEmbeddedSubtitles'           => 'modifies',
        'SyncSubtitleFiles'               => 'modifies',
        'SyncTitleFolderName'             => 'renames',
        'TitleFolderReport'               => 'report-only',
        'TrimSubtitlesToVideoDuration'    => 'modifies',
        'UnlockMetadataInPlex'                  => 'connected-apps',
        'UpdateMediaManagerFileLanguages' => 'connected-apps',
        'UploadFiles'                     => 'adds-files',
        'UploadSubtitles'                 => 'adds-files',
        'WriteNfoFiles'                   => 'modifies',
        'WriteReplayGainTags'             => 'modifies',
        'WritePlexmatchFiles'             => 'adds-files',
    ];

    /** The tasks that re-encode audio or video. */
    private const array LOSSY = ['AddAc3TrackFromDtsOrTrueHd', 'AddStereoAacTrack', 'FixAudioDelay', 'FixIncompatibleAac'];

    /** The calls that change a file where it stands without trashing a copy. */
    private const string IN_PLACE_EDIT = '/\bMkvPropEditProcessor\b|->renameInPlace\(/';

    /**
     * The classes through which a task records the track properties an in-place edit changed,
     * which Restore in File History writes back.
     */
    private const string RECORDS_TRACK_REVERT = '/\b(?:TrackPropertyRecorder|TrackEditApplier)\b/';

    public function testEveryUserTaskHasItsListedEffect(): void
    {
        $actual = array_map(static fn(TaskDefinition $definition): ?string => $definition->effect()?->value, $this->definitions());
        ksort($actual);
        $expected = self::EFFECTS;
        ksort($expected);

        self::assertSame($expected, $actual, 'A task\'s label in Run Task changed. Update the list once the new label is the right one.');
    }

    public function testOnlyTheListedTasksAreLossy(): void
    {
        $lossy = array_keys(array_filter($this->definitions(), static fn(TaskDefinition $definition): bool => $definition->isLossy()));
        sort($lossy);

        self::assertSame(self::LOSSY, $lossy);
    }

    /** A task that edits a file in place declares it, so its label cannot promise a copy it never made. */
    public function testATaskThatEditsInPlaceDeclaresItKeepsNoCopy(): void
    {
        $undeclared = [];
        foreach ((array) glob(self::USER_TASK_DIR . '/*/*.php') as $file) {
            $source = (string) file_get_contents((string) $file);
            if (!str_contains($source, '#[Task(') || preg_match(self::IN_PLACE_EDIT, $source) !== 1) {
                continue;
            }
            if (preg_match('/#\[Task\(.*?\bkeepsNoCopy\s*:\s*true\s*,/s', $source) !== 1) {
                $undeclared[] = basename((string) $file, '.php');
            }
        }

        self::assertSame([], $undeclared, 'These tasks edit a file in place and do not declare keepsNoCopy: ' . implode(', ', $undeclared));
    }

    /** The task monitor offers Undo on a rename's run alone, so no other task's label may lean on one. */
    public function testOnlyATaskWhoseRunTheMonitorUndoesDeclaresOffersUndo(): void
    {
        $declared = array_keys(array_filter($this->definitions(), static fn(TaskDefinition $definition): bool => $definition->offersUndo()));
        $undone = array_map(static fn(string $class): string => substr($class, (int) strrpos($class, '\\') + 1), RenameMoveList::TASK_CLASSES);
        sort($declared);
        sort($undone);

        self::assertSame($undone, $declared, 'offersUndo says the task monitor undoes a run of the task, which it does for the tasks that record a rename move list.');
    }

    /**
     * fileHistoryRestores keeps an in-place edit off the Irreversible label, so it is declared
     * by exactly the tasks whose runs record the track properties that File History writes back.
     */
    public function testOnlyATaskWhoseEditsFileHistoryRestoresDeclaresIt(): void
    {
        $declared = array_keys(array_filter($this->definitions(), static fn(TaskDefinition $definition): bool => $definition->fileHistoryRestores()));
        $recording = [];
        foreach ((array) glob(self::USER_TASK_DIR . '/*/*.php') as $file) {
            $source = (string) file_get_contents((string) $file);
            if (str_contains($source, '#[Task(') && preg_match(self::RECORDS_TRACK_REVERT, $source) === 1) {
                $recording[] = basename((string) $file, '.php');
            }
        }
        sort($declared);
        sort($recording);

        self::assertSame(['CleanTrackTitles', 'EditTracks', 'MarkCommentaryTracks', 'NameTracksFromMediaInfo', 'SetFileTitlesFromMediaTitles', 'SetLanguagesOfUndeterminedSubtitleTracks', 'SetUndeterminedAudioLanguages'], $recording, 'the scan must find the tasks that record a track revert');
        self::assertSame($recording, $declared, 'fileHistoryRestores says Restore in File History writes the in-place edits of a run back, which it does for the tasks that record their track properties.');
    }

    /** A connected app change is the effect of a task that writes no file, so on any other task the flag says nothing. */
    public function testOnlyATaskThatWritesNoFileDeclaresAConnectedAppChange(): void
    {
        $scanner = new TaskClassScanner();
        $contradictions = [];
        foreach ($scanner->scan(self::USER_TASK_DIR, 'App\\Tasks\\User') as $class) {
            $attribute = $scanner->getAttribute($class);
            if ($attribute !== null && $attribute->changesConnectedApps && $attribute->writesFiles) {
                $contradictions[] = $class;
            }
        }

        self::assertSame([], $contradictions, 'These tasks write files, so their label names the file change and the connected app flag says nothing.');
    }

    /** @return array<string, TaskDefinition> */
    private function definitions(): array
    {
        $scanner = new TaskClassScanner();
        $definitions = [];
        foreach ($scanner->scan(self::USER_TASK_DIR, 'App\\Tasks\\User') as $class) {
            $attribute = $scanner->getAttribute($class);
            if ($attribute === null) {
                continue;
            }
            $definitions[substr($class, (int) strrpos($class, '\\') + 1)] = TaskRegistry::fromAttribute($class, $attribute);
        }

        self::assertNotEmpty($definitions, 'the task scan must find the user tasks');

        return $definitions;
    }
}
