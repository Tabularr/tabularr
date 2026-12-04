<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeText;

use App\Core\Utils\TitleNormalizer;

/**
 * Whether a provider's name for a season says more than its number. TMDB names most seasons
 * "Season 2", "Specials", "Miniseries", or the same in the language it was asked in, and such a name
 * is no better than the Season N that Plex shows anyway. A name with a word of its own, such as
 * "The Final Season", "Part 1", or "Volume 3", or with a number other than the season's, such as the
 * year "2024" for season 3, says more.
 */
final class SeasonName
{
    /**
     * The words that name a season, specials, or a miniseries, folded to ASCII as
     * {@see TitleNormalizer::normalize()} folds them, in the languages the providers answer in.
     * "di" and "ji" are Chinese 第 and 季, and "shizun" and "sijeun" are the Japanese and Korean words.
     */
    private const array WORDS = [
        'season' => 1, 'seasons' => 1, 'series' => 1, 'specials' => 1, 'special' => 1, 'extras' => 1,
        'miniseries' => 1, 'mini' => 1, 'limited' => 1, 'tv' => 1, 'staffel' => 1, 'saison' => 1, 'serie' => 1,
        'temporada' => 1, 'stagione' => 1, 'seizoen' => 1, 'sasong' => 1, 'saeson' => 1, 'sesong' => 1,
        'kausi' => 1, 'sezon' => 1, 'sezona' => 1, 'sezonul' => 1, 'evad' => 1, 'specialer' => 1,
        'speciale' => 1, 'especiales' => 1, 'especial' => 1, 'speciali' => 1, 'specjalne' => 1, 'shizun' => 1,
        'sijeun' => 1, 'di' => 1, 'ji' => 1, 'the' => 1, 'no' => 1,
    ];

    /** Number words up to twelve and Roman numerals up to twenty, as the providers spell a season's number. */
    private const array NUMBERS = [
        'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8,
        'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'i' => 1, 'ii' => 2, 'iii' => 3, 'iv' => 4,
        'v' => 5, 'vi' => 6, 'vii' => 7, 'viii' => 8, 'ix' => 9, 'x' => 10, 'xi' => 11, 'xii' => 12,
        'xiii' => 13, 'xiv' => 14, 'xv' => 15, 'xvi' => 16, 'xvii' => 17, 'xviii' => 18, 'xix' => 19, 'xx' => 20,
    ];

    /** Whether `$name` says more of season `$season` than its number does. */
    public static function saysMore(?string $name, int $season): bool
    {
        $folded = TitleNormalizer::normalize($name ?? '');
        // A provider's own key, such as "season_4.0", spells the number with a decimal point.
        $folded = preg_replace('/(\d+)\.0\b/', '$1', $folded) ?? $folded;
        // Letters and digits part, because a transliterated 第2季 is "di2ji".
        preg_match_all('/[a-z]+|\d+/', $folded, $found);
        if ($found[0] === []) {
            // A name of signs alone, such as "♪♪", is a name, while an empty one is none.
            return trim($name ?? '') !== '';
        }
        foreach ($found[0] as $word) {
            $number = ctype_digit($word) ? (int) $word : self::NUMBERS[$word] ?? null;
            if ($number !== null ? $number !== $season : !isset(self::WORDS[$word])) {
                return true;
            }
        }

        return false;
    }
}
