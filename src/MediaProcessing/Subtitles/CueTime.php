<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles;

/** The cue time an SRT or WebVTT reader takes, so every reader finds the same cues. */
final class CueTime
{
    /** The hours are optional, and the fraction is a decimal one of up to three digits. */
    public const string PATTERN = '(?:\d{1,4}:)?\d{1,2}:\d{1,2}[,.]\d{1,3}';

    /**
     * The rest of a timing line, such as coordinates. It has a length, so a line that never ends
     * is not read to the end of the file again for each arrow in it.
     */
    public const string REST_OF_LINE = '[^\r\n]{0,500}+';

    /**
     * A cue's text, to follow the name of its group, and then the whitespace after it. The text
     * ends at whitespace before the next timing line, with or without its cue number, or at the
     * end of the file, where the whitespace is optional.
     *
     * It is ended only where a run of whitespace begins. A pattern that tries each position of
     * the run takes time in proportion to the square of its length.
     */
    public const string TEXT = '(?=' . self::END . ')|.*?(?<!\s)(?=' . self::END . '))\s*+';

    private const string END = '\s++(?=(?:\d++\s++)?' . self::PATTERN . '\h*+-->)|\s*+\Z';
}
