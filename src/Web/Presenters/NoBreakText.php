<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * Joins the words of a markup string that read wrong when a line ends between them.
 *
 * A short word that starts a sentence joins the word after it, and so does a short word it
 * joined, so no sentence begins with a word left alone at a line's end. A number joins the
 * word after it, so a value never leaves its unit. The join is a no-break space in place of
 * the space. An icon counts as a word, so the spaces on either side of it stay two. Tags,
 * entities and the text of `code`, `kbd`, `pre`, `samp`, `script`, `style` and `textarea`
 * are kept as they are. `app/no-break-text` is the twin, and both read the cases in
 * tests/Fixtures/no-break-text.json.
 */
final readonly class NoBreakText
{
    /** The longest first word of a sentence, in characters, that joins the word after it. */
    public const int SENTENCE_START_MAX = 5;

    /** The longest word a sentence's first word joined that joins the next word in turn. */
    public const int FOLLOWER_MAX = 2;

    /** Elements whose text is kept exactly. */
    private const array VERBATIM = ['code', 'kbd', 'pre', 'samp', 'script', 'style', 'textarea'];

    /** Elements that end the run of words before them, so no join crosses them. */
    private const array BREAKS = [
        'address', 'article', 'aside', 'blockquote', 'br', 'button', 'dd', 'div', 'dl', 'dt', 'figure', 'footer',
        'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'input', 'li', 'ol', 'p', 'section', 'select',
        'table', 'td', 'th', 'tr', 'ul',
    ];

    /** Elements that draw something with no text of their own, which read as a word. */
    private const array ATOMS = ['i', 'img', 'svg'];

    private const string ENTITY = '&(?:#\d+|#x[0-9a-fA-F]+|[a-zA-Z][a-zA-Z0-9]*);';

    /** The markup with its joined spaces written as `&nbsp;`. */
    public static function html(string $html): string
    {
        if ($html === '' || preg_match('/[ \t\r\n\f]/', $html) !== 1) {
            return $html;
        }
        $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $html;
        }

        // Each item is a word, a space or a break. A space records where it sits in $parts.
        /** @var list<array{kind: 'word'|'space'|'break', text: string, part: int, offset: int, length: int}> $items */
        $items = [];
        $verbatim = 0;
        foreach ($parts as $index => $part) {
            if ($index % 2 === 1) {
                $tag = self::tagName($part);
                if (in_array($tag['name'], self::VERBATIM, true)) {
                    $verbatim = max(0, $verbatim + ($tag['closing'] ? -1 : 1));
                    $items[] = self::item('break');
                } elseif (in_array($tag['name'], self::BREAKS, true)) {
                    $items[] = self::item('break');
                } elseif (!$tag['closing'] && in_array($tag['name'], self::ATOMS, true)
                    && ($items === [] || $items[array_key_last($items)]['kind'] !== 'word')) {
                    // An icon after a space is a word of its own. Glued to a word, it is part of it.
                    $items[] = self::item('word');
                }
                continue;
            }
            if ($verbatim > 0 || preg_match_all('/[ \t\r\n\f]+|[^ \t\r\n\f]+/', $part, $chunks, PREG_OFFSET_CAPTURE) < 1) {
                continue;
            }
            foreach ($chunks[0] as [$chunk, $offset]) {
                $last = $items === [] ? null : array_key_last($items);
                if (preg_match('/^[ \t\r\n\f]/', $chunk) === 1) {
                    $items[] = self::item('space', '', $index, $offset, strlen($chunk));
                } elseif ($last !== null && $items[$last]['kind'] === 'word') {
                    // No space came between, as across an inline tag, so it is the same word.
                    $items[$last]['text'] .= $chunk;
                } else {
                    $items[] = self::item('word', $chunk);
                }
            }
        }

        $edits = [];
        foreach (self::joins($items) as $spaces) {
            // The gap's first space becomes `&nbsp;` and the rest go.
            foreach ($spaces as $position => $space) {
                $edits[$space['part']][] = [$space['offset'], $space['length'], $position === 0 ? '&nbsp;' : ''];
            }
        }
        if ($edits === []) {
            return $html;
        }
        foreach ($edits as $index => $list) {
            usort($list, static fn(array $a, array $b): int => $b[0] <=> $a[0]);
            foreach ($list as [$offset, $length, $replacement]) {
                $parts[$index] = substr_replace($parts[$index], $replacement, $offset, $length);
            }
        }

        return implode('', $parts);
    }

    /**
     * One word, space or break.
     *
     * @param 'word'|'space'|'break' $kind
     * @return array{kind: 'word'|'space'|'break', text: string, part: int, offset: int, length: int}
     */
    private static function item(string $kind, string $text = '', int $part = 0, int $offset = 0, int $length = 0): array
    {
        return ['kind' => $kind, 'text' => $text, 'part' => $part, 'offset' => $offset, 'length' => $length];
    }

    /**
     * The spaces of each gap that joins, one list per gap.
     *
     * A sentence's first word joins when it is short. A short word it joined joins the next
     * word in turn, once. A number joins a word that starts like a unit. A word that ends a
     * sentence joins nothing.
     *
     * @param list<array{kind: 'word'|'space'|'break', text: string, part: int, offset: int, length: int}> $items
     * @return list<list<array{kind: 'word'|'space'|'break', text: string, part: int, offset: int, length: int}>>
     */
    private static function joins(array $items): array
    {
        $joins = [];
        $before = null;
        $word = null;
        $spaces = [];
        $onward = false;
        foreach ($items as $item) {
            if ($item['kind'] === 'break') {
                [$before, $word, $spaces, $onward] = [null, null, [], false];
            } elseif ($item['kind'] === 'space') {
                if ($word !== null) {
                    $spaces[] = $item;
                }
            } else {
                $next = $item['text'];
                if ($word !== null) {
                    $start = $before !== null && self::endsSentence($before) && self::length($word) <= self::SENTENCE_START_MAX;
                    $join = !self::endsSentence($word) && ($start || $onward || (self::isNumber($word) && self::startsUnit($next)));
                    if ($join) {
                        $joins[] = $spaces;
                    }
                    $onward = $join && $start && !$onward && self::length($next) <= self::FOLLOWER_MAX;
                }
                [$before, $word, $spaces] = [$word, $next, []];
            }
        }

        return $joins;
    }

    /** @return array{name: string, closing: bool} */
    private static function tagName(string $tag): array
    {
        if (preg_match('/^<\s*(\/?)\s*([a-zA-Z][a-zA-Z0-9-]*)/', $tag, $match) !== 1) {
            return ['name' => '', 'closing' => false];
        }

        return ['name' => strtolower($match[2]), 'closing' => $match[1] === '/'];
    }

    /** The word's length as read, an entity counting as one character. */
    private static function length(string $word): int
    {
        return mb_strlen((string) preg_replace('/' . self::ENTITY . '/', 'x', $word));
    }

    /** A word ending in a full stop, a question mark or an exclamation mark, before any closing quote. */
    private static function endsSentence(string $word): bool
    {
        return preg_match('/[.!?](?:["\')\]’”»]|&(?:quot|apos|rsquo|rdquo|raquo|#0*39|#x0*27);)*$/u', $word) === 1;
    }

    private static function isNumber(string $word): bool
    {
        return preg_match('/^[+\-−]?\d(?:[\d.,]*\d)?$/u', $word) === 1;
    }

    /** A word a number's unit can be: it starts with a letter, a percent or a degree sign. */
    private static function startsUnit(string $word): bool
    {
        return preg_match('/^(?:\p{L}|%|°|&(?:deg|percnt);)/u', $word) === 1;
    }
}
