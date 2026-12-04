<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis\Language;

/**
 * Reduces subtitle text to the spoken dialogue a language can be read from.
 *
 * It removes ASS override blocks and drawings, HTML tags, sound descriptions in brackets or
 * parentheses, lyric lines marked with a music note, and speaker labels such as `JOHN:` at
 * the start of a line. Names inside a sentence stay, because no rule tells them from words.
 */
final class SubtitleTextStripper
{
    /** An ASS drawing runs from a `\p1` override to a `\p0` override or the end of the cue. */
    private const string ASS_DRAWING = '/\{[^}]*\\\\p[1-9][^}]*\}.*?(?:\{[^}]*\\\\p0[^}]*\}|$)/su';

    /** @var list<string> */
    private const array REMOVED = [
        '/\{[^}]*\}/u',
        '/<[^>]*>/u',
        '/\[[^\]]*\]/u',
        '/\([^)]*\)/u',
        '/（[^）]*）/u',
        '/【[^】]*】/u',
        '/［[^］]*］/u',
    ];

    /** A lyric line carries a music note or opens with the `#` some rips use instead. */
    private const string LYRIC_LINE = '/[♪♫♬♩]|^\s*#/u';

    /** An upper-case label, or one or two capitalized words, then a colon at the line start. */
    private const string SPEAKER_LABEL = '/^\s*[-–—]?\s*(?:\p{Lu}[\p{Lu}\p{Nd} .\'’-]+|\p{Lu}[\p{Ll}\'’.-]*(?: \p{Lu}[\p{Ll}\'’.-]*)?):\s+/u';

    /**
     * The dialogue lines of one text, stripped, with empty lines dropped.
     *
     * @return list<string>
     */
    public function strip(string $text): array
    {
        $text = preg_replace(self::ASS_DRAWING, ' ', $text) ?? $text;
        $text = str_replace(['\\N', '\\n', '\\h'], ["\n", "\n", ' '], $text);
        $text = preg_replace(self::REMOVED, ' ', $text) ?? $text;

        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            if (preg_match(self::LYRIC_LINE, $line) === 1) {
                continue;
            }
            $line = preg_replace(self::SPEAKER_LABEL, '', $line) ?? $line;
            $line = trim(preg_replace('/\s+/u', ' ', $line) ?? $line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }
}
