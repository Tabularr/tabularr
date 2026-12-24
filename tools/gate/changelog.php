<?php

declare(strict_types=1);

/**
 * Puts the entries of a merged `CHANGELOG.md` under one heading of each section.
 *
 * The file merges by union, which keeps the lines both sides add. When both sides add the same
 * section under Unreleased, or one side merged the other before, the union can hold the heading
 * twice, and `ChangelogFormatTest` refuses such a file. Nothing is lost in it, so the merge takes
 * the entries of the later heading to the end of the first one and drops the later heading.
 */
final class GateChangelog
{
    public const string PATH = 'CHANGELOG.md';
    private const string UNRELEASED = '## [Unreleased]';
    /** The section a person reads before anything else, so it comes first in its block. */
    private const string FIRST = '### Before You Update';

    /**
     * The text with each section under Unreleased once, or null when it needs no change.
     *
     * Only the block under Unreleased is touched, because a release's notes are published.
     *
     * @return array{text: string, sections: list<string>}|null the text, and the sections that were there more than once
     */
    public static function joined(string $text): ?array
    {
        $lines = explode("\n", $text);
        $start = array_search(self::UNRELEASED, array_map(rtrim(...), $lines), true);
        if ($start === false) {
            return null;
        }
        $end = $start + 1;
        while ($end < count($lines) && !str_starts_with($lines[$end], '## ')) {
            $end++;
        }
        $before = [];
        $sections = [];
        $twice = [];
        $at = null;
        foreach (array_slice($lines, $start + 1, $end - $start - 1) as $line) {
            if (str_starts_with($line, '### ')) {
                $at = rtrim($line);
                if (isset($sections[$at])) {
                    $twice[$at] = substr($at, 4);
                }
                $sections[$at][] = [];
            } elseif ($at === null) {
                $before[] = $line;
            } else {
                $sections[$at][array_key_last($sections[$at])][] = $line;
            }
        }
        if ($twice === []) {
            return null;
        }
        if (isset($sections[self::FIRST])) {
            $sections = [self::FIRST => $sections[self::FIRST]] + $sections;
        }
        $block = implode("\n", $before);
        $block = trim($block) === '' ? '' : "\n" . trim($block, "\n") . "\n";
        foreach ($sections as $heading => $parts) {
            $entries = array_filter(array_map(static fn(array $part): string => trim(implode("\n", $part), "\n"), $parts), static fn(string $part): bool => $part !== '');
            $block .= "\n" . $heading . "\n\n" . ($entries === [] ? '' : implode("\n", $entries) . "\n");
        }
        $after = array_slice($lines, $end);
        $joined = implode("\n", array_slice($lines, 0, $start + 1)) . "\n" . $block . ($after === [] ? '' : "\n" . implode("\n", $after));
        if (self::entryLines($joined) !== self::entryLines($text)) {
            throw new GateRefusal('the sections of ' . self::PATH . ' could not be joined without losing a line. Give each section one heading in the branch and submit it again.', GateRefusal::REJECTED);
        }

        return ['text' => $joined, 'sections' => array_values($twice)];
    }

    /**
     * A merged tree with that text in it, and the sections that were joined.
     *
     * @return array{tree: string, sections: list<string>}
     */
    public static function inTree(string $repository, string $tree): array
    {
        $shown = GateGit::run($repository, ['cat-file', 'blob', $tree . ':' . self::PATH]);
        $joined = $shown['exit'] === 0 ? self::joined($shown['out']) : null;
        if ($joined === null) {
            return ['tree' => $tree, 'sections' => []];
        }
        $blob = GateGit::out($repository, ['hash-object', '-w', '--stdin'], [], $joined['text']);

        return ['tree' => GateGit::treeWith($repository, $tree, ['100644 ' . $blob . "\t" . self::PATH]), 'sections' => $joined['sections']];
    }

    /**
     * Every line that says something, in order of its text, which joining never changes.
     *
     * @return list<string>
     */
    private static function entryLines(string $text): array
    {
        $lines = array_values(array_filter(explode("\n", $text), static fn(string $line): bool => trim($line) !== '' && !str_starts_with($line, '### ')));
        sort($lines);

        return $lines;
    }
}
