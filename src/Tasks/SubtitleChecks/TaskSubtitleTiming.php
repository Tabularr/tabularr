<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleChecks;

use App\MediaProcessing\Subtitles\Checks\SubtitleRewrite;
use App\MediaProcessing\Subtitles\Checks\VideoRewrite;

/**
 * What each task that writes files does to the timing of the videos and subtitle files it
 * rewrites, which decides whether a subtitle check carries to the new file.
 *
 * A task is named by its class's short name. A task on neither list, such as a script task,
 * is taken to change the timing, so its subtitles wait for a check again, because a person
 * asked to look again loses a minute and a check kept wrongly hides a subtitle out of sync.
 * `TaskSubtitleTimingTest` holds every built-in task that writes files to one side.
 */
final class TaskSubtitleTiming
{
    /**
     * The tasks that keep the timing of everything they rewrite: a remux, a header edit, a
     * conversion that copies the streams, a change of tracks or names, and a cleaning that
     * only removes lines or changes their text.
     *
     * @var list<string>
     */
    public const array TIMING_KEPT = [
        'AcceptStagedOutput', 'AddAc3TrackFromDtsOrTrueHd', 'AddBlankForcedSubtitleTracks', 'AddSrtTrackFromAssOrVtt', 'AddSrtTrackFromImageBasedSubtitles', 'AddStereoAacTrack', 'MarkCommentaryTracks', 'SetUndeterminedAudioLanguages', 'CleanEmbeddedSubtitles', 'CleanSubtitleFiles', 'CleanTrackTitles',
        'ConvertAssToSrt', 'ConvertDolbyVisionProfile7To81', 'AddSrtFilesFromImageBasedSubtitles', 'ConvertImageBasedSubtitlesToSrtFiles', 'ConvertImageBasedSubtitlesToSrtTracks', 'ConvertSubtitles', 'ConvertToMkv', 'ConvertToMp4', 'ConvertVttToSrt', 'CopyFiles',
        'CoverBurnedInSubtitles', 'DeleteTitle', 'EditEmbeddedSubtitles', 'EditSubtitleTracksInStagedFiles', 'EditTracks', 'EmbedCoverArtInMusicFiles', 'EmbedSubtitles', 'ExportArtwork', 'ExtractAudio',
        'ExtractSubtitles', 'ExtractVideo', 'FixAssSubtitlePlayback', 'FixEmbeddedSubtitles', 'FixIncompatibleAac',
        'FixIsStreamable', 'ImportFiles', 'MoveEpisodesIntoSeasonFolders', 'MoveFiles', 'MoveToTrash', 'NameTracksFromMediaInfo', 'RebuildFrameCountMetadata',
        'RebuildTrackSizeMetadata', 'RemoveAssTagsFromEmbeddedSrt', 'RemoveAssTagsFromSrtFiles', 'RemoveAudioTracks', 'RemoveDolbyVisionLayer',
        'RemoveEmptyTitleFolders', 'RemoveImageTracks', 'RemoveNonEnglishAudio', 'RemoveNonEnglishSubtitles', 'RemovePlexmatchFiles', 'RemoveReleaseLeftoverFiles',
        'RemoveSubtitleTracks', 'RenameFiles', 'RenameFilesInMediaManager', 'RenameFromMediaInfo', 'RenameFromTemplate',
        'RenameSubtitles', 'RenameTemporaryEpisodeNames', 'RenameTitleFoldersFromTemplate', 'RenameToEpisodeOrder', 'RepairDurationMismatch',
        'RepairUnreadableContainers', 'Remux', 'SetFileTitlesFromMediaTitles', 'SetLanguagesOfUndeterminedSubtitleFiles',
        'SetLanguagesOfUndeterminedSubtitleTracks', 'ShortenFilenames', 'StripSpecialCharacters', 'SyncEmbeddedSubtitles',
        'SyncTitleFolderName', 'TrimSubtitlesToVideoDuration', 'UploadFiles', 'UploadSubtitles', 'WriteNfoFiles',
        'WritePlexmatchFiles', 'WriteReplayGainTags',
    ];

    /**
     * The tasks that change when a video's pictures or sound come: a cut, a split, a join of
     * parts, and a shift of the sound.
     *
     * @var list<string>
     */
    public const array VIDEO_TIMING_CHANGED = ['FixAudioDelay', 'JoinVideoParts', 'SplitMultiEpisodeFile'];

    /**
     * The tasks that change the timing of the cues of a subtitle file.
     *
     * @var list<string>
     */
    public const array SUBTITLE_TIMING_CHANGED = ['EditSubtitleFiles', 'FixSubtitleFiles', 'SyncSubtitleFiles'];

    /** What the task does to a video it rewrites. */
    public static function video(string $taskClass): VideoRewrite
    {
        return in_array(self::shortName($taskClass), self::TIMING_KEPT, true) ? VideoRewrite::TimingKept : VideoRewrite::Cut;
    }

    /**
     * What the task does to a subtitle file it rewrites. A timing change started from Edit
     * Subtitles changes the timing as one from the Task Picker does, so the subtitle waits for a
     * person to mark it as checked, because the sync may be the first of several fixes it needs.
     */
    public static function subtitle(string $taskClass): SubtitleRewrite
    {
        return in_array(self::shortName($taskClass), self::TIMING_KEPT, true) ? SubtitleRewrite::TimingKept : SubtitleRewrite::TimingChanged;
    }

    /** The class's name without its namespace, which names a task in these lists. */
    public static function shortName(string $taskClass): string
    {
        $slash = strrpos($taskClass, '\\');

        return $slash === false ? $taskClass : substr($taskClass, $slash + 1);
    }
}
