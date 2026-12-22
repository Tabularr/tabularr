<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\MediaProcessing\Subtitles\Conversion\SubtitleConversionOutcome;
use App\MediaProcessing\Subtitles\Conversion\TrackLeftReason;
use App\Tasks\Batch\Results\BlockedReasons;
use App\Tasks\Batch\Results\SkipNote;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;

/**
 * The reasons Convert ASS Subtitles to SRT Tracks, Convert VTT Subtitles to SRT Tracks, and Add SRT
 * Tracks from ASS or VTT Subtitles give for a video they leave as it was. They read the tracks, select them and convert them
 * through the same workflow, so they leave a video for the same reasons, in the same words.
 */
trait SkipsVideosTheConversionLeft
{
    #[SkipReason(when: 'The video holds no subtitle track, as mkvmerge reads a Matroska file or ffprobe reads any other container.')]
    private const string NO_SUBTITLE_TRACK = 'No subtitle track';

    #[SkipReason(when: 'No track of the video passes the *Tracks* options, or a run from *Edit Subtitles* planned none. The details list why each track was left out.')]
    private const string NO_TRACK_MATCHES = 'No subtitle track matches the *Tracks* options';

    #[SkipReason(when: 'No track is in the format the task converts and in a language of *Track Languages to Convert*, or a run from *Edit Subtitles* planned none. The reason names them, such as English ASS.')]
    private const string NO_TRACK_TO_CONVERT = 'No {tracks} subtitle';

    #[SkipReason(when: 'The converter refused the one track it was given, so no track changes.', blocked: true)]
    private const string TRACK_NOT_CONVERTED = '1 {format} subtitle could not be converted';

    #[SkipReason(when: 'The converter refused this many tracks, and no other track changes. The details name each track.', blocked: true)]
    private const string TRACKS_NOT_CONVERTED = '{count} {format} subtitles could not be converted';

    #[SkipReason(when: 'No track changes, and *Clean Subtitles After Conversion* finds every cue of one track to be an ad. The track stays as it is.', blocked: true)]
    private const string TRACK_EVERY_CUE_AN_AD = '1 subtitle would lose every cue';

    #[SkipReason(when: 'No track changes, and *Clean Subtitles After Conversion* finds every cue of this many tracks to be an ad. They stay as they are.', blocked: true)]
    private const string TRACKS_EVERY_CUE_AN_AD = '{count} subtitles would lose every cue';

    #[SkipReason(when: 'No track changes, and one extracts as an empty file.')]
    private const string TRACK_EMPTY = '1 subtitle is empty';

    #[SkipReason(when: 'No track changes, and this many extract as empty files.')]
    private const string TRACKS_EMPTY = '{count} subtitles are empty';

    #[SkipReason(when: 'The one changed track comes out byte for byte as the video already holds it, so the video is not rewritten.')]
    private const string TRACK_SAME_AS_VIDEO = '1 subtitle is the same as in the video';

    #[SkipReason(when: 'Every changed track comes out byte for byte as the video already holds it, so the video is not rewritten.')]
    private const string TRACKS_SAME_AS_VIDEO = '{count} subtitles are the same as in the video';

    #[SkipReason(when: 'No track changes, and the language tag of one SRT or ASS track is outside *Subtitle Languages to Clean*.')]
    private const string TRACK_OUTSIDE_LANGUAGES = '1 subtitle is outside *Subtitle Languages to Clean*';

    #[SkipReason(when: 'No track changes, and the language tags of this many SRT or ASS tracks are outside *Subtitle Languages to Clean*.')]
    private const string TRACKS_OUTSIDE_LANGUAGES = '{count} subtitles are outside *Subtitle Languages to Clean*';

    #[SkipReason(when: 'The video holds no track to convert, and *Clean Subtitles After Conversion* removes no cue and corrects no text in its one SRT or ASS track.')]
    private const string TRACK_ALREADY_CLEAN = '1 subtitle is already clean';

    #[SkipReason(when: 'The video holds no track to convert, and *Clean Subtitles After Conversion* removes no cue and corrects no text in any of its SRT or ASS tracks.')]
    private const string TRACKS_ALREADY_CLEAN = '{count} subtitles are already clean';

    #[SkipReason(when: 'No track changes, and the tracks were left for different reasons, such as one that is empty and one that is already clean. A row of tags for each reason names its tracks. Where every track gives the same reason, that reason is the result instead.')]
    private const string LEFT_FOR_REASONS = '{count} subtitles were left as they were, for {reasons} different reasons';

    #[SkipReason(when: 'No track changes, the tracks were left for different reasons, and the converter refused one of them or *Clean Subtitles After Conversion* would remove every cue of one, which a person looks at. A row of tags for each reason names its tracks. Where every track gives the same reason, that reason is the result instead.', blocked: true)]
    private const string LEFT_NEEDING_A_LOOK = '{count} subtitles were left as they were, for {reasons} different reasons, and some need a look';

    /**
     * What a video with nothing to convert lacks, as the subtitle notes say it, as in "the video
     * has no English VTT subtitle to convert".
     */
    private static function nothingToConvert(string $wanted, string $format): string
    {
        return 'the video has no ' . trim($wanted . ' ' . $format) . ' subtitle to convert';
    }

    /**
     * The reason a video the workflow left as it was gives. Where every track left gives the same
     * cause, that cause is the reason, with the tracks as its tags, and where the tracks give
     * different causes, the reason counts the tracks and the causes, with a row of tags for each
     * cause. A file whose tracks give a cause a person looks at, such as a track the converter
     * refused, stays blocked under the count. `$tracks` names the tracks the run looks for, such as
     * "English ASS".
     */
    private function nothingConverted(SubtitleConversionOutcome $outcome, string $format, string $tracks): TaskSkip
    {
        $notes = SubtitleConversionReport::leftNotes($outcome, fn(TrackLeftReason $reason, int $count): TaskSkip => match ($reason) {
            TrackLeftReason::ConversionFailed => $count === 1 ? TaskSkip::of(self::TRACK_NOT_CONVERTED, format: $format) : TaskSkip::of(self::TRACKS_NOT_CONVERTED, count: $count, format: $format),
            TrackLeftReason::Styled => $this->styledSkip($count),
            TrackLeftReason::EveryCueIsAnAd => $count === 1 ? TaskSkip::of(self::TRACK_EVERY_CUE_AN_AD) : TaskSkip::of(self::TRACKS_EVERY_CUE_AN_AD, count: $count),
            TrackLeftReason::Empty => $count === 1 ? TaskSkip::of(self::TRACK_EMPTY) : TaskSkip::of(self::TRACKS_EMPTY, count: $count),
            TrackLeftReason::SameAsVideo => $count === 1 ? TaskSkip::of(self::TRACK_SAME_AS_VIDEO) : TaskSkip::of(self::TRACKS_SAME_AS_VIDEO, count: $count),
            TrackLeftReason::OutsideCleaningLanguages => $count === 1 ? TaskSkip::of(self::TRACK_OUTSIDE_LANGUAGES) : TaskSkip::of(self::TRACKS_OUTSIDE_LANGUAGES, count: $count),
            TrackLeftReason::AlreadyClean => $count === 1 ? TaskSkip::of(self::TRACK_ALREADY_CLEAN) : TaskSkip::of(self::TRACKS_ALREADY_CLEAN, count: $count),
            TrackLeftReason::AlreadyAdded => $this->alreadyAddedSkip($count, $tracks),
        });
        if ($notes === []) {
            return TaskSkip::of(self::NO_TRACK_TO_CONVERT, tracks: $tracks);
        }

        return array_any($notes, static fn(SkipNote $note): bool => BlockedReasons::contain(self::class, $note->cause->reason))
            ? TaskSkip::fromNotes(self::LEFT_NEEDING_A_LOOK, $notes, count: count($outcome->left))
            : TaskSkip::fromNotes(self::LEFT_FOR_REASONS, $notes, count: count($outcome->left));
    }

    /**
     * The reason for tracks left as styled, which only an ASS track can be. Convert ASS Subtitles to SRT Tracks
     * names its option to convert them, and Convert VTT Subtitles to SRT Tracks names the ASS tracks it cleans.
     */
    abstract private function styledSkip(int $count): TaskSkip;

    /**
     * The reason for tracks that already have the SRT track an earlier run added beside them,
     * which only Add SRT Tracks from ASS or VTT Subtitles leaves, because only it adds a track.
     */
    abstract private function alreadyAddedSkip(int $count, string $tracks): TaskSkip;
}
