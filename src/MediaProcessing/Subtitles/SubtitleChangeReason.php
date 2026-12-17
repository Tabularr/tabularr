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
    case UnicodeDecoded = 'read from UTF-16 or UTF-32';
    case LineEndingsNormalized = 'line endings normalized';
    case CueTextCorrected = 'cue text corrected';
    case CuesReordered = 'cues re-ordered by start time';
    case FormatConverted = 'converted to SRT';
    case DuplicateCuesMerged = 'duplicate cues merged';
    case CueTextRewritten = 'cue text rewritten';
    case TrimmedToVideoDuration = 'trimmed to video duration';
    case AdBlocksRemoved = 'ad cues removed';
    case CuesEditedByHand = 'cues edited by hand';

    /**
     * True when the change is only how the file is read: LF endings, no byte order mark, and
     * UTF-8 text from a file in UTF-16 or UTF-32.
     *
     * All three come from {@see \App\MediaProcessing\Subtitles\SubtitleTextNormalizer},
     * which every read passes through, so almost every subtitle in a library reports one of
     * them, and Fix Subtitle Files and Clean Subtitle Files give each back through
     * {@see SubtitleLayout}, which writes a UTF-16 or UTF-32 file in its own encoding again, so a
     * file that reports only these is left as it is. {@see EncodingConverted} is not on the list. It
     * fires only on a sidecar in a legacy code page, because a Matroska text track is UTF-8 by
     * specification, and a sidecar left in Windows-1252 renders its accented characters as
     * mojibake in a player, so the two tasks write it as UTF-8.
     */
    public function isNormalization(): bool
    {
        return match ($this) {
            self::ByteOrderMarkRemoved, self::LineEndingsNormalized, self::UnicodeDecoded => true,
            default => false,
        };
    }
}
