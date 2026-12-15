<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Cuts a title after a whole word, for {@see WholeWordShortener}, which cuts the titles in a file
 * name, and {@see TitleFolderCut}, which cuts the title in a title folder's name, so both end a
 * cut the same way.
 *
 * A word ends at a space, the wide space U+3000, a dot, or an underscore, and holds a letter or
 * a digit, so a lone dash is not one. A title with none of these is one word, and it is cut after
 * a whole character instead. A cut drops the separators after the last word it keeps and adds
 * `...`, and a floor counts the characters a cut keeps, a character being what a reader sees as
 * one, without the three dots.
 */
final class WholeWordCut
{
    /** What a cut drops from the end of the words it keeps before it adds `...`. */
    private const string TRAILING = '/[ ._\-,;:\x{3000}]+$/u';

    /** The characters that end a word: a space, the wide space U+3000, a dot, and an underscore. */
    private const string SEPARATORS = ' \x{3000}._';

    /**
     * The byte offset at which each word of `$text` ends, and whether those are the ends of
     * its characters, because the title has no word of its own to end at.
     *
     * @return array{list<int>, bool}
     */
    public static function wordEnds(string $text): array
    {
        preg_match_all('/[^' . self::SEPARATORS . ']+/u', $text, $tokens, PREG_OFFSET_CAPTURE);
        $ends = [];
        foreach ($tokens[0] as [$token, $offset]) {
            if (preg_match('/[\pL\pN]/u', $token) === 1) {
                $ends[] = $offset + strlen($token);
            }
        }
        if (count($ends) !== 1) {
            return [$ends, false];
        }

        // One word: it ends after each of its characters instead.
        return [self::characterEnds($text), true];
    }

    /**
     * The byte offset at which each character of `$text` ends, a character being what a reader
     * sees as one, so a Thai vowel mark or a joined emoji stays with the letter it is on.
     *
     * @return list<int>
     */
    public static function characterEnds(string $text): array
    {
        preg_match_all('/\X/u', $text, $characters, PREG_OFFSET_CAPTURE);
        $ends = [];
        foreach ($characters[0] as [$character, $offset]) {
            $ends[] = $offset + strlen($character);
        }

        return $ends;
    }

    /**
     * The fewest words of `$title` a cut keeps: the first count of whole words whose text, without
     * the separators after the last of them, has at least `$floor` characters, or every word when
     * no cut reaches the floor and drops a word, so a title no longer than its floor is never cut.
     *
     * @param list<int> $ends
     */
    public static function fewestWords(string $title, array $ends, int $floor): int
    {
        $count = count($ends);
        for ($words = 1; $words < $count; $words++) {
            if (self::keptCharacters($title, $ends, $words) >= $floor) {
                return $words;
            }
        }

        return $count;
    }

    /**
     * How many characters the first `$words` words of `$title` hold without the separators after
     * the last of them, which is what a cut to that many words keeps before its three dots, or the
     * whole title's characters when the cut keeps every word.
     *
     * @param list<int> $ends
     */
    public static function keptCharacters(string $title, array $ends, int $words): int
    {
        if ($words >= count($ends)) {
            return self::characters($title);
        }
        if ($words < 1) {
            return 0;
        }

        return self::characters(preg_replace(self::TRAILING, '', substr($title, 0, $ends[$words - 1])) ?? '');
    }

    /** How many characters `$text` holds, a character being what a reader sees as one. */
    public static function characters(string $text): int
    {
        return (int) preg_match_all('/\X/u', $text);
    }

    /**
     * The words a cut such as `Show Title...` keeps, without its three dots and the separators
     * before them, or the text as it is when it is no cut.
     */
    public static function keptWords(string $cut): string
    {
        return str_ends_with($cut, '...') ? (preg_replace(self::TRAILING, '', $cut) ?? $cut) : $cut;
    }

    /**
     * `$cut` when it is a cut of `$title` that keeps fewer of its whole words, as the show's title
     * of another episode in the folder can be of this episode's, or null when it is not: when it
     * has no three dots, keeps a word `$title` does not have, ends in the middle of a word of
     * `$title`, or keeps every word `$title` has.
     */
    public static function shorterCut(string $title, string $cut): ?string
    {
        if (!str_ends_with($cut, '...')) {
            return null;
        }
        [$ends] = self::wordEnds($title);
        for ($words = 1; $words < count($ends); $words++) {
            if (self::keep($title, $ends, $words) === $cut) {
                return $cut;
            }
        }

        return null;
    }

    /**
     * The first `$words` words of `$title`, without the separators that followed the last of
     * them, and `...`.
     *
     * @param list<int> $ends
     */
    public static function keep(string $title, array $ends, int $words): string
    {
        return (preg_replace(self::TRAILING, '', substr($title, 0, $ends[$words - 1])) ?? '') . '...';
    }
}
