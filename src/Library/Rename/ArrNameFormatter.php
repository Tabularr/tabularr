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
    private const string SCENIFY_REPLACE = '/[\/]/u';
    private const string SCENIFY_REMOVE = '/(?<=\s)(,|<|>|\/|\\\\|;|:|\'|"|\||`|’|~|!|\?|@|$|%|^|\*|-|_|=)(?=\s)|(\'|`|’|:|\?|,)(?=(?:(?:s|m|t|ve|ll|d|re)\s)|\s|$)|(\(|\)|\[|\]|\{|\})/u';

    public static function cleanTitle(string $title): string
    {
        $title = str_replace('&', 'and', $title);
        $title = preg_replace(self::SCENIFY_REPLACE, ' ', $title) ?? $title;
        $title = preg_replace(self::SCENIFY_REMOVE, '', $title) ?? $title;

        return $title;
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

    public static function titleThe(string $title): string
    {
        if (trim($title) === '') {
            return '';
        }

        return preg_replace(self::TITLE_PREFIX, '$2, $1$3', $title) ?? $title;
    }

    public static function cleanTitleThe(string $title): string
    {
        if (preg_match(self::TITLE_PREFIX, $title, $match) !== 1) {
            return self::cleanTitle($title);
        }

        return trim(self::cleanTitle($match[2])) . ', ' . $match[1] . self::cleanTitle($match[3]);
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
