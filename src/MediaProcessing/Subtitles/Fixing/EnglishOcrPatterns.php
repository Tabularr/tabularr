<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * The four repairs of a capital I that OCR misread in English text, which Fix Subtitles runs on
 * English subtitles and Convert Embedded Image-Based Subtitles to SRT Files runs on what Tesseract
 * read, so the two cannot repair differently.
 *
 * Each is a pattern and the I it writes. They run only on English text, because French and
 * Italian write l' and a lone i.
 */
final class EnglishOcrPatterns
{
    /** I misread as a pipe, as in |'m or | think. A pipe between words of another kind, such as a name in capitals, stays. */
    public const array PIPE_FOR_I = ['/(?<![\p{L}\p{N}<\/\-])\|(?=[\'’](?:ll|m|d|ve)\b|\h+\p{Ll})/u' => 'I'];

    /** I misread as a small or capital L before a contraction, as in l'm or L'll. */
    public const array LETTER_L_BEFORE_CONTRACTION = ['/(?<![\p{L}\p{N}<\/\-\'’])[lL](?=[\'’](?:ll|m|d|ve)\b)/u' => 'I'];

    /** I misread as a small L standing alone before a word, as in l have. A capital L, as in L.A. or a name, and a unit after a number, as in 2 l, stay. */
    public const array LETTER_L_FOR_I = ['/(?<![\p{L}\p{N}<\/\-\'’.])(?<!\d\h)l(?=\h+\p{L})/u' => 'I'];

    /** A lone small i, as in i think or i'm. The i of Hawai'i and of i.e. stays, and so does an i cut off by a dash, as in Nicole, i--, which may start any word. */
    public const array LOWERCASE_I = ['/(?<![\p{L}\p{N}<\/\-\'’.])i(?=[\'’](?:ll|m|d|ve)\b|(?![\p{L}\p{N}\'’\-]|\.\p{L}))/u' => 'I'];

    /** @var list<array<non-empty-string, string>> The four, in the order Fix Subtitles runs them. */
    public const array ALL = [self::PIPE_FOR_I, self::LETTER_L_BEFORE_CONTRACTION, self::LETTER_L_FOR_I, self::LOWERCASE_I];
}
