<?php

declare(strict_types=1);

namespace App\Web\Help;

/**
 * Finds the pages that hold every word of a search, the closest first.
 *
 * A page whose title holds every word comes first, then one whose description, headings or folds
 * hold the rest, then one whose text does. Pages of one kind keep the menu's order.
 */
final readonly class HelpSearch
{
    /** How much of a page's text a hit shows before its first word, and from there on, in characters. */
    private const int EXCERPT_BEFORE = 60;
    private const int EXCERPT_AFTER = 130;

    /**
     * @param array<string, string> $texts Each page's text by its path, as the build writes it.
     */
    public function __construct(
        private array $texts,
    ) {}

    /**
     * The words of a search, in lower case, each once.
     *
     * @return list<string>
     */
    public static function words(string $query): array
    {
        return array_values(array_unique(preg_split('/\s+/u', mb_strtolower(trim($query)), -1, PREG_SPLIT_NO_EMPTY) ?: []));
    }

    /**
     * The pages that hold every word, and none for a search with no word.
     *
     * @return list<HelpSearchHit>
     */
    public function hits(HelpIndex $index, string $query): array
    {
        $words = self::words($query);
        if ($words === []) {
            return [];
        }

        $byTitle   = [];
        $byHeader  = [];
        $byText    = [];
        foreach ($index->pages() as $page) {
            $title  = mb_strtolower($page->title);
            $header = $title . ' ' . mb_strtolower($page->description . ' ' . implode(' ', array_column($page->toc, 'text')) . ' ' . implode(' ', $page->folds));
            $text   = $this->texts[$page->path] ?? '';
            $missing = self::missing($words, $header);
            if (self::missing($words, $title) === []) {
                $byTitle[] = new HelpSearchHit($page, $page->description);
            } elseif ($missing === []) {
                $byHeader[] = new HelpSearchHit($page, $page->description);
            } elseif (self::missing($missing, mb_strtolower($text)) === []) {
                $byText[] = new HelpSearchHit($page, self::excerpt($text, $missing[0]));
            }
        }

        return [...$byTitle, ...$byHeader, ...$byText];
    }

    /**
     * The words a text does not hold.
     *
     * @param list<string> $words
     * @return list<string>
     */
    private static function missing(array $words, string $text): array
    {
        return array_values(array_filter($words, static fn(string $word): bool => !str_contains($text, $word)));
    }

    /** The part of a text around a word, cut at spaces, with an ellipsis where it was cut. */
    private static function excerpt(string $text, string $word): string
    {
        $at    = mb_stripos($text, $word);
        $at    = $at === false ? 0 : $at;
        $start = max(0, $at - self::EXCERPT_BEFORE);
        $part  = mb_substr($text, $start, $at - $start + self::EXCERPT_AFTER);
        if ($start > 0) {
            $space = mb_strpos($part, ' ');
            $part  = '…' . ($space === false || $space >= $at - $start ? $part : mb_substr($part, $space + 1));
        }
        if ($at + self::EXCERPT_AFTER < mb_strlen($text)) {
            $space = mb_strrpos($part, ' ');
            $part  = ($space === false ? $part : mb_substr($part, 0, $space)) . '…';
        }

        return $part;
    }
}
