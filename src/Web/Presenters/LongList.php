<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * A list with more rows than a page can hold without a pause. The view writes such a list as text
 * inside a script element, between {@see self::begin()} and {@see self::end()}, each row followed by
 * `END`, and `app/subtitle-step-rows` makes elements of the rows near the screen alone. A shorter list
 * is written as rows, so the browser's own search finds every one of them.
 *
 * The rows are packed as they are written. A run of tags that the rows repeat, with the spaces before
 * each, is written once, in a row of its own that starts with `TAG`, and as its number after `TAG` in
 * every row after it, because the tags of a row are ten times as long as its words. So is a tag of the
 * other runs, and an attribute of the other tags. The first tag of a row stays as it is, because the page reads what the row says of
 * itself there.
 *
 * The text needs no escaping of its own. A row escapes every `<`, `>`, and `&` of its values, so no
 * value can hold `END` or `TAG` or close the script. The script's type is no language a browser runs.
 *
 * Each constant is the longest list its place writes as rows. Up to there the list opens, and the video
 * beside it plays, without a pause in Chrome and Firefox. docs/SUBTITLE_MANAGER.md has the measurements.
 */
final class LongList
{
    public const string END = '</row>';

    /** What stands before the number of a repeated tag, which escaped text holds nowhere. */
    public const string TAG = '&~';

    /** The rows of Clean, Fix, Convert, Cover, and the compare, of two cells and a note line. */
    public const int DIFF_ROWS = 100;

    /** The rows of Basic Sync and Sync to Audio, each with its time now and its new one. */
    public const int SYNC_ROWS = 100;

    /** The cues of Label and those of the preview panel, each in one line of plain cells. */
    public const int CUE_ROWS = 1000;

    /** How many bytes of rows are packed at a time, so a long list is never in memory as it was before. */
    private const int CHUNK_BYTES = 131072;

    /** Tags that follow each other with the spaces before each, except the end of a row and the first tag of the next. */
    private const string TAG_RUN = '#</row>\s*+(?:<[^>]*+>)?(*SKIP)(*FAIL)|(?:\s*+<(?!/row>)[^>]*+>)++#';

    /** One tag of a run. */
    private const string ONE_TAG = '#\s*+<[^>]*+>#';

    /** An attribute of a tag with the space before it. */
    private const string ATTRIBUTE = '# [\w-]++="[^"]*+"#';

    /** @var array<string, string> How each repeated run of tags, tag, and attribute is written. */
    private array $tags = [];

    /** The rows written since the last whole one. */
    private string $rest = '';

    private function __construct(private string $start) {}

    /**
     * Starts a long list's text, after the element its rows go into, which is marked `data-long-body`.
     *
     * @param int $whole The longest list the page keeps whole, which a filter can leave of a long one.
     * @param string $text The selector of the element in a row whose text wraps.
     * @param list<int> $wide The rows with the longest value of each column, which the page keeps drawn so no column changes its width.
     */
    public static function begin(int $whole, string $text, array $wide = []): void
    {
        $list = new self('<script type="text/plain" data-long-list="' . $whole . '" data-text="' . ViewEscape::escape($text) . '"'
            . ($wide === [] ? '' : ' data-wide="' . ViewEscape::escape(implode(' ', $wide)) . '"') . '>');
        ob_start($list->packed(...), self::CHUNK_BYTES);
    }

    public static function end(): void
    {
        ob_end_flush();
    }

    /** The buffer's output with its repeated tags written once. */
    private function packed(string $written, int $phase): string
    {
        $isLast = ($phase & PHP_OUTPUT_HANDLER_FINAL) !== 0;
        $rows = $this->rest . $written;
        $whole = strrpos($rows, self::END);
        $whole = $whole === false ? 0 : $whole + strlen(self::END);
        $this->rest = substr($rows, $whole);
        // The end of a row stands before the first one too, so its first tag stays as it is.
        $rows = self::END . substr($rows, 0, $whole);
        $learned = '';
        $unknown = $this->matches(self::TAG_RUN, [$rows]);
        foreach ([null, self::ONE_TAG, self::ATTRIBUTE] as $part) {
            $unknown = array_filter($part === null ? $unknown : $this->matches($part, $unknown), fn(string $text): bool => !isset($this->tags[$text]));
            $learned .= $this->learn($unknown);
            $unknown = array_filter($unknown, fn(string $text): bool => !isset($this->tags[$text]));
        }
        $packed = $this->replaced($rows, [self::TAG_RUN, self::ONE_TAG, self::ATTRIBUTE]);
        $start = $this->start;
        $this->start = '';

        return $start . ($learned === '' ? '' : $learned . self::END) . substr($packed, strlen(self::END)) . ($isLast ? '</script>' : '');
    }

    /**
     * @param array<string> $texts
     * @return array<string>
     */
    private function matches(string $pattern, array $texts): array
    {
        $found = [];
        preg_match_all($pattern, implode('', $texts), $found);

        return $found[0] ?? [];
    }

    /**
     * The text with each part it repeats as its number: a whole run of tags where that repeats, else
     * each tag of it, else each attribute of the tag.
     *
     * @param non-empty-list<string> $patterns
     */
    private function replaced(string $text, array $patterns): string
    {
        $smaller = array_slice($patterns, 1);

        return preg_replace_callback(
            $patterns[0],
            fn(array $match): string => $this->tags[$match[0]] ?? ($smaller === [] ? $match[0] : $this->replaced($match[0], $smaller)),
            $text,
        ) ?? $text;
    }

    /**
     * Gives a number to each text that repeats, and returns them as the page learns them.
     *
     * @param array<string> $texts
     */
    private function learn(array $texts): string
    {
        $learned = '';
        foreach (array_count_values($texts) as $text => $count) {
            $text = (string) $text;
            if ($count > 2 && strlen($text) > 6 && !isset($this->tags[$text])) {
                $this->tags[$text] = self::TAG . base_convert((string) count($this->tags), 10, 36) . ';';
                $learned .= self::TAG . $text;
            }
        }

        return $learned;
    }

    /**
     * How long each line of a row is, from which the page works out how high a row it never drew is:
     * ` data-size="34 12|40"` for a side of two lines beside a side of one.
     *
     * @param list<string> ...$sides The lines of each side of the row.
     */
    public static function size(array ...$sides): string
    {
        return ' data-size="' . implode('|', array_map(
            static fn(array $lines): string => implode(' ', array_map(static fn(string $line): int => mb_strlen($line), $lines)),
            $sides,
        )) . '"';
    }

    /**
     * The longest line of a cue, as the one value of the Text column for {@see self::widest()}.
     *
     * @param list<string> $lines
     *
     * @return list<string>
     */
    public static function longestLine(array $lines): array
    {
        $longest = '';
        foreach ($lines as $line) {
            $longest = mb_strlen($line) > mb_strlen($longest) ? $line : $longest;
        }

        return [$longest];
    }

    /**
     * The rows that hold the longest value of each column.
     *
     * @param iterable<int, list<string>> $rows Each row's values, a column apart.
     *
     * @return list<int>
     */
    public static function widest(iterable $rows): array
    {
        $longest = [];
        $wide = [];
        foreach ($rows as $index => $values) {
            foreach ($values as $column => $value) {
                $length = mb_strlen($value);
                if ($length > ($longest[$column] ?? -1)) {
                    $longest[$column] = $length;
                    $wide[$column] = $index;
                }
            }
        }

        return array_values(array_unique($wide));
    }
}
