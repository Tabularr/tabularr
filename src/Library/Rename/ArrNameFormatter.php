<?php

declare(strict_types=1);

namespace App\Library\Rename;

/**
 * Sonarr FileNameBuilder title helpers used when filling the context map.
 *
 * The JS engine never calls this. Values reach it already resolved.
 */
final class ArrNameFormatter
{
    private const string TITLE_PREFIX = '/^(The|An|A) (.*?)((?: *\([^)]+\))*)$/iu';
    private const string YEAR_SUFFIX = '/\(\d{4}\)$/';
    /** The part an episode title ends in, such as ` (1)`, ` Part 1`, or `: Pt. 1`, as Sonarr reads it. */
    private const string PART_SUFFIX = '/:?\s?(?:\(\d+\)|(?:Part|Pt\.?)\s?\d+)$/iu';
    private const string SCENIFY_REPLACE = '/[\/]/u';
    private const string SCENIFY_REMOVE = '/(?<=\s)(,|<|>|\/|\\\\|;|:|\'|"|\||`|’|~|!|\?|@|$|%|^|\*|-|_|=)(?=\s)|(\'|`|’|:|\?|,)(?=(?:(?:s|m|t|ve|ll|d|re)\s)|\s|$)|(\(|\)|\[|\]|\{|\})/u';

    /**
     * The title as a clean title token writes it: `&` written as "and", without the punctuation Sonarr
     * and Radarr drop, and with the letters of the title's media manager, which they change last.
     */
    public static function cleanTitle(string $title, CleanTitleLetters $letters = CleanTitleLetters::Sonarr5): string
    {
        $title = str_replace('&', 'and', $title);
        $title = preg_replace(self::SCENIFY_REPLACE, ' ', $title) ?? $title;
        $title = preg_replace(self::SCENIFY_REMOVE, '', $title) ?? $title;

        return $letters->write($title);
    }

    /**
     * An episode's title as Sonarr writes it into a file name, without the dots, question marks, and
     * spaces at its end, so `Let it R.I.P.` is `Let it R.I.P`. A title of nothing else is empty.
     * Sonarr 4.0.20 does so for one episode and for each episode of a file that holds several, in
     * the Standard, Daily, and Anime formats alike.
     */
    public static function episodeTitle(string $title): string
    {
        return rtrim($title, ' .?');
    }

    /**
     * The episode titles Sonarr writes into the name of a file of two or more episodes: each ended
     * as {@see episodeTitle()} says and without the part it ends in, and one that is then the same
     * written once, so `Two Part (1)` and `Two Part (2)` are `Two Part`. Titles of which nothing
     * stays without their parts, such as `(1)` and `(2)`, keep them.
     *
     * @param list<string> $titles
     * @return list<string>
     */
    public static function episodeTitles(array $titles): array
    {
        $ended = array_map(self::episodeTitle(...), $titles);
        $named = array_map(static fn(string $title): string => preg_replace(self::PART_SUFFIX, '', $title) ?? $title, $ended);
        if (array_filter($named, static fn(string $title): bool => trim($title) !== '') === []) {
            $named = $ended;
        }

        return array_values(array_unique($named));
    }

    public static function titleThe(string $title): string
    {
        if (trim($title) === '') {
            return '';
        }

        return preg_replace(self::TITLE_PREFIX, '$2, $1$3', $title) ?? $title;
    }

    public static function cleanTitleThe(string $title, CleanTitleLetters $letters = CleanTitleLetters::Sonarr5): string
    {
        if (preg_match(self::TITLE_PREFIX, $title, $match) !== 1) {
            return self::cleanTitle($title, $letters);
        }

        return trim(self::cleanTitle($match[2], $letters)) . ', ' . $match[1] . self::cleanTitle($match[3], $letters);
    }

    public static function titleYear(string $title, ?int $year): string
    {
        if ($year === null || $year === 0) {
            return $title;
        }
        if (preg_match(self::YEAR_SUFFIX, $title) === 1) {
            return $title;
        }

        return $title . ' (' . $year . ')';
    }

    public static function titleWithoutYear(string $title): string
    {
        return rtrim((string) preg_replace(self::YEAR_SUFFIX, '', $title));
    }

    public static function titleFirstCharacter(string $title): string
    {
        $folded = self::foldDiacritics($title);
        $length = mb_strlen($folded);
        for ($i = 0; $i < min(2, $length); $i++) {
            $char = mb_substr($folded, $i, 1);
            if ($char !== '' && preg_match('/[A-Za-z0-9]/', $char) === 1) {
                return strtoupper($char);
            }
        }

        return '_';
    }

    public static function foldDiacritics(string $value): string
    {
        $decomposed = \Normalizer::normalize($value, \Normalizer::FORM_D);
        if (!is_string($decomposed)) {
            return $value;
        }
        $withoutMarks = preg_replace('/(\p{Latin})\p{M}+/u', '$1', $decomposed);
        $recomposed = is_string($withoutMarks)
            ? \Normalizer::normalize($withoutMarks, \Normalizer::FORM_C)
            : false;

        return is_string($recomposed) ? $recomposed : $value;
    }
}
