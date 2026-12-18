<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

use App\MediaProcessing\Subtitles\Fixing\EnglishOcrPatterns;

/**
 * The repairs Tabularr makes to what Tesseract read from a picture subtitle.
 *
 * English text takes Fix Subtitles' four repairs of a capital I, which {@see EnglishOcrPatterns}
 * holds for both, and the repairs measured on 5,256 cues of real English Blu-ray subtitles on
 * 2026-12-17. Text of every language takes the repair of the music note, because Tesseract has no
 * music note in any model and reads one as another sign whatever the language. Each repair was kept
 * only where it changed no cue that was already right on the cues it was tuned on, and moved every
 * cue it changed closer to the text track of the same video.
 */
final class OcrRepairs
{
    /**
     * The repair of the music note, which opens or closes a lyric line: J, >, », or D> at the start
     * of a line, after its dialogue dash if it has one and before a letter or a quote, becomes ♪, and
     * so does J, >, », or D at the end of a line that starts with one. A » that ends a line which
     * starts with no note stays, because French closes a quote with it.
     *
     * @var array<non-empty-string, string>
     */
    public const array MUSIC_NOTE = [
        '/^(-?)\h?(?:J|>|»|D>)\h+(?=[\p{L}"\'“])/mu' => '$1♪ ',
        '/^(-?♪ .*?)\h+(?:J|>|»|D)$/mu' => '$1 ♪',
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

    /** The text with the repairs of its language made, `$english` saying whether it is English. */
    public static function repair(string $text, bool $english): string
    {
        $text = self::apply($text, self::MUSIC_NOTE);
        if (!$english) {
            return $text;
        }
        foreach (EnglishOcrPatterns::ALL as $patterns) {
            $text = self::apply($text, $patterns);
        }

        return self::apply($text, self::ENGLISH);
    }

    /** @param array<non-empty-string, string> $patterns */
    private static function apply(string $text, array $patterns): string
    {
        foreach ($patterns as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        return $text;
    }
}
