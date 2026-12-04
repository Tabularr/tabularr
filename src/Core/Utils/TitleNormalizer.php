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
     * A title in each script whose first transliteration makes ICU load a table of its own: Han,
     * kana, Hangul, and Cyrillic. Han is the one that costs, 76 ms on the development host, because
     * ICU reads its whole reading table, and the others take under a millisecond each.
     */
    private const string WARM_SAMPLE = "\u{7A7A}\u{306E}\u{5883}\u{754C} \u{30AB}\u{30E9} \u{C9C4}\u{ACA9} \u{041A}\u{0430}\u{0440}\u{0430}";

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
     * Compiles the transliterator and has ICU load the tables of the scripts titles are written
     * in, so the first title in Chinese or Japanese that a page compares does not wait for them.
     *
     * Title Matching compares each candidate's names with the folder's name, and the first
     * name written in Han characters took 84 ms of the page from a newly started worker: 7.7 ms to
     * compile the rules and 76 ms for ICU to read its Han table. A web worker calls this once,
     * after its first response is sent, through {@see \App\Web\WebKernel::warmBetweenRequests()}.
     * The table stays loaded for the whole process, so a later worker of the same server pays only
     * the compile.
     */
    public static function warm(): void
    {
        self::foldToAscii(self::WARM_SAMPLE);
    }

    /** Whether this process has compiled the transliterator, which {@see warm()} does. */
    public static function isWarm(): bool
    {
        return self::$transliterator !== null;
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
