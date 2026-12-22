<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Every built-in task that changes files is on one of two lists: those that rename, move, or delete
 * the files they are given, and those that leave each file where it is or put a new version of it
 * in its place. A run of the first kind on a whole library takes turns with every run in it, and a
 * run of the second kind works beside them, so a task on the wrong list either holds back every
 * import or works on a file that moves away. A new task is added to one list after a look at what
 * it does to the files it is given.
 */
final class TaskMovesFilesInventoryTest extends TestCase
{
    private const array MOVES_FILES = [
        'AcceptStagedOutput', 'DeleteTitle', 'ImportFiles', 'JoinVideoParts', 'MoveEpisodesIntoSeasonFolders', 'MoveFiles', 'MoveToTrash',
        'RemoveEmptyTitleFolders', 'RemoveReleaseLeftoverFiles', 'RenameFiles', 'RenameFilesInMediaManager', 'RenameFromMediaInfo', 'RenameFromTemplate', 'RenameSubtitles',
        'RenameTemporaryEpisodeNames', 'RenameTitleFoldersFromTemplate', 'RenameToEpisodeOrder', 'SetLanguagesOfUndeterminedSubtitleFiles', 'ShortenFilenames',
        'SplitMultiEpisodeFile', 'StripSpecialCharacters', 'SyncTitleFolderName',
    ];

    private const array KEEPS_FILES_IN_PLACE = [
        'AddAc3TrackFromDtsOrTrueHd', 'AddBlankForcedSubtitleTracks', 'AddSrtTrackFromAssOrVtt', 'AddSrtTrackFromImageBasedSubtitles',
        'AddStereoAacTrack', 'CleanEmbeddedSubtitles',
        'CleanSubtitleFiles', 'CleanTrackTitles', 'ConvertAssToSrt', 'ConvertDolbyVisionProfile7To81', 'ConvertImageBasedSubtitlesToSrtFiles', 'ConvertImageBasedSubtitlesToSrtTracks', 'ConvertSubtitles', 'ConvertToMkv',
        'ConvertToMp4', 'ConvertVttToSrt', 'CoverBurnedInSubtitles', 'EditEmbeddedSubtitles', 'EditSubtitleFiles', 'EditSubtitleTracksInStagedFiles', 'EditTracks',
        'EmbedCoverArtInMusicFiles', 'EmbedSubtitles', 'FixAssSubtitlePlayback', 'FixAudioDelay',
        'FixEmbeddedSubtitles', 'FixIncompatibleAac', 'FixIsStreamable', 'FixSubtitleFiles', 'MarkCommentaryTracks',
        'NameTracksFromMediaInfo', 'RebuildFrameCountMetadata', 'RebuildTrackSizeMetadata',
        'RemoveAssTagsFromEmbeddedSrt', 'RemoveAssTagsFromSrtFiles', 'RemoveAudioTracks', 'RemoveDolbyVisionLayer', 'RemoveImageTracks',
        'RemoveNonEnglishAudio', 'RemoveNonEnglishSubtitles', 'RemoveSubtitleTracks', 'Remux',
        'RepairDurationMismatch', 'RepairUnreadableContainers', 'SetFileTitlesFromMediaTitles',
        'SetLanguagesOfUndeterminedSubtitleTracks', 'SetUndeterminedAudioLanguages', 'SyncEmbeddedSubtitles',
        'SyncSubtitleFiles', 'TrimSubtitlesToVideoDuration', 'WriteNfoFiles', 'WriteReplayGainTags',
    ];

    public function testEveryTaskThatChangesFilesIsOnTheListItDeclares(): void
    {
        $moves = [];
        $keeps = [];
        foreach ((new TaskRegistry())->all() as $task) {
            if (!$task->mutatesFiles()) {
                continue;
            }
            $class = $task->getClassName();
            $name = substr($class, (int) strrpos($class, '\\') + 1);
            if ($task->movesFiles()) {
                $moves[] = $name;
            } else {
                $keeps[] = $name;
            }
        }
        sort($moves);
        sort($keeps);

        self::assertSame(self::MOVES_FILES, $moves);
        self::assertSame(self::KEEPS_FILES_IN_PLACE, $keeps);
    }
}
