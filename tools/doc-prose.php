<?php

declare(strict_types=1);

/**
 * The comparison behind `tools/doc-prose-diff.php`.
 *
 * It lives in its own file so `DocProseDiffTest` requires it and compares two strings, with
 * no git repository and no working tree. The CLI file holds the git plumbing and the
 * reporting.
 *
 * Markdown is parsed here only as far as the comparison needs: fenced blocks, ATX
 * headings, pipe tables, HTML marker regions, links and inline code spans. A setext
 * heading is not recognized, because no document in this tree uses one and a parser that
 * guessed would read a thematic break as a heading.
 */
final class DocProse
{
    /**
     * Matches the line that opens an HTML marker region.
     *
     * Both spellings of the opener are accepted. `COMMIT_GUIDELINES.md` writes
     * `<!-- categories:begin -->` and `ChangelogFormatTest` reads the table between it and
     * its `:end`.
     */
    private const string REGION_START = '~^<!--\s*([A-Za-z0-9_.-]+):(?:start|begin)\s*-->$~';

    /**
     * Matches an ATX heading line, which is the only heading form read here.
     */
    private const string HEADING = '~^ {0,3}#{1,6}(?:\s|$)~';

    /**
     * Matches the status header a document carries under its title.
     */
    private const string STATUS = '~^\*\*Status:\*\*~';

    /**
     * Reports what changed outside the prose between two versions of one Markdown file.
     *
     * An empty list means the rewrite touched prose alone. Anything else is a change to
     * something a tool, a test or another document reads by its exact text, which a diff of
     * a whole-document rewrite does not show a reviewer.
     *
     * @return list<string> one message per difference
     * @throws DocProseParseError when either version has a fence or a marker region that is never closed
     */
    public static function compare(string $before, string $after): array
    {
        $problems = self::compareBlocks(self::headings($before), self::headings($after), 'heading');

        foreach (self::compareBlocks(self::fences($before), self::fences($after), 'code fence') as $problem) {
            $problems[] = $problem;
        }

        foreach (self::compareBlocks(self::tables($before), self::tables($after), 'table') as $problem) {
            $problems[] = $problem;
        }

        foreach (self::compareRegions(self::markerRegions($before), self::markerRegions($after)) as $problem) {
            $problems[] = $problem;
        }

        foreach (self::compareCounts(self::linkTargets($before), self::linkTargets($after)) as $problem) {
            $problems[] = 'link ' . $problem;
        }

        foreach (self::compareBlocks(self::statusLines($before), self::statusLines($after), 'status line') as $problem) {
            $problems[] = $problem;
        }

        return $problems;
    }

    /**
     * Lists the inline code spans the rewrite dropped, with how many of each.
     *
     * A removed span is reported and never failed. A sentence that cited an identifier may
     * be rewritten into one that does not, and the report is how a reviewer sees that no
     * cited identifier vanished by accident.
     *
     * @return list<string>
     * @throws DocProseParseError
     */
    public static function removedCodeSpans(string $before, string $after): array
    {
        $was = self::codeSpans($before);
        $now = self::codeSpans($after);
        $removed = [];

        foreach ($was as $span => $count) {
            $left = $count - ($now[$span] ?? 0);

            if ($left <= 0) {
                continue;
            }

            $removed[] = $left === 1 ? sprintf('`%s`', $span) : sprintf('`%s` (%d of them)', $span, $left);
        }

        return $removed;
    }

    /**
     * Returns every heading line, in order, with its line number.
     *
     * @return list<array{line: int, text: string}>
     * @throws DocProseParseError
     */
    public static function headings(string $source): array
    {
        $headings = [];

        foreach (self::proseLines($source) as $line) {
            if (preg_match(self::HEADING, $line['text']) === 1) {
                $headings[] = ['line' => $line['line'], 'text' => rtrim($line['text'])];
            }
        }

        return $headings;
    }

    /**
     * Returns every fenced code block, whole and in order, with the line its fence opens on.
     *
     * The opening and closing fence lines belong to the block, so an info string cannot
     * change either.
     *
     * @return list<array{line: int, text: string}>
     * @throws DocProseParseError when a fence is never closed
     */
    public static function fences(string $source): array
    {
        $fences = [];
        $open = null;
        $collected = [];
        $start = 0;

        foreach (explode("\n", $source) as $index => $text) {
            if ($open === null) {
                $open = self::fenceOpener($text);

                if ($open === null) {
                    continue;
                }

                $start = $index + 1;
                $collected = [$text];
                continue;
            }

            $collected[] = $text;

            if (self::closesFence($text, $open)) {
                $fences[] = ['line' => $start, 'text' => implode("\n", $collected)];
                $open = null;
            }
        }

        if ($open !== null) {
            throw new DocProseParseError(sprintf('the code fence opened on line %d is never closed.', $start));
        }

        return $fences;
    }

    /**
     * Returns every pipe table, whole and in order, with the line it starts on.
     *
     * A table is a header row followed by a delimiter row of pipes, colons and dashes, and
     * it runs to the first blank line or line without a pipe.
     *
     * @return list<array{line: int, text: string}>
     * @throws DocProseParseError
     */
    public static function tables(string $source): array
    {
        $lines = self::proseLines($source);
        $tables = [];
        $count = count($lines);

        for ($i = 0; $i < $count; $i++) {
            if (!str_contains($lines[$i]['text'], '|') || $i + 1 >= $count) {
                continue;
            }

            if (!self::isDelimiterRow($lines[$i + 1]['text']) || $lines[$i + 1]['line'] !== $lines[$i]['line'] + 1) {
                continue;
            }

            $collected = [];
            $start = $lines[$i]['line'];

            while ($i < $count && trim($lines[$i]['text']) !== '' && str_contains($lines[$i]['text'], '|')) {
                $collected[] = rtrim($lines[$i]['text']);
                $i++;
            }

            $tables[] = ['line' => $start, 'text' => implode("\n", $collected)];
        }

        return $tables;
    }

    /**
     * Returns every HTML marker region, whole and in order, with the marker's name.
     *
     * The marker lines belong to the region, so renaming or dropping one is a difference.
     *
     * @return list<array{line: int, name: string, text: string}>
     * @throws DocProseParseError when a region is never closed
     */
    public static function markerRegions(string $source): array
    {
        $regions = [];
        $name = null;
        $collected = [];
        $start = 0;

        foreach (explode("\n", $source) as $index => $text) {
            if ($name === null) {
                if (preg_match(self::REGION_START, trim($text), $match) === 1) {
                    $name = $match[1];
                    $start = $index + 1;
                    $collected = [$text];
                }

                continue;
            }

            $collected[] = $text;

            if (preg_match('~^<!--\s*' . preg_quote($name, '~') . ':end\s*-->$~', trim($text)) === 1) {
                $regions[] = ['line' => $start, 'name' => $name, 'text' => implode("\n", $collected)];
                $name = null;
            }
        }

        if ($name !== null) {
            throw new DocProseParseError(sprintf(
                'the marker region "%s" opened on line %d is never closed.',
                $name,
                $start,
            ));
        }

        return $regions;
    }

    /**
     * Counts every link target, inline and reference-style, outside code.
     *
     * The target is what a reader follows and what another document resolves, so it is
     * compared as a multiset while the link text around it is prose.
     *
     * @return array<string, int>
     * @throws DocProseParseError
     */
    public static function linkTargets(string $source): array
    {
        $counts = [];

        foreach (self::inlineTargets(self::maskedProse($source)) as $target) {
            $counts[$target] = ($counts[$target] ?? 0) + 1;
        }

        foreach (self::proseLines($source) as $line) {
            if (preg_match('~^ {0,3}\[([^\]]+)\]:\s*(\S.*)$~', $line['text'], $match) !== 1) {
                continue;
            }

            $key = sprintf('[%s]: %s', $match[1], rtrim($match[2]));
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * Returns the document's status header lines, in order.
     *
     * A document carries at most one, and a list keeps the comparison the same shape as
     * every other element's.
     *
     * @return list<array{line: int, text: string}>
     * @throws DocProseParseError
     */
    public static function statusLines(string $source): array
    {
        $status = [];

        foreach (self::proseLines($source) as $line) {
            if (preg_match(self::STATUS, $line['text']) === 1) {
                $status[] = ['line' => $line['line'], 'text' => rtrim($line['text'])];
            }
        }

        return $status;
    }

    /**
     * Counts the inline code spans outside fenced blocks.
     *
     * A span is keyed by its content with the surrounding whitespace removed and every run of
     * whitespace inside it read as one space, because Markdown reads a line break inside a span
     * as a space, so reflowing the sentence around it is not a change to the span.
     *
     * @return array<string, int>
     * @throws DocProseParseError
     */
    public static function codeSpans(string $source): array
    {
        $counts = [];

        foreach (self::spans(self::prose($source)) as $span) {
            $key = (string) preg_replace('~\s+~', ' ', trim($span['text']));
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * Returns the fence delimiter one line opens a fenced block with, or null.
     *
     * A backtick fence whose info string holds a backtick opens nothing, which is what
     * keeps a sentence carrying two code spans from reading as a fence.
     *
     * @return array{char: string, length: int}|null
     */
    private static function fenceOpener(string $text): ?array
    {
        if (preg_match('~^ {0,3}(`{3,}|\~{3,})~', $text, $match) !== 1) {
            return null;
        }

        $char = substr($match[1], 0, 1);

        if ($char === '`' && str_contains(substr($text, strlen($match[0])), '`')) {
            return null;
        }

        return ['char' => $char, 'length' => strlen($match[1])];
    }

    /**
     * Says whether one line closes the open fence.
     *
     * @param array{char: string, length: int} $open
     */
    private static function closesFence(string $text, array $open): bool
    {
        if (preg_match('~^ {0,3}(' . preg_quote($open['char'], '~') . '{3,})\s*$~', $text, $match) !== 1) {
            return false;
        }

        return strlen($match[1]) >= $open['length'];
    }

    /**
     * Says whether one line is a table's delimiter row.
     *
     * The row carries pipes, dashes, colons and spaces and nothing else, which is what
     * separates a table from a paragraph that happens to hold a pipe.
     */
    private static function isDelimiterRow(string $text): bool
    {
        $trimmed = trim($text);

        return $trimmed !== ''
            && str_contains($trimmed, '|')
            && str_contains($trimmed, '-')
            && preg_match('~^[|\-: ]+$~', $trimmed) === 1;
    }

    /**
     * Returns the lines that sit outside every fenced block, with their line numbers.
     *
     * @return list<array{line: int, text: string}>
     * @throws DocProseParseError
     */
    private static function proseLines(string $source): array
    {
        $fenced = [];

        foreach (self::fences($source) as $fence) {
            $height = substr_count($fence['text'], "\n") + 1;

            for ($i = 0; $i < $height; $i++) {
                $fenced[$fence['line'] + $i] = true;
            }
        }

        $kept = [];

        foreach (explode("\n", $source) as $index => $text) {
            if (!isset($fenced[$index + 1])) {
                $kept[] = ['line' => $index + 1, 'text' => $text];
            }
        }

        return $kept;
    }

    /**
     * Returns the document with the lines of every fenced block removed.
     *
     * @throws DocProseParseError
     */
    private static function prose(string $source): string
    {
        $texts = [];

        foreach (self::proseLines($source) as $line) {
            $texts[] = $line['text'];
        }

        return implode("\n", $texts);
    }

    /**
     * Returns the prose with every inline code span blanked out.
     *
     * The spans become spaces rather than nothing, so a `](` inside a code span cannot be
     * read as a link while the offsets around it stay where they were.
     *
     * @throws DocProseParseError
     */
    private static function maskedProse(string $source): string
    {
        $text = self::prose($source);

        foreach (self::spans($text) as $span) {
            $text = substr_replace($text, str_repeat(' ', $span['length']), $span['offset'], $span['length']);
        }

        return $text;
    }

    /**
     * Returns every inline code span with its content, offset and length.
     *
     * A span opens on a run of backticks and closes on the next run of the same length,
     * which is how Markdown lets a span hold a backtick.
     *
     * @return list<array{text: string, offset: int, length: int}>
     */
    private static function spans(string $text): array
    {
        $spans = [];
        $limit = strlen($text);
        $i = 0;

        while ($i < $limit) {
            if ($text[$i] !== '`') {
                $i++;
                continue;
            }

            $run = strspn($text, '`', $i);
            $close = self::closingRun($text, $i + $run, $run);

            if ($close === null) {
                $i += $run;
                continue;
            }

            $spans[] = [
                'text' => substr($text, $i + $run, $close - $i - $run),
                'offset' => $i,
                'length' => $close + $run - $i,
            ];
            $i = $close + $run;
        }

        return $spans;
    }

    /**
     * Returns the offset of the next backtick run of exactly this length, or null.
     */
    private static function closingRun(string $text, int $from, int $length): ?int
    {
        $limit = strlen($text);

        for ($i = $from; $i < $limit; $i++) {
            if ($text[$i] !== '`') {
                continue;
            }

            $run = strspn($text, '`', $i);

            if ($run === $length) {
                return $i;
            }

            $i += $run - 1;
        }

        return null;
    }

    /**
     * Returns the target of every inline link in the masked prose.
     *
     * The target is read with the parentheses balanced, because a target may hold a pair,
     * and it never spans a line.
     *
     * @return list<string>
     */
    private static function inlineTargets(string $text): array
    {
        $targets = [];
        $limit = strlen($text);
        $at = 0;

        while (($open = strpos($text, '](', $at)) !== false) {
            $depth = 1;
            $target = '';
            $i = $open + 2;

            while ($i < $limit) {
                $char = $text[$i];

                if ($char === "\n") {
                    break;
                }

                if ($char === '(') {
                    $depth++;
                } elseif ($char === ')') {
                    $depth--;

                    if ($depth === 0) {
                        break;
                    }
                }

                $target .= $char;
                $i++;
            }

            if ($depth === 0) {
                $targets[] = trim($target);
                $at = $i + 1;
                continue;
            }

            $at = $open + 2;
        }

        return $targets;
    }

    /**
     * Describes where two ordered lists of blocks part.
     *
     * @param list<array{line: int, text: string}> $before
     * @param list<array{line: int, text: string}> $after
     * @return list<string>
     */
    private static function compareBlocks(array $before, array $after, string $label): array
    {
        $limit = min(count($before), count($after));

        for ($i = 0; $i < $limit; $i++) {
            if ($before[$i]['text'] === $after[$i]['text']) {
                continue;
            }

            return [self::describe($label, $before[$i], $after[$i])];
        }

        if (count($before) === count($after)) {
            return [];
        }

        $extra = count($after) > count($before) ? $after[$limit] : $before[$limit];
        $first = explode("\n", $extra['text'])[0];

        return [sprintf(
            '%s: the document %s %d, starting at line %d with %s',
            $label,
            count($after) > count($before) ? 'gained' : 'lost',
            abs(count($after) - count($before)),
            $extra['line'],
            self::quote($first),
        )];
    }

    /**
     * Describes the first line on which two blocks of the same kind differ.
     *
     * @param array{line: int, text: string} $before
     * @param array{line: int, text: string} $after
     */
    private static function describe(string $label, array $before, array $after): string
    {
        $was = explode("\n", $before['text']);
        $now = explode("\n", $after['text']);
        $limit = min(count($was), count($now));

        for ($i = 0; $i < $limit; $i++) {
            if ($was[$i] === $now[$i]) {
                continue;
            }

            return sprintf(
                '%s changed at line %d: %s became %s',
                $label,
                $after['line'] + $i,
                self::quote($was[$i]),
                self::quote($now[$i]),
            );
        }

        return sprintf(
            '%s changed at line %d: it %s %d line(s)',
            $label,
            $after['line'],
            count($now) > count($was) ? 'gained' : 'lost',
            abs(count($now) - count($was)),
        );
    }

    /**
     * Describes where two lists of marker regions part.
     *
     * Regions are compared name by name, so a document may grow one without moving
     * another.
     *
     * @param list<array{line: int, name: string, text: string}> $before
     * @param list<array{line: int, name: string, text: string}> $after
     * @return list<string>
     */
    private static function compareRegions(array $before, array $after): array
    {
        $names = [];

        foreach ([$before, $after] as $regions) {
            foreach ($regions as $region) {
                $names[$region['name']] = true;
            }
        }

        $problems = [];

        foreach (array_keys($names) as $name) {
            $was = self::regionsNamed($before, $name);
            $now = self::regionsNamed($after, $name);

            foreach (self::compareBlocks($was, $now, sprintf('marker region "%s"', $name)) as $problem) {
                $problems[] = $problem;
            }
        }

        return $problems;
    }

    /**
     * Returns the regions carrying one name, in order.
     *
     * @param list<array{line: int, name: string, text: string}> $regions
     * @return list<array{line: int, text: string}>
     */
    private static function regionsNamed(array $regions, string $name): array
    {
        $named = [];

        foreach ($regions as $region) {
            if ($region['name'] === $name) {
                $named[] = ['line' => $region['line'], 'text' => $region['text']];
            }
        }

        return $named;
    }

    /**
     * Describes where two multisets part.
     *
     * @param array<string, int> $before
     * @param array<string, int> $after
     * @return list<string>
     */
    private static function compareCounts(array $before, array $after): array
    {
        $keys = array_unique(array_merge(array_keys($before), array_keys($after)));
        sort($keys);
        $problems = [];

        foreach ($keys as $key) {
            $was = $before[$key] ?? 0;
            $now = $after[$key] ?? 0;

            if ($was === $now) {
                continue;
            }

            if ($now === 0) {
                $problems[] = sprintf('removed: %s', $key);
                continue;
            }

            if ($was === 0) {
                $problems[] = sprintf('added: %s', $key);
                continue;
            }

            $problems[] = sprintf('count changed from %d to %d: %s', $was, $now, $key);
        }

        return $problems;
    }

    /**
     * Renders one line for a report, shortened and on one line.
     */
    private static function quote(string $text): string
    {
        $text = trim((string) preg_replace('~\s+~', ' ', $text));

        if (strlen($text) > 60) {
            $text = substr($text, 0, 57) . '...';
        }

        return '"' . $text . '"';
    }
}

/**
 * Thrown when a version of a document cannot be parsed far enough to compare.
 *
 * The CLI turns it into exit code 2. A comparison that could not run is never a pass,
 * because a version with no element list would otherwise read as unchanged.
 */
final class DocProseParseError extends \RuntimeException {}
