<?php

declare(strict_types=1);

namespace Site\Search;

use Site\View\Html;

/**
 * Escapes a result's text and wraps the part of each word a query word matched in `<mark>`.
 */
final class Marker
{
    /** How many characters of a record's text a result shows. */
    public const int SNIPPET_LENGTH = 220;

    /** How many characters before the first matched word a snippet starts. */
    private const int LEAD = 60;

    /**
     * The text as HTML, escaped, with the matched start of each word marked.
     *
     * @param list<string> $words The query's folded words.
     */
    public static function html(string $text, array $words): string
    {
        $pieces = preg_split('/([\p{L}\p{N}\p{Mn}]+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $html   = '';
        foreach ($pieces as $i => $piece) {
            $length = $i % 2 === 1 ? self::matchedLength($piece, $words) : 0;
            $html  .= $length === 0
                ? Html::e($piece)
                : '<mark>' . Html::e(mb_substr($piece, 0, $length)) . '</mark>' . Html::e(mb_substr($piece, $length));
        }

        return $html;
    }

    /**
     * About `SNIPPET_LENGTH` characters of the text, from a little before its first matched word.
     * A cut end shows an ellipsis.
     *
     * @param list<string> $words The query's folded words.
     */
    public static function snippet(string $text, array $words): string
    {
        $start = 0;
        preg_match_all('/[\p{L}\p{N}\p{Mn}]+/u', $text, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$word, $offset]) {
            if (self::matchedLength($word, $words) > 0) {
                $start = max(0, mb_strlen(substr($text, 0, $offset)) - self::LEAD);
                break;
            }
        }

        if ($start > 0) {
            $space = mb_strpos($text, ' ', $start);
            $start = $space === false ? $start : $space + 1;
        }
        $snippet = mb_substr($text, $start, self::SNIPPET_LENGTH);
        if ($start + self::SNIPPET_LENGTH < mb_strlen($text)) {
            $space   = mb_strrpos($snippet, ' ');
            $snippet = ($space === false ? $snippet : mb_substr($snippet, 0, $space)) . '…';
        }

        return ($start > 0 ? '…' : '') . $snippet;
    }

    /**
     * How many characters at the start of the word the longest matching query word covers, or 0.
     *
     * @param list<string> $words
     */
    private static function matchedLength(string $word, array $words): int
    {
        $folded = Words::fold($word);
        $best   = '';
        foreach ($words as $candidate) {
            if (str_starts_with($folded, $candidate) && strlen($candidate) > strlen($best)) {
                $best = $candidate;
            }
        }
        if ($best === '') {
            return 0;
        }

        $length = mb_strlen($word);
        for ($n = 1; $n < $length; $n++) {
            if (strlen(Words::fold(mb_substr($word, 0, $n))) >= strlen($best)) {
                return $n;
            }
        }

        return $length;
    }
}
