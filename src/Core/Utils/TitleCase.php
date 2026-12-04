<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * Title case as the UI writes it, following the Chicago Manual of Style.
 *
 * Every word takes a capital except the small words, which stay lowercase unless they start
 * the text or a phrase, or end the text. A word with a capital after its first letter or
 * with a digit keeps its spelling, so `MediaInfo`, `API` and `x265` pass through, and so does a
 * file's name that begins with a dot, as in `Write .plexmatch Files`. Each part
 * of a hyphenated word takes a capital, except the part after a prefix that cannot stand
 * alone, which keeps its case, as in `Re-read` and `Non-English`. The bulk rename's title
 * case reads the same small words.
 */
final class TitleCase
{
    /** Articles, conjunctions and prepositions that stay lowercase inside a title. */
    public const array SMALL_WORDS = [
        'a', 'an', 'and', 'as', 'at', 'but', 'by', 'for', 'from', 'in', 'into',
        'nor', 'of', 'on', 'or', 'the', 'to', 'vs', 'with',
    ];

    /** Prefixes that cannot stand alone, after which the next part of a hyphenated word stays lowercase. */
    private const array PREFIXES = ['anti', 'auto', 'co', 'de', 'multi', 'non', 'post', 'pre', 're', 'semi', 'sub', 'un'];

    /** A word: letters, marks and digits, with inner apostrophes. */
    private const string WORD_PATTERN = "/[\p{L}\p{N}][\p{L}\p{M}\p{N}]*(?:['’][\p{L}\p{M}\p{N}]+)*/u";

    /** The text before a word that starts a phrase: a colon, a spaced dash or an opening bracket. */
    private const string PHRASE_START_PATTERN = '/(?:: | - |[(\[]) *$/';

    public static function apply(string $text): string
    {
        if (preg_match_all(self::WORD_PATTERN, $text, $matches, PREG_OFFSET_CAPTURE) === false) {
            return $text;
        }
        $words = $matches[0];
        $lastIndex = count($words) - 1;
        $result = '';
        $end = 0;
        $previous = '';
        foreach ($words as $index => [$word, $offset]) {
            $gap = substr($text, $end, $offset - $end);
            if (preg_match('/(?:^| )[.]$/', $gap) === 1) {
                $result .= $gap . $word;
            } elseif ($gap === '-' && in_array(mb_strtolower($previous), self::PREFIXES, true)) {
                // The part after a prefix keeps its case, so `Re-read` and `Non-English` both hold.
                $result .= $gap . $word;
            } else {
                $capital = $index === 0
                    || $index === $lastIndex
                    || preg_match(self::PHRASE_START_PATTERN, $gap) === 1;
                $result .= $gap . self::caseWord($word, $capital);
            }
            $previous = $word;
            $end = $offset + strlen($word);
        }

        return $result . substr($text, $end);
    }

    /** Whether the text already reads in title case. */
    public static function holds(string $text): bool
    {
        return self::apply($text) === $text;
    }

    /** A word with a digit or a capital after its first letter, such as `x265` or `MediaInfo`. */
    private static function keepsSpelling(string $word): bool
    {
        return preg_match('/\p{N}/u', $word) === 1 || preg_match('/\p{Lu}/u', mb_substr($word, 1)) === 1;
    }

    private static function caseWord(string $word, bool $capital): string
    {
        if (self::keepsSpelling($word)) {
            return $word;
        }
        $lower = mb_strtolower($word);
        if (!$capital && in_array($lower, self::SMALL_WORDS, true)) {
            return $lower;
        }

        return mb_strtoupper(mb_substr($lower, 0, 1)) . mb_substr($lower, 1);
    }
}
