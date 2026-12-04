<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cleaning;

use App\Core\Utils\ListWords;

/**
 * One kind of cue text repair the cleaner can make, keyed by the task option that turns it on.
 *
 * {@see CueTextCorrector} holds the patterns. Each case is on by default.
 */
enum CueTextCorrection: string
{
    case MusicNotes = 'fix_music_notes';
    case BrokenCharacters = 'repair_broken_characters';
    case EscapeCodes = 'remove_escape_codes';
    case StrayCueNumbers = 'remove_stray_cue_numbers';

    /**
     * The number and the timing of another cue, left inside a cue's text when the block of that
     * cue was malformed, such as `299 00:15: 00:15:14,145`.
     */
    case MalformedTimingLines = 'remove_malformed_timing_lines';

    /**
     * The sentence a preview shows for the corrections that changed a cue, or '' for none.
     *
     * @param list<self> $corrections
     */
    public static function sentence(array $corrections): string
    {
        $phrases = array_map(static fn(self $correction): string => $correction->phrase(), $corrections);
        if ($phrases === []) {
            return '';
        }

        return 'Corrects ' . ListWords::joined($phrases) . '.';
    }

    /** The phrase a preview uses to say what changed in a cue. */
    public function phrase(): string
    {
        return match ($this) {
            self::MusicNotes => 'music notes',
            self::BrokenCharacters => 'broken characters',
            self::EscapeCodes => 'escape codes',
            self::StrayCueNumbers => 'a stray cue number',
            self::MalformedTimingLines => 'a malformed timing line',
        };
    }
}
