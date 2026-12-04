<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles;

/**
 * Why a {@see SubtitleFile} counts as modified, in the words the run prints.
 *
 * The case value is the user-facing phrase, so a reason reaches the log without a
 * second table to keep in step. {@see isNormalization()} carries the one distinction
 * the cleaner acts on: a file whose only changes are normalization is left alone,
 * because rewriting line endings is not worth extracting and re-muxing a video for.
 */
enum SubtitleChangeReason: string
{
    case ByteOrderMarkRemoved = 'byte order mark removed';
    case EncodingConverted = 'encoding converted to UTF-8';
    case LineEndingsNormalized = 'line endings normalized';
    case CueTextCorrected = 'cue text corrected';
    case CuesReordered = 'cues re-ordered by start time';
    case FormatConverted = 'converted to SRT';
    case DuplicateCuesMerged = 'duplicate cues merged';
    case CueTextRewritten = 'cue text rewritten';
    case TrimmedToVideoDuration = 'trimmed to video duration';
    case AdBlocksRemoved = 'ad cues removed';

    /**
     * True when the change only gives the file LF endings and no byte order mark.
     *
     * Both come from {@see \App\MediaProcessing\Subtitles\SubtitleTextNormalizer},
     * which every read passes through, so almost every subtitle in a library reports one
     * of them. {@see EncodingConverted} is not on the list. It fires only on a sidecar,
     * because a Matroska text track is UTF-8 by specification, and a sidecar left in
     * Windows-1252 renders its accented characters as mojibake in a player.
     */
    public function isNormalization(): bool
    {
        return match ($this) {
            self::ByteOrderMarkRemoved, self::LineEndingsNormalized => true,
            default => false,
        };
    }
}
