<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis\Language;

/**
 * Tells two close languages apart by how they spell the words they share.
 *
 * Danish and Norwegian write the same letters and mostly the same words, and so do Croatian and
 * Serbian, so a short text holds few words that only one of them lists. Their spelling differs in
 * nearly every line. Norwegian ends a word with two consonants, as in `takk`, and writes `ei` and
 * `øy` and a hard `k`, `p`, or `t`, where Danish writes `tak`, `ej` and `øj`, and a soft `g`, `b`, or
 * `d`. A word that neither list holds therefore still counts for the language that spells it so.
 */
final class NeighborSpellings
{
    private const string DANISH = '/ej|øj|æ|[^aeiouyæøå]ede$/u';

    private const string NORWEGIAN = '/(?:kk|tt|pp|mm|ll|nn|ss|gg)$|ei|øy|[aeiouyæøå](?:ke|pe)[nrt]?$/u';

    /**
     * Languages so alike that a line of one often holds more words of another's list. Lines of the
     * neighbor are therefore no sign of a subtitle in two languages.
     *
     * @var list<list<string>>
     */
    private const array SHARED_LINES = [['DA', 'NB', 'NN'], ['HR', 'SR'], ['ID', 'MS']];

    private function __construct() {}

    /**
     * The languages whose lines a text of one language may hold without being in two languages.
     *
     * @return list<string>
     */
    public static function sharingLinesWith(string $language): array
    {
        return array_find(self::SHARED_LINES, static fn(array $languages): bool => in_array($language, $languages, true)) ?? [$language];
    }

    /** Whether the spelling of these two languages is known to tell them apart. */
    public static function separates(string $language, string $other): bool
    {
        return self::group($language) !== null && self::group($language) === self::group($other)
            && self::spells($language) !== self::spells($other);
    }

    /** Whether a normalized word is spelled as one language spells it and as its neighbor does not. */
    public static function isWrittenIn(string $word, string $language): bool
    {
        if (self::group($language) === 'HR') {
            return SerboCroatianForms::spelledAs($word) === $language;
        }
        $danish = preg_match(self::DANISH, $word) === 1;
        $norwegian = preg_match(self::NORWEGIAN, $word) === 1;

        return $danish !== $norwegian && $danish === ($language === 'DA');
    }

    /** The first language of the neighbors a language belongs to, or null for one whose spelling is not listed. */
    private static function group(string $language): ?string
    {
        return match ($language) {
            'DA', 'NB', 'NN' => 'DA',
            'HR', 'SR' => 'HR',
            default => null,
        };
    }

    /** The spelling a language follows, which Bokmål and Nynorsk share. */
    private static function spells(string $language): string
    {
        return $language === 'NN' ? 'NB' : $language;
    }
}
