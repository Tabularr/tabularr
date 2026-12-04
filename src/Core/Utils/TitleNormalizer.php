<?php

declare(strict_types=1);

namespace App\Core\Utils;

use Transliterator;

/**
 * Folds a media title into a diacritic-insensitive, lowercased search key.
 *
 * The result is stored in `media_titles.title_normalized` at write time and the same
 * transform is applied to the user's search terms, so "amelie" matches "Amélie" and
 * "motorhead" matches "Motörhead". It is a stateless utility, called statically.
 */
final class TitleNormalizer
{
    /** The ICU rule chain: any script to Latin, accents stripped to ASCII, lowercased. */
    private const string TRANSLITERATOR_ID = 'Any-Latin; Latin-ASCII; Lower()';

    /** Compiled once per process, because compiling the rules costs far more than applying them. */
    private static ?Transliterator $transliterator = null;

    /**
     * Normalizes a title, or a search term, to its folded search key. Empty or
     * whitespace-only input answers an empty string.
     */
    public static function normalize(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        $folded = self::foldToAscii($trimmed);
        $collapsed = preg_replace('/\s+/', ' ', $folded);

        return trim($collapsed ?? $folded);
    }

    /**
     * Folds accented Unicode to lowercase ASCII. It prefers ext-intl's Transliterator,
     * which is the accurate one, and falls back to iconv when intl is unavailable.
     */
    private static function foldToAscii(string $value): string
    {
        if (mb_check_encoding($value, 'ASCII')) {
            return strtolower($value);
        }

        if (class_exists(Transliterator::class)) {
            $transliterator = self::$transliterator ??= Transliterator::create(self::TRANSLITERATOR_ID);
            if ($transliterator !== null) {
                $result = $transliterator->transliterate($value);
                if ($result !== false) {
                    return $result;
                }
            }
        }

        // Fallback: a best-effort iconv transliteration to ASCII. The notice it raises is
        // platform-dependent and suppressed, and a false return is handled below.
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if ($converted !== false) {
            return strtolower($converted);
        }

        return mb_strtolower($value);
    }
}
