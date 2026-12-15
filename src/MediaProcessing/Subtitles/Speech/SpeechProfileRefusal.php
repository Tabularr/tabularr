<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

/**
 * Why Read Audio for Subtitle Checks read no profile of a video it was asked for. The ask keeps the reason
 * until something asks again, so the same video is not read run after run.
 */
enum SpeechProfileRefusal: string
{
    /** Every audio track names a language that is not the film's original language. */
    case OnlyDubs = 'only_dubs';

    /** Every audio track is a commentary or a description. */
    case OnlyNarration = 'only_narration';

    /** The file has no audio track. */
    case NoAudio = 'no_audio';

    /** The file on its drive is not the one the last library scan recorded, so a scan reads it first. */
    case FileChanged = 'file_changed';

    /** No file is at the video's path, such as a video deleted since the last library scan or on a share that is away. */
    case FileMissing = 'file_missing';

    /** FFmpeg could not read the file or its speech. */
    case ReadFailed = 'read_failed';

    /** The refusal a choice of no track stands for. */
    public static function ofChoice(SpeechTrackChoice $choice): self
    {
        return match ($choice->reason) {
            SpeechTrackReason::OnlyNarration => self::OnlyNarration,
            SpeechTrackReason::NoAudio       => self::NoAudio,
            default                          => self::OnlyDubs,
        };
    }
}
