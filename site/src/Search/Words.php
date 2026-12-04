<?php

declare(strict_types=1);

namespace Site\Search;

/**
 * Folds text to plain lowercase letters and splits it into words, the one way search reads text.
 *
 * A word is a run of letters and digits, so `Idempotency-Key` is two words and `x265` is one.
 */
final class Words
{
    /** The accented lowercase letters each plain spelling folds from. */
    private const array ACCENTED = [
        'a'  => 'àáâãäåāăą',
        'c'  => 'çćĉċč',
        'd'  => 'ďđð',
        'e'  => 'èéêëēĕėęě',
        'g'  => 'ĝğġģ',
        'h'  => 'ĥħ',
        'i'  => 'ìíîïĩīĭįı',
        'j'  => 'ĵ',
        'k'  => 'ķ',
        'l'  => 'ĺļľŀł',
        'n'  => 'ñńņňŉ',
        'o'  => 'òóôõöøōŏő',
        'r'  => 'ŕŗř',
        's'  => 'śŝşšſ',
        't'  => 'ţťŧ',
        'u'  => 'ùúûüũūŭůűų',
        'w'  => 'ŵ',
        'y'  => 'ýÿŷ',
        'z'  => 'źżž',
        'ae' => 'æ',
        'oe' => 'œ',
        'ss' => 'ß',
        'th' => 'þ',
    ];

    /** @var array<string, string>|null */
    private static ?array $fold = null;

    /**
     * Lowercases the text and replaces each accented letter with its plain spelling.
     */
    public static function fold(string $text): string
    {
        $lower = preg_replace('/\p{Mn}+/u', '', mb_strtolower($text)) ?? '';

        return strtr($lower, self::$fold ??= self::foldMap());
    }

    /**
     * The folded words of the text, in order.
     *
     * @return list<string>
     */
    public static function split(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', self::fold($text), $matches);

        return $matches[0];
    }

    /**
     * The folded words between spaces, with a space at each end, so `str_contains($key, ' ' . $word)`
     * asks whether a word starts with `$word`.
     */
    public static function key(string $text): string
    {
        return ' ' . implode(' ', self::split($text)) . ' ';
    }

    /**
     * @return array<string, string>
     */
    private static function foldMap(): array
    {
        $map = [];
        foreach (self::ACCENTED as $plain => $letters) {
            foreach (mb_str_split($letters) as $letter) {
                $map[$letter] = $plain;
            }
        }

        return $map;
    }
}
