<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleChecks;

use App\MediaProcessing\Subtitles\Checks\SubtitleRewrite;
use App\MediaProcessing\Subtitles\Checks\VideoRewrite;

/**
 * What each built-in task that writes files does to the timing of the videos it rewrites, which
 * decides whether the subtitles of the video are read again, and which tasks are Tabularr's own.
 *
 * A task is named by its class's short name. A task on neither list is a person's script task,
 * whose files come from outside Tabularr, so what it writes is listed on New Subtitles and what it
 * changes puts a checked subtitle back. `TaskSubtitleTimingTest` holds every built-in task that
 * writes files to one side, so none is taken for a script.
 */
final class TaskSubtitleTiming
{
    /**
     * The tasks that keep the timing of every video they rewrite: a remux, a header edit, a
     * conversion that copies the streams, a change of tracks or names, and every task that writes
     * subtitles, whatever it does to their lines.
     *
     * @var list<string>
     */
    public const array TIMING_KEPT = [
        'AcceptStagedOutput', 'AddAc3TrackFromDtsOrTrueHd', 'AddBlankForcedSubtitleTracks', 'AddSrtTrackFromAssOrVtt', 'AddSrtTrackFromImageBasedSubtitles', 'AddStereoAacTrack', 'MarkCommentaryTracks', 'SetUndeterminedAudioLanguages', 'CleanEmbeddedSubtitles', 'CleanSubtitleFiles', 'CleanTrackTitles',
        'ConvertAssToSrt', 'ConvertDolbyVisionProfile7To81', 'AddSrtFilesFromImageBasedSubtitles', 'ConvertImageBasedSubtitlesToSrtFiles', 'ConvertImageBasedSubtitlesToSrtTracks', 'ConvertSubtitles', 'ConvertToMkv', 'ConvertToMp4', 'ConvertVttToSrt', 'CopyFiles',
        'CoverBurnedInSubtitles', 'DeleteTitle', 'EditEmbeddedSubtitles', 'EditSubtitleFiles', 'EditSubtitleTracksInStagedFiles', 'EditTracks', 'EmbedCoverArtInMusicFiles', 'EmbedSubtitles', 'ExportArtwork', 'ExtractAudio',
        'ExtractSubtitles', 'ExtractVideo', 'FixAssSubtitlePlayback', 'FixEmbeddedSubtitles', 'FixIncompatibleAac', 'FixSubtitleFiles',
        'FixIsStreamable', 'ImportFiles', 'MoveEpisodesIntoSeasonFolders', 'MoveFiles', 'MoveToTrash', 'NameTracksFromMediaInfo', 'RebuildFrameCountMetadata',
        'RebuildTrackSizeMetadata', 'RemoveAssTagsFromEmbeddedSrt', 'RemoveAssTagsFromSrtFiles', 'RemoveAudioTracks', 'RemoveDolbyVisionLayer',
        'RemoveEmptyTitleFolders', 'RemoveImageTracks', 'RemoveNonEnglishAudio', 'RemoveNonEnglishSubtitles', 'RemovePlexmatchFiles', 'RemoveReleaseLeftoverFiles',
        'RemoveSubtitleTracks', 'RenameFiles', 'RenameFilesInMediaManager', 'RenameFromMediaInfo', 'RenameFromTemplate',
        'RenameSubtitles', 'RenameTemporaryEpisodeNames', 'RenameTitleFoldersFromTemplate', 'RenameToEpisodeOrder', 'RepairDurationMismatch',
        'RepairUnreadableContainers', 'Remux', 'SetFileTitlesFromMediaTitles', 'SetLanguagesOfUndeterminedSubtitleFiles',
        'SetLanguagesOfUndeterminedSubtitleTracks', 'ShortenFilenames', 'StripSpecialCharacters', 'SyncEmbeddedSubtitles', 'SyncSubtitleFiles',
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

    /** What the task does to a video it rewrites. */
    public static function video(string $taskClass): VideoRewrite
    {
        return match (true) {
            self::isScript($taskClass) => VideoRewrite::ByScript,
            in_array(self::shortName($taskClass), self::VIDEO_TIMING_CHANGED, true) => VideoRewrite::Cut,
            default => VideoRewrite::TimingKept,
        };
    }

    /** Who wrote a new version of a subtitle file, Tabularr itself or a person's script task. */
    public static function subtitle(string $taskClass): SubtitleRewrite
    {
        return self::isScript($taskClass) ? SubtitleRewrite::ByScript : SubtitleRewrite::ByTabularr;
    }

    /** Whether the task is a person's script task, whose files come from outside Tabularr. */
    public static function isScript(string $taskClass): bool
    {
        $short = self::shortName($taskClass);

        return !in_array($short, self::TIMING_KEPT, true) && !in_array($short, self::VIDEO_TIMING_CHANGED, true);
    }

    /** The class's name without its namespace, which names a task in these lists. */
    public static function shortName(string $taskClass): string
    {
        $slash = strrpos($taskClass, '\\');

        return $slash === false ? $taskClass : substr($taskClass, $slash + 1);
    }
}
