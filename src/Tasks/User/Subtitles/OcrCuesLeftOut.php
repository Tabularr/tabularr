<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Core\Utils\CountFormatter;

/**
 * What the tasks that read image-based subtitles say of the cues Tesseract read no text in and
 * left out: the line a file's row shows for each track with such cues, in the form "Track 4 [EN]:
 * 1 cue left out, Tesseract read no text in it.", and the note its output carries in the Outputs
 * table of Staged Files. A track with no cue left out has no line, because only a cue that is
 * missing is news on the row, and its cue count stands in the Outputs table.
 */
final class OcrCuesLeftOut
{
    private function __construct() {}

    /** The note of an output with cues left out, such as "1 cue left out, Tesseract read no text in it.". */
    public static function note(int $leftOut): string
    {
        return CountFormatter::withNoun($leftOut, 'cue', 'cues') . ' left out, Tesseract read no text in ' . ($leftOut === 1 ? 'it' : 'them') . '.';
    }

    /**
     * The row's line of a track with cues left out. `$number` is the track's number as the row's
     * other lines name it, and `$code` its two-letter language code, empty when it has none.
     */
    public static function line(int $number, string $code, int $leftOut): string
    {
        return 'Track ' . $number . ($code === '' ? '' : ' [' . strtoupper($code) . ']') . ': ' . self::note($leftOut);
    }
}
