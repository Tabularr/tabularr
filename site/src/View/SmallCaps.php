<?php

declare(strict_types=1);

namespace Site\View;

/**
 * Decides which small headings the websites draw in capitals, through the `caps` class of
 * `site.css`.
 *
 * The small headings were in capitals because each once was a single word, such as FLAT or TREE.
 * A heading that is a single word, a number, or a name keeps its capitals, and one that reads as a
 * phrase or a sentence, such as "Make it yours", shows as written. Headings that stand together as
 * one set, such as the group headings of a menu or the head cells of a table, are decided together,
 * so one set never mixes capitals with sentence case.
 */
final class SmallCaps
{
    /** The class that draws a heading in capitals. */
    public const string CLASS_NAME = 'caps';

    /** @var list<string> The names of more than one word that keep their capitals. */
    private const array NAMES = [
        '/^Version \d[\d.]*(?: beta)?$/D',
        '/^Auto Tagging$/D',
        '/^Media Table$/D',
        '/^New Subtitles$/D',
    ];

    /**
     * Whether a heading may show in capitals: a single word, a number, a name, or a path of
     * those joined by slashes, such as "Presets / Collections".
     */
    public static function fits(string $text): bool
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($text === '') {
            return false;
        }
        foreach (explode(' / ', $text) as $part) {
            if (!self::isWordOrName($part)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether every heading of one set may show in capitals.
     *
     * @param list<string> $texts
     */
    public static function allFit(array $texts): bool
    {
        foreach ($texts as $text) {
            if (!self::fits($text)) {
                return false;
            }
        }

        return $texts !== [];
    }

    /**
     * The class attribute's value for headings of one set: the given classes, with `caps` added
     * when every heading of the set may show in capitals.
     *
     * @param list<string> $set
     */
    public static function classes(string $classes, array $set): string
    {
        return trim($classes . (self::allFit($set) ? ' ' . self::CLASS_NAME : ''));
    }

    /**
     * Marks the head cells of each table head whose cells are all words or names, so a table's
     * head row shows in capitals as one set or as written as one set.
     */
    public static function markTableHeads(string $html): string
    {
        return (string) preg_replace_callback('#<thead>.*?</thead>#s', static function (array $head): string {
            preg_match_all('#<th(?:\s[^>]*)?>(.*?)</th>#s', $head[0], $cells);
            $texts = array_map(static fn(string $cell): string => html_entity_decode(strip_tags($cell), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $cells[1]);

            return self::allFit($texts)
                ? (string) preg_replace('#<th(?=[\s>])(?![^>]*\bclass=)([^>]*)>#', '<th$1 class="' . self::CLASS_NAME . '">', $head[0])
                : $head[0];
        }, $html);
    }

    private static function isWordOrName(string $part): bool
    {
        if (preg_match('/^\S+$/u', $part) === 1) {
            return true;
        }
        foreach (self::NAMES as $name) {
            if (preg_match($name, $part) === 1) {
                return true;
            }
        }

        return false;
    }
}
