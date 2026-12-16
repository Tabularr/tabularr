<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Parsing;

/**
 * What a VobSub `.idx` index says of each language it holds, in the order of the index.
 *
 * An index opens each language with an `id:` line and names each picture of it on a `timestamp:`
 * line. mkvmerge makes one track for each language that has a picture and none for a language
 * without one, so both lists leave such a language out and stand beside mkvmerge's own list.
 */
final class VobSubIndex
{
    /** The code Hebrew had when DVDs came out, which mkvmerge reads as Hebrew too. */
    private const array OLD_CODES = ['iw' => 'he'];

    /**
     * How many pictures each language has.
     *
     * @return list<int>
     */
    public static function pictureCounts(string $idx): array
    {
        return array_column(self::held($idx), 'pictures');
    }

    /**
     * The two-letter code of each language, lowercase as the `id:` line gives it, or an empty text
     * for a language that has none, such as `--`.
     *
     * @return list<string>
     */
    public static function languageCodes(string $idx): array
    {
        return array_column(self::held($idx), 'code');
    }

    /** Whether the text is a VobSub index, whose first line says so, as mkvmerge reads it. */
    public static function isIndex(string $idx): bool
    {
        return preg_match('/^(?:\xEF\xBB\xBF)?# VobSub index file, v/i', $idx) === 1;
    }

    /** @return list<array{code: string, pictures: int}> */
    private static function held(string $idx): array
    {
        $languages = [];
        $current = -1;
        foreach (preg_split('/\r\n|\r|\n/', $idx) ?: [] as $line) {
            if (str_starts_with($line, 'id:')) {
                $languages[++$current] = ['code' => preg_match('/^id:\s*([a-z]{2})\b/i', $line, $match) === 1 ? self::OLD_CODES[strtolower($match[1])] ?? strtolower($match[1]) : '', 'pictures' => 0];
            } elseif (str_starts_with($line, 'timestamp:')) {
                // A picture before the first language belongs to a language the index does not name.
                $current = max(0, $current);
                $languages[$current] ??= ['code' => '', 'pictures' => 0];
                $languages[$current]['pictures']++;
            }
        }

        return array_values(array_filter($languages, static fn(array $language): bool => $language['pictures'] > 0));
    }
}
