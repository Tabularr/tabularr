<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Compiler;

/**
 * What a {@see TrackCompilationNote} reports about one file.
 *
 * A note describes an outcome the settings chose on purpose, such as keeping every audio
 * track because none matched. A warning describes a value the compiler could not read.
 *
 * Three notes skip the file: {@see self::FileSkipped}, when no track of its kind other than a
 * commentary track matches Tracks to Keep while If None Match is Skip the File,
 * {@see self::Mp4WithoutDefault}, when the edit would leave an MP4 with no Default track of its
 * kind, and {@see self::MovCannotHold}, when the edit would leave a MOV with a language or a flag
 * it cannot hold.
 */
enum TrackCompilationNoteCode: string
{
    case NoneMatchedKeptAll = 'none_matched_kept_all';
    case NoneMatchedRemoved = 'none_matched_removed';
    case FileSkipped = 'file_skipped';
    case OriginalLanguageUnknown = 'original_language_unknown';
    case NoDefaultMatch = 'no_default_match';
    case MinimumKept = 'minimum_kept';
    case KeepListEmpty = 'keep_list_empty';
    case MultipleDefaults = 'multiple_defaults';
    case Mp4WithoutDefault = 'mp4_without_default';
    case MovCannotHold = 'mov_cannot_hold';

    /** Whether the note skips the file. */
    public function skipsTheFile(): bool
    {
        return in_array($this, [self::FileSkipped, self::Mp4WithoutDefault, self::MovCannotHold], true);
    }
}
