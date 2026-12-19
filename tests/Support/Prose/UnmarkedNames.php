<?php

declare(strict_types=1);

namespace Tests\Support\Prose;

/**
 * Finds each name of a {@see UiNameList} that a text names without its mark.
 *
 * A few cases are no finding, because the guard cannot tell a name there from a plain word. A
 * name of one word that opens a sentence is capitalized as every first word is, a name inside a
 * quotation copies another text, a name that a hyphen opens is a switch of a command line, and a
 * name that a capitalized word, a number, an ampersand, or
 * an arrow joins is part of a longer name, such as Media Server in Plex Media Server. Every other
 * plain use of a name is an exception, which allows the name in the texts that hold its words, or
 * on one help page that is about another app, and says why.
 */
final class UnmarkedNames
{
    /**
     * The words from which a text of Tabularr reads as long, so it marks only the names a person
     * must find or type. Forty words are two or three sentences of a setting's description.
     */
    public const int LONG_TEXT_WORDS = 40;

    /** @var array<int, true> The exceptions that allowed a name, by their index. */
    private array $used = [];

    /**
     * @param list<array{name: string|list<string>, sentence?: string, page?: string, why: string}> $exceptions
     */
    public function __construct(
        private readonly UiNameList $list,
        private readonly array $exceptions = [],
    ) {}

    /**
     * Each name the text writes without its mark, with the line it is on and where it stands in
     * the text.
     *
     * @return list<array{name: string, line: int, text: string, offset: int, length: int}>
     */
    public function in(MarkupText $text): array
    {
        if (self::isDense($text)) {
            return [];
        }
        $scan = (string) preg_replace_callback(
            '/' . MarkupText::MARK_OPEN . '.*?' . MarkupText::MARK_CLOSE . '/us',
            static fn(array $mark): string => MarkupText::OBJECT . str_repeat(' ', max(0, strlen($mark[0]) - strlen(MarkupText::OBJECT))),
            $text->text,
        );
        $found = $this->list->find($scan);

        $plain = $text->plain();
        // A text that is one name and nothing else, such as "Add Rule…", is the control's own label.
        if ($this->list->has((string) preg_replace('/[\s.…:]+$/u', '', $plain))) {
            return [];
        }
        $findings = [];
        foreach ($found as $match) {
            if ($text->kind === 'plain text') {
                $match = self::withWholePath($scan, $match);
            }
            $single = !str_contains($match['name'], ' ');
            if (($single && self::opensSentence($scan, $match['offset']))
                || self::isASwitch($scan, $match['offset'])
                || self::isCode($scan, $match)
                || self::isQuoted($scan, $match['offset'])
                || $this->isPartOfALongerName($scan, $match)) {
                continue;
            }
            if ($this->allows($match['name'], $plain, $text->file)) {
                continue;
            }
            $findings[] = ['name' => $match['name'], 'line' => $text->lineAt($match['offset']), 'text' => $plain, 'offset' => $match['offset'], 'length' => $match['length']];
        }

        return $findings;
    }

    /**
     * Whether a text marks only the names a person must find or type, as CODING_STANDARDS "Prose
     * — text the user reads" lets a long text and a step list do, so the guard asks no mark of
     * it. A long text is one of Tabularr's own of {@see self::LONG_TEXT_WORDS} words or more, such
     * as a long setting description, and a step list's step is any length. A help page marks every
     * name, because a guide is read to find each control it names.
     */
    public static function isDense(MarkupText $text): bool
    {
        return $text->kind !== 'help page' && ($text->step || $text->wordCount() >= self::LONG_TEXT_WORDS);
    }

    /**
     * The exceptions that allowed no name in the texts read so far, which a test reports, so the
     * list holds only the sentences that still need it.
     *
     * @return list<array{name: string|list<string>, sentence?: string, page?: string, why: string}>
     */
    public function unusedExceptions(): array
    {
        return array_values(array_filter(
            $this->exceptions,
            fn(int $index): bool => !isset($this->used[$index]),
            ARRAY_FILTER_USE_KEY,
        ));
    }

    /**
     * Whether an exception allows the name in a text, which it does when the text holds its words,
     * or when the text is on its page. `JoinedTexts` asks it for a page's path a sentence joins.
     */
    public function allows(string $name, string $plain, string $file): bool
    {
        foreach ($this->exceptions as $index => $exception) {
            if (!in_array($name, (array) $exception['name'], true)) {
                continue;
            }
            if (isset($exception['page']) ? $file === $exception['page'] : isset($exception['sentence']) && str_contains($plain, $exception['sentence'])) {
                $this->used[$index] = true;

                return true;
            }
        }

        return false;
    }

    /**
     * Whether a hyphen opens the word at `$offset` after a space or at the start of the text, so it
     * is a switch of a command line, such as -File of powershell.exe, which names no control.
     */
    private static function isASwitch(string $text, int $offset): bool
    {
        return preg_match('/(?:^|[ \x{00A0}])--?$/u', substr($text, 0, $offset)) === 1;
    }

    /**
     * Whether the match is a word of code rather than a name: a key that `=` gives a value, as in a
     * log line's "Skipped=3", a class or a function that `::` or `(` follows, a part of a class's
     * name that a backslash joins, or a word inside the `#[...]` of an attribute.
     *
     * @param array{name: string, offset: int, length: int} $match
     */
    private static function isCode(string $text, array $match): bool
    {
        $after = substr($text, $match['offset'] + $match['length'], 2);
        $before = substr($text, 0, $match['offset']);

        return str_starts_with($after, '=') || str_starts_with($after, '::') || str_starts_with($after, '(') || str_starts_with($after, '\\')
            || str_ends_with($before, '\\') || preg_match('/#\[[^\]]*$/', $before) === 1;
    }

    /**
     * Whether the word at `$offset` is inside a quotation, which copies another text, such as a
     * message that shows no mark or another app's setting that the quotation marks set apart.
     */
    private static function isQuoted(string $text, int $offset): bool
    {
        $before = substr($text, 0, $offset);

        return substr_count($before, '"') % 2 === 1 || substr_count($before, '“') > substr_count($before, '”');
    }

    /**
     * Whether the word at `$offset` is the first of its sentence, of a quotation, or of an inline
     * element, where a value such as "No title" opens beside its label, or the first after the
     * dash that opens an item of a list, after the tag in brackets that opens a log line, or at
     * the start of a line of a message whose lines say one thing each.
     */
    private static function opensSentence(string $text, int $offset): bool
    {
        $raw = substr($text, 0, $offset);
        if (preg_match('/\n[ \x{00A0}]*$/u', $raw) === 1) {
            return true;
        }
        $before = rtrim(str_replace([MarkupText::OBJECT, "\u{00A0}"], ' ', $raw));

        return $before === '' || preg_match('/(?:[.?!:…"“‘(·•|]|' . MarkupText::EDGE . ')$/u', $before) === 1
            || preg_match('/^\s*(?:-|\[\p{L}[^\]]*\])$/u', $before) === 1;
    }

    /**
     * The match with the rest of its navigation path, when it is a path that an arrow and further
     * capitalized words go on from, such as Settings → Media Tools → Custom Executable Paths, which
     * is one name a person follows to its section, so the whole path takes the mark. It is asked of
     * a plain text alone, because a guide writes the paths of other apps, such as macOS's System
     * Settings → General → Login Items, which go on from words a Settings path of Tabularr shares.
     *
     * @param array{name: string, offset: int, length: int} $match
     * @return array{name: string, offset: int, length: int}
     */
    private static function withWholePath(string $text, array $match): array
    {
        if (!str_contains($match['name'], '→')) {
            return $match;
        }
        $word = '[\p{Lu}\p{N}][\p{L}\p{N}\'’\-]*';
        $segment = '[ \x{00A0}]+→[ \x{00A0}]+' . $word . '(?:[ \x{00A0}]+(?:&[ \x{00A0}]+)?' . $word . ')*';
        if (preg_match('/^(?:' . $segment . ')+/u', substr($text, $match['offset'] + $match['length']), $rest) !== 1) {
            return $match;
        }
        $length = $match['length'] + strlen($rest[0]);

        return [
            'name' => $match['name'] . preg_replace('/[ \x{00A0}]+/u', ' ', $rest[0]),
            'offset' => $match['offset'],
            'length' => $length,
        ];
    }

    /**
     * Whether a capitalized word joins the match by a space before or after it, or a number after
     * it, as in the title Episode 5 that a server makes up, or an ampersand
     * or an arrow joins another word to it, so the match is a part of a longer name, such as
     * Library Files in Plex's Scan Library Files or Groups in Users & Groups, even when the other
     * word is a name of the list too. A word before it that opens the sentence is capitalized as
     * every first word is, so it joins only when it names an app, as Plex does in Plex Media
     * Server, because an opening verb such as Open or Choose is a name of the list as well.
     *
     * @param array{name: string, offset: int, length: int} $match
     */
    private function isPartOfALongerName(string $text, array $match): bool
    {
        $before = substr($text, 0, $match['offset']);
        if (preg_match('/[\p{L}\p{N}][ \x{00A0}]+[&→][ \x{00A0}]+$/u', $before) === 1) {
            return true;
        }
        if (preg_match('/(\p{Lu}[\p{L}\p{N}\'’\-]*)[ \x{00A0}]+$/u', $before, $word, PREG_OFFSET_CAPTURE) === 1
            && (!self::opensSentence($text, $word[1][1]) || $this->list->isOtherName($word[1][0]))) {
            return true;
        }
        $after = substr($text, $match['offset'] + $match['length']);

        return preg_match('/^(?:[ \x{00A0}]+[\p{Lu}\p{N}]|[ \x{00A0}]+[&→][ \x{00A0}]+[\p{L}\p{N}])/u', $after) === 1;
    }
}
