<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

use App\MediaProcessing\Subtitles\Fixing\EnglishOcrPatterns;

/**
 * The repairs Tabularr makes to what Tesseract read from a picture subtitle.
 *
 * English text takes Fix Subtitles' four repairs of a capital I, which {@see EnglishOcrPatterns}
 * holds for both, and the repairs measured on 5,256 cues of real English Blu-ray subtitles on
 * 2026-12-17. Italian text takes the repair of Io, which Tesseract reads as lo. Text of every
 * language takes the repairs of the music note, because Tesseract has no music note in any model
 * and reads one as another sign whatever the language. Each repair was kept only where it changed
 * no cue that was already right on the cues it was tuned on, and the repairs added on 2026-12-18
 * also changed none of 200,000 written sentences of each of twenty languages, whole or wrapped
 * into two lines.
 */
final class OcrRepairs
{
    /**
     * The repairs of the music note, which opens or closes a lyric line. J, >, », or D> at the start
     * of a line, after its dialogue dash if it has one and before a letter or a quote, becomes ♪, and
     * so does J, >, », or D at the end of a line that starts with one. A » that ends a line which
     * starts with no note stays, because French closes a quote with it. A line that starts with one
     * of the other signs or letters Tesseract reads a note as, such as +, 0, N, X, or JS, before a
     * capital or a quote, and ends with another, such as », O, U, or QD, has both made notes,
     * because a written line does not start and end that way.
     *
     * @var array<non-empty-string, string>
     */
    public const array MUSIC_NOTE = [
        '/^(-?)\h?(?:J|>|»|D>)\h+(?=[\p{L}"\'“])/mu' => '$1♪ ',
        '/^(-?♪ .*?)\h+(?:J|>|»|D)$/mu' => '$1 ♪',
        '/^(-?)\h?(?:JS|QD|>»|[+»>)(*,NXDÙJ03])\h+(?=[\p{Lu}"\'“])(.+?)\h+(?:QD|JS|\+»|7!|[+»>)(*NXDOUJ035])$/mu' => '$1♪ $2 ♪',
    ];

    /**
     * The repair of Italian text: Io, the word for I, read as lo at the start of a cue, after a
     * dialogue dash, or after the end of a sentence, where the word lo would be written Lo.
     *
     * @var array<non-empty-string, string>
     */
    public const array ITALIAN = [
        '/(?:\A|(?<=^-)|(?<=^- )|(?<=[^.][.!?]\h)|(?<=[^.][.!?]\n))lo(?=\h)/mu' => 'Io',
    ];

    /**
     * The repairs of English text measured on real subtitles, after the four of Fix Subtitles, which
     * leave an I right after a dash alone: an I read as a small L or a pipe right after a line's
     * dialogue dash, as in -l can't; a pipe and a space before a contraction, as in | 'm; a slash
     * standing alone before a small word, as in / may, which italic lyrics give; a one next to am or
     * before a verb a sentence starts with, as in am 1? and 1 think; to read as fo; and a pipe standing
     * alone before a comma or a full stop, as in So was |.
     *
     * @var array<non-empty-string, string>
     */
    public const array ENGLISH = [
        '/^(-\h?)[l|](?=\h|[\'’](?:ll|m|d|ve)\b)/mu' => '$1I',
        '/(?<![\p{L}\p{N}])\|\h(?=[\'’](?:ll|m|d|ve)\b)/u' => 'I',
        '/(?<=^|\h|>|♪)(?<![\p{L}\p{N}\/])\/(?=\h\p{Ll})/mu' => 'I',
        '/(?<=\b[Aa]m\h)1(?=[?!.,]|$)|(?<![\p{L}\p{N},.])1(?=\h(?:am|was|have|had|will|can|think|know|mean|just|don\'t|didn\'t)\b)/mu' => 'I',
        '/(?<![\p{L}\'’])fo(?![\p{L}\'’])/u' => 'to',
        '/(?<![\p{L}\p{N}|])\|(?=[.,!?;:])/u' => 'I',
    ];

    /**
     * The text with the repairs of its language and format made, `$language` being the code of the
     * Tesseract model that read it, such as eng, and `$dvb` saying whether it was read from a DVB
     * track.
     */
    public static function repair(string $text, string $language, bool $dvb = false): string
    {
        $text = self::apply($text, self::MUSIC_NOTE);
        if ($dvb) {
            $text = self::apply($text, self::DVB);
        }
        if ($language === 'ita') {
            return self::apply($text, self::ITALIAN);
        }
        if ($language !== 'eng') {
            return $text;
        }
        foreach (EnglishOcrPatterns::ALL as $patterns) {
            $text = self::apply($text, $patterns);
        }
        $text = self::apply($text, self::ENGLISH);

        return $dvb ? self::apply($text, self::DVB_ENGLISH) : $text;
    }

    /**
     * The repair of text read from a DVB track, whose standard definition letters Tesseract reads
     * otherwise than those of a Blu-ray or a DVD: a hyphen between two letters, which a broadcast
     * draws wide and Tesseract reads as an em dash, as in re—voiced. Measured on 2,041 cues of three
     * British recordings on 2026-12-18, two of whose text tracks are themselves readings of the
     * pictures, so each cue a repair changed against its text track was looked at in its picture.
     *
     * @var array<non-empty-string, string>
     */
    public const array DVB = [
        '/(?<=\p{L})—(?=\p{L})/u' => '-',
    ];

    /**
     * The repairs of English text read from a DVB track, measured on the same recordings: 'll read
     * as 'L or 'l at the end of a word, as in I'L, and a pipe standing alone for I, as in You and |.
     *
     * @var array<non-empty-string, string>
     */
    public const array DVB_ENGLISH = [
        '/(?<=\p{L})[\'’][Ll](?=[\s.,!?]|$)/mu' => '\'ll',
        '/(?<=\h)\|(?=\h|$)/mu' => 'I',
    ];

    /** @param array<non-empty-string, string> $patterns */
    private static function apply(string $text, array $patterns): string
    {
        foreach ($patterns as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        return $text;
    }
}
