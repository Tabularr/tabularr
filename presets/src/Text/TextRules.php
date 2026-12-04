<?php

declare(strict_types=1);

namespace PresetSite\Text;

use Normalizer;
use Transliterator;

/**
 * What the site asks of text that strangers wrote and visitors read.
 *
 * It is plain text with nothing hidden in it, without an address, and without a word that mixes
 * alphabets, because such a word passes for another one.
 */
final class TextRules
{
    /**
     * Characters that show nothing or reverse the order of those after them, and line breaks. A selector of
     * an emoji's picture is one after a letter, a mark, a space, or a digit that is no keycap.
     */
    private const string HIDDEN = '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}\p{Co}\p{Cn}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2800}\x{3164}\x{FE00}-\x{FE0E}\x{FFA0}\x{FFFD}\x{E0100}-\x{E01EF}]'
        . '|(?:^|(?!\x{2139})[\p{L}\p{M}\p{Z}])\x{FE0F}|[\p{N}#*]\x{FE0F}(?!\x{20E3})/u';

    /** A joiner between two characters makes one emoji of several, which is no hidden character. */
    private const string JOINER = '/(?<=\p{So}|\x{FE0F}|\p{Sk})\x{200D}(?=\p{So})/u';

    /**
     * The endings an address most often has, after a letter or a digit of any alphabet, and a numbered address
     * with a path or a port. A file's extension is none of them, and a version is no address.
     */
    private const string ADDRESS = '~://|\bwww\.|\S@\S+\.\S|(?<![\d.])\d{1,3}(?:\.\d{1,3}){3}(?:/|:\d)'
        . '|(?<=[\p{L}\p{M}\p{N}])\.(?:com|net|org|io|dev|app|info|biz|xyz|site|online|shop|store|club|top|link|click|me|co|tv|gg|ly|to|ru|cn|de|uk|eu|us|page|live|pro|cc'
        . '|ai|social|chat|blog|lol|icu|vip|tech|space|website|zone|news|wiki|win|bid)(?![\p{L}\p{N}])~iu';

    /** More than three marks over one letter draw over the lines around it. */
    private const string STACKED = '/\p{M}{4}/u';

    /** The alphabets that have letters like those of another. */
    private const array SCRIPTS = ['Latin', 'Cyrillic', 'Greek', 'Armenian', 'Cherokee', 'Coptic', 'Georgian', 'Lisu', 'Deseret', 'Osage'];

    /** A sign or a letter that passes for another letter, and the one it is compared as. */
    private const array ALIKE = ['0' => 'o', '1' => 'l', 'i' => 'l', '|' => 'l', '5' => 's', '$' => 's', '3' => 'e', '@' => 'a'];

    /** What is wrong with a text as a sentence's end, such as "has an address in it", or null. */
    public static function problem(string $text): ?string
    {
        if (preg_match('//u', $text) !== 1) {
            return 'has characters that cannot be read';
        }
        $plain  = preg_replace(self::JOINER, '', $text) ?? "\0";
        $folded = self::folded($plain);

        return match (true) {
            self::has(self::HIDDEN, $plain)   => 'has a character that cannot be seen',
            self::has(self::STACKED, $plain)  => 'has a letter under too many marks',
            self::has(self::ADDRESS, $folded) => 'has an address in it',
            self::mixedWord($folded) !== null => 'has a word that mixes two alphabets',
            default                           => null,
        };
    }

    /**
     * A text with each letter, digit, and dot that is written another way as its plain form, such as the
     * full width and the bold ones. What is compared is this form, and what is shown is the text.
     */
    public static function folded(string $text): string
    {
        // The micro sign is no letter of a word, and its plain form would be a Greek one.
        $folded = normalizer_normalize(strtr($text, ["\u{00B5}" => 'u']), Normalizer::FORM_KC);

        return $folded === false ? "\0" : strtr($folded, ["\u{3002}" => '.']);
    }

    /**
     * A text as it is compared with a word it must not pass for: its letters in Latin without marks, small
     * capitals and letters without a dot as the plain ones, what looks like a letter as that letter, and one
     * space between two words.
     */
    public static function skeleton(string $text): string
    {
        static $latin = null;
        $latin ??= Transliterator::create('Any-Latin; Latin-ASCII; Lower');
        $plain = $latin instanceof Transliterator ? $latin->transliterate(self::folded($text)) : false;

        return $plain === false ? "\0" : (string) preg_replace('/\s+/', ' ', strtr($plain, self::ALIKE));
    }

    /** The first word written in two alphabets, or null. */
    public static function mixedWord(string $text): ?string
    {
        if (preg_match_all('/[\p{L}\p{M}]+/u', $text, $words) === false) {
            return $text;
        }
        foreach ($words[0] as $word) {
            $scripts = array_filter(self::SCRIPTS, static fn(string $script): bool => preg_match('/\p{' . $script . '}/u', $word) === 1);
            if (count($scripts) > 1) {
                return $word;
            }
        }

        return null;
    }

    /** Whether a text has what a pattern finds. A pattern that could not be run counts as found. */
    private static function has(string $pattern, string $text): bool
    {
        return preg_match($pattern, $text) !== 0;
    }
}
