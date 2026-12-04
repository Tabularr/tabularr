<?php

declare(strict_types=1);

namespace App\MetadataProvider\Matching;

use App\Core\Utils\TitleNormalizer;

/**
 * How alike two titles are, from 0 to 1, after both are folded to one comparison key.
 *
 * | Pair | Score |
 * |---|---|
 * | The same key | 1 |
 * | The same once a leading article is dropped | {@see SAME_WITHOUT_ARTICLE} |
 * | The same once spaces are dropped, as "Sembreak" and "Sem Break" | {@see SAME_WITHOUT_SPACES} |
 * | The same two parts in the other order, as a title and its subtitle written either way round, or two neighboring words swapped | {@see SAME_PARTS_SWAPPED} |
 * | The same words in any other order, as "Dog Bites Man" and "Man Bites Dog" | {@see SAME_WORDS} |
 * | Anything else | The Dice coefficient of the keys' letter pairs, times {@see FUZZY_CEILING} |
 *
 * Any other reordering of the words, such as the first and last words swapped, names another
 * title as often as the same one, so it scores below the title floor of
 * {@see \App\Config\SettingsRegistry::METADATA_PROVIDER_MATCH_TITLE_FLOOR} and goes to a person.
 * A fuzzy score at most reaches {@see FUZZY_CEILING}, and {@see reaches()} lets such a score pass
 * a floor only when it is above it, so two names whose letter pairs match but whose words differ
 * also go to a person.
 *
 * The key is {@see TitleNormalizer}'s fold with `&` read as `and`, apostrophes dropped, other
 * punctuation as a space, and a trailing `, The` moved back to the front, as a library sorted
 * by title writes it.
 */
final class TitleSimilarity
{
    public const float SAME_WITHOUT_ARTICLE = 0.97;

    public const float SAME_WITHOUT_SPACES = 0.97;

    public const float SAME_PARTS_SWAPPED = 0.95;

    public const float SAME_WORDS = 0.89;

    public const float FUZZY_CEILING = 0.9;

    private const string ARTICLE_PATTERN = '/^(the|a|an) /';

    /** The comparison key of a title, '' for a title with no letter or digit. */
    public static function key(string $title): string
    {
        $folded = TitleNormalizer::normalize($title);
        $folded = preg_replace('/^(.+),\s*(the|a|an)$/', '$2 $1', $folded) ?? $folded;
        $folded = str_replace('&', ' and ', $folded);
        $folded = preg_replace("/['\u{2019}`]/u", '', $folded) ?? $folded;
        $folded = preg_replace('/[^a-z0-9]+/', ' ', $folded) ?? $folded;

        return trim($folded);
    }

    /** How alike two titles are, 0 when either has no key. */
    public static function similarity(string $left, string $right): float
    {
        $a = self::key($left);
        $b = self::key($right);
        if ($a === '' || $b === '') {
            return 0.0;
        }
        if ($a === $b) {
            return 1.0;
        }
        if (self::withoutArticle($a) === self::withoutArticle($b)) {
            return self::SAME_WITHOUT_ARTICLE;
        }
        if (str_replace(' ', '', $a) === str_replace(' ', '', $b)) {
            return self::SAME_WITHOUT_SPACES;
        }
        if (self::partsSwapped($a, $b)) {
            return self::SAME_PARTS_SWAPPED;
        }
        if (self::sortedWords($a) === self::sortedWords($b)) {
            return self::SAME_WORDS;
        }

        return self::dice(str_replace(' ', '', $a), str_replace(' ', '', $b)) * self::FUZZY_CEILING;
    }

    /**
     * Whether a title score passes a floor. A score no higher than {@see FUZZY_CEILING}, which a
     * fuzzy comparison or a reordering of the words gives, passes only when it is above the
     * floor, and a higher score passes when it reaches it.
     */
    public static function reaches(float $similarity, float $floor): bool
    {
        return $similarity <= self::FUZZY_CEILING ? $similarity > $floor : $similarity >= $floor;
    }

    /** The best similarity of a name against any of several titles, blanks skipped. */
    public static function best(string $name, string ...$titles): float
    {
        $best = 0.0;
        foreach ($titles as $title) {
            if ($title !== '') {
                $best = max($best, self::similarity($name, $title));
            }
        }

        return $best;
    }

    /**
     * How alike a cut name is to the start of a title: the title's key is cut to the length of
     * the name's key, with and without its leading article, and the best of the two is scored.
     * A title shorter than the name is scored whole.
     */
    public static function prefix(string $name, string $title): float
    {
        $nameKey = self::key($name);
        $titleKey = self::key($title);
        if ($nameKey === '' || $titleKey === '') {
            return 0.0;
        }
        $best = 0.0;
        foreach (array_unique([$titleKey, self::withoutArticle($titleKey)]) as $candidate) {
            $best = max($best, self::similarity($nameKey, rtrim(substr($candidate, 0, strlen($nameKey)))));
        }

        return $best;
    }

    /** The best {@see prefix()} of a cut name against any of several titles, blanks skipped. */
    public static function bestPrefix(string $name, string ...$titles): float
    {
        $best = 0.0;
        foreach ($titles as $title) {
            if ($title !== '') {
                $best = max($best, self::prefix($name, $title));
            }
        }

        return $best;
    }

    private static function withoutArticle(string $key): string
    {
        return preg_replace(self::ARTICLE_PATTERN, '', $key) ?? $key;
    }

    /**
     * Whether one key is the other cut in two and its parts written the other way round, as
     * "Jason Lives Friday the 13th Part VI" and "Friday the 13th Part VI: Jason Lives", or the
     * other with two neighboring words swapped, as "Muslim Magnum .357" and "Magnum Muslim .357".
     */
    private static function partsSwapped(string $a, string $b): bool
    {
        $words = explode(' ', $a);
        $n = count($words);
        for ($cut = 1; $cut < $n; $cut++) {
            if (implode(' ', [...array_slice($words, $cut), ...array_slice($words, 0, $cut)]) === $b) {
                return true;
            }
            $swapped = $words;
            [$swapped[$cut - 1], $swapped[$cut]] = [$words[$cut], $words[$cut - 1]];
            if (implode(' ', $swapped) === $b) {
                return true;
            }
        }

        return false;
    }

    private static function sortedWords(string $key): string
    {
        $words = explode(' ', $key);
        sort($words);

        return implode(' ', $words);
    }

    /** The Dice coefficient of two strings' letter pairs, counted with repeats. */
    private static function dice(string $a, string $b): float
    {
        if (strlen($a) < 2 || strlen($b) < 2) {
            return $a === $b ? 1.0 : 0.0;
        }
        $pairs = [];
        for ($i = 0, $n = strlen($a) - 1; $i < $n; $i++) {
            $pair = substr($a, $i, 2);
            $pairs[$pair] = ($pairs[$pair] ?? 0) + 1;
        }
        $shared = 0;
        for ($i = 0, $n = strlen($b) - 1; $i < $n; $i++) {
            $pair = substr($b, $i, 2);
            if (($pairs[$pair] ?? 0) > 0) {
                $pairs[$pair]--;
                $shared++;
            }
        }

        return 2 * $shared / (strlen($a) - 1 + strlen($b) - 1);
    }
}
