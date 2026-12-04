<?php

declare(strict_types=1);

namespace App\Library\Merge;

use App\Core\Utils\LanguageUtils;

/**
 * Tells what a metadata provider holds in a chosen language from what it answers where it holds nothing.
 *
 * TMDB and TheTVDB answer a title they have no translation of under its original name, and TMDB names such
 * an episode or season with a word and its number, as `Folge 3`. Either goes behind every other
 * source's, because a person who chose German wants no Japanese name in place of Sonarr's.
 */
final readonly class UntranslatedText
{
    /** Names that stand for one written language, so a title in one is a title in the other. */
    private const array SAME = [['Chinese', 'Cantonese'], ['Norwegian', 'Norwegian Bokmal', 'Norwegian Nynorsk'], ['Serbo-Croatian', 'Serbian', 'Croatian']];

    public function __construct(private LanguageUtils $languages) {}

    /**
     * Whether a provider's title is the original one, in another language than the chosen one.
     *
     * @param string $originalLanguage The language's name, as `Japanese`.
     * @param string $chosen The chosen language's tag, as `de` or `es-MX`.
     */
    public function isTitle(string $title, string $original, string $originalLanguage, string $chosen): bool
    {
        $language = $this->languages->nameFromProviderCode(explode('-', $chosen)[0]);

        return trim($title) !== '' && trim($title) === trim($original)
            && $originalLanguage !== '' && $language !== null && !self::isSame($originalLanguage, $language);
    }

    /** Whether the name of an episode or a season is a word and a number alone, with no summary beside it. */
    public static function isName(string $name, bool $hasSummary): bool
    {
        return !$hasSummary && preg_match('/^(?:\p{L}+\.?\s*\d+|\d+\.?\s*\p{L}+|\p{L}\s*\d+\s*\p{L})$/u', trim($name)) === 1;
    }

    /**
     * An order with the given sources behind the rest.
     *
     * @param list<string> $order
     * @param list<string> $sources
     * @return list<string>
     */
    public static function last(array $order, array $sources): array
    {
        return $sources === [] ? $order : [...array_values(array_diff($order, $sources)), ...array_values(array_intersect($order, $sources))];
    }

    private static function isSame(string $one, string $other): bool
    {
        return $one === $other || array_any(self::SAME, static fn(array $names): bool => in_array($one, $names, true) && in_array($other, $names, true));
    }
}
