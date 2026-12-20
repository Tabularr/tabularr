<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles;

/** The cue time an SRT or WebVTT reader takes, so every reader finds the same cues. */
final class CueTime
{
    /** The hours are optional, and the fraction is a decimal one of up to three digits. */
    public const string PATTERN = '(?:\d{1,4}:)?\d{1,2}:\d{1,2}[,.]\d{1,3}';

    /**
     * A timing line's start time in group 1 and its end time in group 2. An arrow joins the two
     * anywhere. A tilde, which some files write in place of the arrow, as in
     * `00:00:51,500 ~ 00:00:53,200`, joins them only on a line of its own, where the start time
     * opens the line and only spaces follow the end time. A time read out in dialogue, or a second
     * cue's times written into the middle of a line of text, therefore stays text.
     */
    public const string TIMES = '(?|(' . self::PATTERN . ')\h*+-->\h*+((?>' . self::PATTERN . '))'
        . '|' . self::LINE_START . '(' . self::PATTERN . ')\h*+~\h*+((?>' . self::PATTERN . '))' . self::LINE_END . ')';

    /** {@see TIMES} with the start time in the group named Start and the end time in the group named End. */
    public const string NAMED_TIMES = '(?|(?P<Start>' . self::PATTERN . ')\h*+-->\h*+(?P<End>(?>' . self::PATTERN . '))'
        . '|' . self::LINE_START . '(?P<Start>' . self::PATTERN . ')\h*+~\h*+(?P<End>(?>' . self::PATTERN . '))' . self::LINE_END . ')';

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

    /**
     * A cue time such as 01:02:03,456 or 02:03.4 in milliseconds, a fraction of fewer than three
     * digits read as tenths or hundredths, or 0 for a text that is no cue time.
     */
    public static function toMs(string $time): int
    {
        if (preg_match('/\A(?:(\d+):)?(\d+):(\d+)[,.](\d{1,3})\z/', trim($time), $part) !== 1) {
            return 0;
        }

        return (int) $part[1] * 3_600_000 + (int) $part[2] * 60_000 + (int) $part[3] * 1000 + (int) str_pad($part[4], 3, '0');
    }

    /**
     * A time as SRT or WebVTT writes it, with the fraction separator `$was` used. The hours are
     * written when `$was` had them, when the time needs them, and always for `$withHours`, which
     * SRT asks for.
     */
    public static function like(string $was, int $ms, bool $withHours = false): string
    {
        $separator = str_contains($was, ',') ? ',' : '.';
        $hours = intdiv($ms, 3_600_000);
        $rest = sprintf('%02d:%02d%s%03d', intdiv($ms, 60_000) % 60, intdiv($ms, 1000) % 60, $separator, $ms % 1000);

        return $withHours || $hours > 0 || substr_count($was, ':') === 2 ? sprintf('%02d:', $hours) . $rest : $rest;
    }

    /** A time as an ASS or SSA event writes it, `H:MM:SS.cc`, from hundredths of a second. */
    public static function ofEvent(int $centiseconds): string
    {
        return sprintf(
            '%d:%02d:%02d.%02d',
            intdiv($centiseconds, 360_000),
            intdiv($centiseconds, 6_000) % 60,
            intdiv($centiseconds, 100) % 60,
            $centiseconds % 100,
        );
    }

    /** The start of a line: the start of the text, or a place right after a line break. */
    private const string LINE_START = '(?<![^\r\n])';

    /** The end of a line, after the spaces that may close it. */
    private const string LINE_END = '(?=\h*+(?:\r|\n|\z))';

    private const string END = '\s++(?=(?:\d++\s++)?(?:' . self::PATTERN . '\h*+-->'
        . '|' . self::LINE_START . self::PATTERN . '\h*+~\h*+' . self::PATTERN . self::LINE_END . '))|\s*+\Z';
}
