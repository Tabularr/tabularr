<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

/**
 * Why {@see SpeechTrackChooser} chose the audio track it chose, or why it chose none.
 */
enum SpeechTrackReason: string
{
    /** A person asked for this track. */
    case Asked = 'asked';

    /** The track is in the film's original language, as TMDB or TheTVDB gives it. */
    case OriginalLanguage = 'original_language';

    /** The container flags the track as the original, and the film's original language is not known. */
    case FlaggedOriginal = 'flagged_original';

    /** The track is in the subtitle's language, and the film's original language is not known. */
    case SubtitleLanguage = 'subtitle_language';

    /** The container marks the track as the default, and nothing else told the tracks apart. */
    case DefaultTrack = 'default_track';

    /** The first track that is no commentary or description, and nothing else told the tracks apart. */
    case FirstTrack = 'first_track';

    /** Every track names a language that is not the film's original language, so each is a dub. */
    case OnlyDubs = 'only_dubs';

    /** Every audio track is a commentary or a description. */
    case OnlyNarration = 'only_narration';

    /** The file has no audio track. */
    case NoAudio = 'no_audio';
}
